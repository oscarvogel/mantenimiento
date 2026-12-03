<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

use App\Domain\Trips\TripCashMovement;
use App\Domain\Trips\TripExpense;
use App\Domain\Trips\TripFuelLoad;
use App\Domain\Trips\TripOtherEarning;

interface TripCostRepository
{
    public function addFuel(int $tripId, int $companyId, int $branchId, TripFuelLoad $load, int $actorUserId, ?int $legId = null): int;

    public function addExpense(int $tripId, int $companyId, int $branchId, TripExpense $expense, int $actorUserId, ?int $legId = null): int;

    public function addCashMovement(int $tripId, int $companyId, int $branchId, TripCashMovement $movement, int $actorUserId): int;

    public function updateFuel(int $tripId, int $companyId, int $movementId, TripFuelLoad $load, int $actorUserId, ?int $legId = null, ?string $changeReason = null): bool;

    public function updateExpense(int $tripId, int $companyId, int $movementId, TripExpense $expense, int $actorUserId, ?int $legId = null, ?string $changeReason = null): bool;

    public function updateCashMovement(int $tripId, int $companyId, int $movementId, TripCashMovement $movement, int $actorUserId, ?string $changeReason = null): bool;

    public function softDeleteFuel(int $tripId, int $companyId, int $movementId, int $actorUserId): bool;

    public function softDeleteExpense(int $tripId, int $companyId, int $movementId, int $actorUserId): bool;

    public function softDeleteCashMovement(int $tripId, int $companyId, int $movementId, int $actorUserId): bool;

    /**
     * Imputa a la caja del chofer los gastos activos pagados por la empresa.
     *
     * Devuelve cuántos gastos se reatribuyeron.
     */
    public function reattributeCompanyExpensesToCash(int $tripId, int $companyId, int $actorUserId): int;

    public function addOtherEarning(int $tripId, int $companyId, int $branchId, TripOtherEarning $earning, int $actorUserId, ?int $logbookEntryId = null): int;

    public function updateOtherEarning(int $tripId, int $companyId, int $movementId, TripOtherEarning $earning, int $actorUserId, ?int $logbookEntryId = null, ?string $changeReason = null): bool;

    public function softDeleteOtherEarning(int $tripId, int $companyId, int $movementId, int $actorUserId): bool;

    public function logbookEntryIdForEarning(int $tripId, int $companyId, int $movementId): ?int;

    /** @return array<string,mixed>|null */
    public function findCashMovement(int $tripId, int $companyId, int $movementId): ?array;

    /** @return array<string,mixed>|null */
    public function findFuelLoad(int $tripId, int $companyId, int $movementId): ?array;

    /**
     * Cargas activas del viaje para detectar duplicados al importar un reporte.
     *
     * @return list<array{id:int,fecha:string,litros:float,importe:float|null,comprobante:string|null}>
     */
    public function fuelLoadsForDuplicateCheck(int $tripId, int $companyId): array;

    /** @return array<string,mixed>|null */
    public function findExpense(int $tripId, int $companyId, int $movementId): ?array;

    /** @return array<string,mixed>|null */
    public function findOtherEarning(int $tripId, int $companyId, int $movementId): ?array;

    /** @return list<array<string,mixed>> */
    public function suspiciousHistoricalMovements(int $companyId): array;
}
