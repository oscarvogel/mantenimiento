<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;
use DomainException;

/**
 * Ficha de un comprobante: datos fiscales, renglones, importes, CAE e
 * historial de estados. Un comprobante de otra empresa se comporta como
 * inexistente.
 *
 * La reimpresión con PDF y QR fiscal llega en H3b. En H3a el botón se muestra
 * deshabilitado con un aviso claro, sin romper la ficha.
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

        $ficha['puedeReimprimir'] = $actor->hasPermission(FacturacionAccess::PRINT);
        $ficha['puedeConsultar'] = $ficha['estado'] === 'PENDIENTE'
            && $actor->hasPermission(FacturacionAccess::EMIT);
        $ficha['reimpresionDisponible'] = false;
        $ficha['avisoReimpresion'] = 'PDF disponible en H3b: el PDF con QR fiscal se incorpora en esa entrega.';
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
