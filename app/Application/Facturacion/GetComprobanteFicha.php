<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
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
    public function __construct(private readonly ComprobanteReadModel $readModel)
    {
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

        $ficha['puedeReimprimir'] = $permisoImprimir;
        $ficha['puedeConsultar'] = $ficha['estado'] === 'PENDIENTE'
            && $actor->hasPermission(FacturacionAccess::EMIT);
        $ficha['reimpresionDisponible'] = $permisoImprimir && $autorizado;
        $ficha['avisoReimpresion'] = $ficha['reimpresionDisponible']
            ? null
            : ($permisoImprimir
                ? 'Solo se puede reimprimir un comprobante autorizado por ARCA, con número y CAE.'
                : 'No tenés permiso para reimprimir comprobantes de venta.');
        $ficha['resultado'] = $this->resultado($ficha);

        return $ficha;
    }

    /** @param array<string,mixed> $ficha @return array<string,string>|null */
    private function resultado(array $ficha): ?array
    {
        $estado = (string) ($ficha['estado'] ?? '');
        $titulos = [
            'RECHAZADO' => 'ARCA rechazó el comprobante',
            'PENDIENTE' => 'La emisión quedó pendiente',
            'ERROR' => 'La emisión quedó con error',
        ];

        if (! isset($titulos[$estado])) {
            return null;
        }

        return [
            'titulo' => $titulos[$estado],
            'detalle' => (string) ($ficha['observaciones'] ?? ''),
            'codigo' => (string) ($ficha['codigo_resultado'] ?? ''),
        ];
    }
}
