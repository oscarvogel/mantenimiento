<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

use App\Domain\Trips\TripLegAmount;

/**
 * Guarda solo el flete de facturación de un tramo.
 *
 * Vive en un puerto propio porque lo carga la empresa desde «Resultado para la
 * empresa», separado del resto del tramo, que se edita desde la pantalla con la
 * que se liquida al chofer.
 */
interface TripLegInvoiceStore
{
    /** ¿El tramo ya tiene cargado el flete de facturación? */
    public function hasInvoice(int $companyId, int $tripId, int $legId): bool;

    /**
     * Cambia importe, moneda y cotización de facturación y deja auditoría.
     *
     * Nunca altera la liquidación del chofer: si el tramo heredaba la moneda de
     * facturación, primero fija la que tenía. Con motivo se audita como
     * `CORRECCION`; sin motivo, como `EDICION`.
     */
    public function updateInvoice(
        int $companyId,
        int $branchId,
        int $tripId,
        int $legId,
        TripLegAmount $invoice,
        int $actorUserId,
        ?string $reason,
    ): void;
}
