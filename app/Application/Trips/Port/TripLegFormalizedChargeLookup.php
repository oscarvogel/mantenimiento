<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

/**
 * Contrato de Viajes con la cuenta corriente de clientes: informa si un tramo
 * ya tiene un cargo formalizado vigente.
 *
 * Corregir los fletes de un tramo con deuda formalizada dejaría el cargo
 * definitivo desactualizado o duplicaría la deuda al recalcular el previsto.
 * Viajes lo consulta antes de corregir y exige anular el cargo primero.
 */
interface TripLegFormalizedChargeLookup
{
    public function hasActiveCharge(int $companyId, int $legId): bool;
}
