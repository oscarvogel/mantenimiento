<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Domain\Trips\TripLegCorrectionReason;
use DomainException;

final readonly class CorrectTripLegCommand
{
    public function __construct(
        public int $legId,
        public AddTripLegCommand $leg,
        public string $reason,
    ) {
    }

    /** @param array<string,mixed> $input */
    public static function fromInput(array $input): self
    {
        $legId = filter_var($input['leg_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($legId === false) {
            throw new DomainException('El tramo a corregir no es válido.');
        }

        $reason = TripLegCorrectionReason::desdeString((string) ($input['motivo_correccion'] ?? ''));

        return new self(
            (int) $legId,
            AddTripLegCommand::fromInput($input),
            $reason->valor(),
        );
    }
}
