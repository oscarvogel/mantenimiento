<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

use App\Domain\Trips\TripSettlementPayment;

interface TripSettlementPaymentRepository
{
    /**
     * Pago activo de la liquidación del viaje.
     *
     * @return array<string,mixed>|null
     */
    public function activeForTrip(int $companyId, int $tripId): ?array;

    public function add(int $tripId, int $companyId, int $branchId, TripSettlementPayment $payment, int $actorUserId): int;

    public function void(int $paymentId, int $companyId, int $actorUserId, string $reason): bool;
}
