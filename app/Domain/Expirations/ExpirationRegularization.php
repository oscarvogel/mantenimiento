<?php

declare(strict_types=1);

namespace App\Domain\Expirations;

use DateTimeImmutable;
use DomainException;

final class ExpirationRegularization
{
    public function __construct(
        public readonly int $companyId,
        public readonly int $expirationId,
        public readonly ?int $employeeId,
        public readonly DateTimeImmutable $regularizedAt,
        public readonly DateTimeImmutable $proposedExpiresAt,
        public readonly ExpirationRegularizationStatus $status = ExpirationRegularizationStatus::PENDING,
        public readonly ?string $notes = null,
        public readonly ?int $id = null,
        public readonly ?DateTimeImmutable $issuedAt = null,
        public readonly ?string $documentNumber = null,
        /** @var array<string, mixed>|null */
        public readonly ?array $extraction = null,
    ) {
        if ($companyId <= 0 || $expirationId <= 0) {
            throw new DomainException('Empresa y vencimiento deben ser válidos.');
        }
        if ($employeeId !== null && $employeeId <= 0) {
            throw new DomainException('El empleado debe ser válido.');
        }
        if ($issuedAt !== null
            && new DateTimeImmutable($issuedAt->format('Y-m-d')) > new DateTimeImmutable($proposedExpiresAt->format('Y-m-d'))) {
            throw new DomainException('La fecha de emisión no puede ser posterior al vencimiento propuesto.');
        }
    }
}
