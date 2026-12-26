<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\Decimal;
use DomainException;

/**
 * Ficha de un comprobante: datos fiscales, renglones, importes, CAE e
 * historial de estados. Un comprobante de otra empresa se comporta como
 * inexistente.
 *
 * Solo un comprobante AUTORIZADO con número y CAE puede reimprimirse como PDF.
 * Para el resto, la ficha muestra un aviso que explica por qué no hay enlace.
 */
final class GetComprobanteFicha
{
    public function __construct(
        private readonly ComprobanteReadModel $readModel,
        private readonly ?ComprobanteViajeRepository $vinculos = null,
        private readonly ?TramoFacturableReader $tramos = null,
        private readonly ?FacturacionConnectionStore $conexiones = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, int $comprobanteId): array
    {
        $companyId = FacturacionAccess::view($actor);

        if ($comprobanteId <= 0) {
            throw new DomainException('El comprobante indicado no es válido.');
        }

        $ficha = $this->readModel->find($companyId, $comprobanteId);
        if ($ficha === null) {
            throw new DomainException('El comprobante no existe o no pertenece a la empresa.');
        }

        $permisoImprimir = $actor->hasPermission(FacturacionAccess::PRINT);
        $autorizado = ($ficha['estado'] ?? '') === Comprobante::AUTORIZADO
            && ($ficha['numero'] ?? null) !== null
            && trim((string) ($ficha['cae'] ?? '')) !== '';

        $permisoEmitir = $actor->hasPermission(FacturacionAccess::EMIT);
        $esPendiente = $ficha['estado'] === Comprobante::PENDIENTE;
        $codigoResultado = trim((string) ($ficha['codigo_resultado'] ?? ''));

        $ficha['puedeReimprimir'] = $permisoImprimir;
        $ficha['puedeConsultar'] = $esPendiente && $permisoEmitir;
        // Reintentar y descartar son escrituras: exigen el permiso de emisión.
        // El descarte además solo se ofrece cuando el portal confirmó que no
        // recibió la factura; el caso de uso vuelve a validar todo.
        $ficha['puedeReintentar'] = $esPendiente && $permisoEmitir;
        $ficha['puedeDescartar'] = $esPendiente && $permisoEmitir
            && $codigoResultado === AutorizacionResult::CODIGO_NO_RECIBIDA;
        $ficha['ambiente'] = $this->conexiones?->forCompany($companyId)?->ambiente;
        $ficha['reimpresionDisponible'] = $permisoImprimir && $autorizado;
        $ficha['avisoReimpresion'] = $ficha['reimpresionDisponible']
            ? null
            : ($permisoImprimir
                ? 'Solo se puede reimprimir un comprobante autorizado por ARCA, con número y CAE.'
                : 'No tenés permiso para reimprimir comprobantes de venta.');
        $ficha['resultado'] = $this->resultado($ficha);
        $ficha['viajes'] = $this->viajes($companyId, $comprobanteId);

        // Las observaciones del usuario se muestran siempre: el detalle de
        // ARCA vive en el bloque de resultado (desde el historial) y no las
        // reemplaza.
        return $ficha;
    }

    /**
     * Viajes y tramos vinculados a la factura. Viajes responde por el tramo
     * (número de viaje, origen y destino); Facturación solo aporta el vínculo
     * y el importe.
     *
     * @return list<array<string,mixed>>
     */
    private function viajes(int $companyId, int $comprobanteId): array
    {
        if ($this->vinculos === null || $this->tramos === null) {
            return [];
        }

        $links = $this->vinculos->porComprobante($companyId, $comprobanteId);
        if ($links === []) {
            return [];
        }

        $descripciones = $this->tramos->porIds($companyId, array_column($links, 'tramo_id'));

        $viajes = [];
        foreach ($links as $link) {
            $tramo = $descripciones[$link['tramo_id']] ?? null;
            $viajeId = $link['viaje_id'];
            $viajes[$viajeId] ??= [
                'viaje_id' => $viajeId,
                'viaje_numero' => $tramo?->viajeNumero,
                'total' => '0.00',
                'tramos' => [],
            ];

            $importe = $this->decimal($link['importe_facturado']);
            $viajes[$viajeId]['tramos'][] = [
                'tramo_id' => $link['tramo_id'],
                'orden' => $tramo?->orden,
                'origen' => $tramo?->origen,
                'destino' => $tramo?->destino,
                'cliente_id' => $link['cliente_id'],
                'importe' => $importe,
            ];
            $viajes[$viajeId]['total'] = Decimal::format(
                Decimal::parse($viajes[$viajeId]['total'], 2, 'total vinculado')
                    + Decimal::parse($importe, 2, 'importe vinculado'),
                2,
            );
        }

        return array_values($viajes);
    }

    private function decimal(mixed $valor): string
    {
        $texto = trim((string) ($valor ?? ''));
        if (preg_match('/^\d+(?:\.\d+)?$/', $texto) !== 1) {
            return '0.00';
        }

        [$entero, $fraccion] = array_pad(explode('.', $texto, 2), 2, '');

        return $entero . '.' . str_pad(substr($fraccion, 0, 2), 2, '0', STR_PAD_RIGHT);
    }

    /** @param array<string,mixed> $ficha @return array<string,string>|null */
    private function resultado(array $ficha): ?array
    {
        $estado = (string) ($ficha['estado'] ?? '');
        $codigo = (string) ($ficha['codigo_resultado'] ?? '');

        if ($estado === 'ERROR' && $codigo === AutorizacionResult::CODIGO_DESCARTADO) {
            $titulo = 'Comprobante descartado';
        } else {
            $titulos = [
                'RECHAZADO' => 'ARCA rechazó el comprobante',
                'PENDIENTE' => 'La emisión quedó pendiente',
                'ERROR' => 'La emisión quedó con error',
            ];

            if (! isset($titulos[$estado])) {
                return null;
            }

            $titulo = $titulos[$estado];
        }

        $historial = is_array($ficha['historial'] ?? null) ? $ficha['historial'] : [];
        $ultimo = $historial === [] ? null : $historial[array_key_last($historial)];

        return [
            'titulo' => $titulo,
            'detalle' => (string) (($ultimo['detalle'] ?? null) ?? ''),
            'codigo' => $codigo,
        ];
    }
}
