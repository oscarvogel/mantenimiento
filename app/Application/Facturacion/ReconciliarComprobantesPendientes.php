<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Application\Facturacion\Port\FacturacionClock;
use App\Domain\Facturacion\Comprobante;
use DomainException;
use Throwable;

/**
 * Barrido automático de comprobantes PENDIENTE antiguos.
 *
 * Consulta el estado de cada comprobante por su referencia externa y nunca
 * reemite: no invoca `ArcaGateway::authorize()`. La lógica de estado, guardado
 * y liberación de tramos pertenece a `ConsultarEstadoComprobante`.
 */
final class ReconciliarComprobantesPendientes
{
    public function __construct(
        private readonly ComprobanteRepository $comprobantes,
        private readonly ConsultarEstadoComprobante $consultar,
        private readonly FacturacionClock $clock,
    ) {
    }

    /**
     * @return array{
     *     corte:string,
     *     minutos:int,
     *     empresa_id:?int,
     *     empresas:list<array{empresa_id:int, revisados:int, autorizados:int, rechazados:int, pendientes:int, errores:int, fallas:int}>,
     *     revisados:int,
     *     autorizados:int,
     *     rechazados:int,
     *     pendientes:int,
     *     errores:int,
     *     fallas:int,
     *     detalles_falla:list<array{empresa_id:int, comprobante_id:int, tipo:string, mensaje:string}>
     * }
     */
    public function execute(int $minutos = 10, ?int $empresaId = null): array
    {
        if ($minutos < 1) {
            throw new DomainException('Los minutos de antigüedad deben ser al menos uno.');
        }

        if ($empresaId !== null && $empresaId <= 0) {
            throw new DomainException('La empresa indicada no es válida.');
        }

        $corte = $this->clock->now()->modify('-' . $minutos . ' minutes');
        $candidatos = $this->comprobantes->pendientesAnterioresA($corte, $empresaId);

        $empresas = [];
        $detallesFalla = [];
        $totales = [
            'revisados' => 0,
            'autorizados' => 0,
            'rechazados' => 0,
            'pendientes' => 0,
            'errores' => 0,
            'fallas' => 0,
        ];

        foreach ($candidatos as $candidato) {
            $empresaIdCandidato = (int) $candidato['empresa_id'];
            $comprobanteId = (int) $candidato['comprobante_id'];

            if (! isset($empresas[$empresaIdCandidato])) {
                $empresas[$empresaIdCandidato] = [
                    'empresa_id' => $empresaIdCandidato,
                    'revisados' => 0,
                    'autorizados' => 0,
                    'rechazados' => 0,
                    'pendientes' => 0,
                    'errores' => 0,
                    'fallas' => 0,
                ];
            }

            $empresas[$empresaIdCandidato]['revisados']++;
            $totales['revisados']++;

            try {
                $resultado = $this->consultar->executeParaEmpresa($empresaIdCandidato, $comprobanteId);
            } catch (Throwable $exception) {
                $empresas[$empresaIdCandidato]['fallas']++;
                $totales['fallas']++;
                $detallesFalla[] = [
                    'empresa_id' => $empresaIdCandidato,
                    'comprobante_id' => $comprobanteId,
                    'tipo' => $exception::class,
                    'mensaje' => mb_substr($exception->getMessage(), 0, 200),
                ];

                continue;
            }

            $clave = match ($resultado->estado) {
                Comprobante::AUTORIZADO => 'autorizados',
                Comprobante::RECHAZADO => 'rechazados',
                Comprobante::ERROR => 'errores',
                Comprobante::PENDIENTE => 'pendientes',
                default => 'pendientes',
            };

            $empresas[$empresaIdCandidato][$clave]++;
            $totales[$clave]++;
        }

        $respuesta = [
            'corte' => $corte->format('Y-m-d H:i:s'),
            'minutos' => $minutos,
            'empresa_id' => $empresaId,
            'empresas' => array_values($empresas),
            'revisados' => $totales['revisados'],
            'autorizados' => $totales['autorizados'],
            'rechazados' => $totales['rechazados'],
            'pendientes' => $totales['pendientes'],
            'errores' => $totales['errores'],
            'fallas' => $totales['fallas'],
            'detalles_falla' => $detallesFalla,
        ];

        $resumen = $respuesta;
        unset($resumen['detalles_falla']);

        log_message('notice', 'Reconciliación de comprobantes pendientes: {summary}', [
            'summary' => json_encode($resumen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $respuesta;
    }
}
