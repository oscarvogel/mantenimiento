<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Audit\Port\AuditTrail;
use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Identity\ActorContext;
use DomainException;

/**
 * Emite una factura desde tramos de un viaje.
 *
 * Conserva la autorización de la operación: exige `facturacion.emitir` y
 * `viajes.ver`, un viaje válido y el alcance de sucursales del actor.
 * Prepara el comando, arma `ReservaDeTramosDeViaje` y delega la emisión en
 * tres pasos a `EmitirComprobante`. La validación de los tramos y su vínculo
 * ocurren dentro de la transacción del paso 1 de `EmitirComprobante`; ya no
 * hay una transacción posterior para insertar el vínculo.
 *
 * - `AUTORIZADO` o `PENDIENTE`: el tramo queda reservado y vinculado.
 * - `RECHAZADO` o `ERROR`: el vínculo se libera en la misma transacción del
 *   paso 3 y el tramo vuelve a ser facturable.
 */
final class EmitirFacturaDeViaje
{
    public function __construct(
        private readonly PrepararEmisionComprobante $preparar,
        private readonly EmitirComprobante $emitir,
        private readonly TramoFacturableReader $tramos,
        private readonly ComprobanteViajeRepository $vinculos,
        private readonly AuditTrail $audit,
    ) {
    }

    public function execute(
        ActorContext $actor,
        ComprobanteEmisionInput $input,
        int $viajeId,
        array $tramoIds,
    ): ComprobanteEmitido {
        $companyId = FacturacionAccess::emit($actor);
        if (! $actor->hasPermission('viajes.ver')) {
            throw new DomainException('No tenés permiso para consultar el viaje del que querés facturar.');
        }
        if ($viajeId <= 0) {
            throw new DomainException('El viaje indicado no es válido.');
        }

        $ids = $this->normalizarIds($tramoIds);
        if ($ids === []) {
            throw new DomainException('Elegí al menos un tramo para facturar.');
        }

        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $referencia = trim($input->referenciaExterna);
        $command = $this->preparar->execute($actor, $input);

        $reserva = new ReservaDeTramosDeViaje(
            $this->tramos,
            $this->vinculos,
            $viajeId,
            $ids,
            $branchIds,
            $referencia,
            $command->moneda,
            $input->confirmaDiferencia,
            $this->audit,
            $actor,
        );

        return $this->emitir->execute($actor, $command, $reserva);
    }

    /** @return list<int> */
    private function normalizarIds(array $tramoIds): array
    {
        $ids = [];
        foreach ($tramoIds as $id) {
            $valor = (int) $id;
            if ($valor > 0) {
                $ids[$valor] = true;
            }
        }

        return array_keys($ids);
    }
}
