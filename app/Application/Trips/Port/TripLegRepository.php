<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

use App\Domain\Trips\TripLeg;
use DateTimeImmutable;

interface TripLegRepository
{
    public function add(int $companyId, int $branchId, int $tripId, TripLeg $leg, int $actorUserId): int;

    public function update(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId): void;

    /**
     * Corrige un tramo de un viaje finalizado y deja auditoría con acción
     * distinguible (`CORRECCION`) y el motivo incluido en el después.
     */
    public function correct(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $reason): void;

    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool;

    /** ¿El tramo existe en el viaje y está anulado? */
    public function isAnnulled(int $companyId, int $tripId, int $legId): bool;

    /** @return list<int> Números de orden de los tramos a los que les falta alguno de los dos fletes. */
    public function ordersWithMissingAmounts(int $companyId, int $tripId): array;

    /** @return list<int> Números de orden de los tramos no anulados sin fecha de fin. */
    public function ordersWithMissingEndDate(int $companyId, int $tripId): array;

    /**
     * Completa la fecha de fin solo si el tramo todavía la tiene vacía y deja
     * auditoría como corrección. Devuelve false si ya tenía una fecha.
     */
    public function completeEndDate(
        int $companyId,
        int $branchId,
        int $tripId,
        int $legId,
        DateTimeImmutable $endDate,
        int $actorUserId,
        string $reason,
    ): bool;

    /**
     * Fecha de fin del último tramo del viaje, por orden.
     *
     * Es el dato con el que se completa el regreso estimado del viaje.
     */
    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable;
}
