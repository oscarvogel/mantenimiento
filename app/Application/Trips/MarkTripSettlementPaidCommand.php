<?php

declare(strict_types=1);

namespace App\Application\Trips;

use DateTimeImmutable;

final readonly class MarkTripSettlementPaidCommand
{
    public function __construct(
        public int $tripId,
        public ?DateTimeImmutable $paidAt = null,
        public ?int $paymentMethodId = null,
        public ?string $receipt = null,
        public ?string $notes = null,
    ) {
    }
}
