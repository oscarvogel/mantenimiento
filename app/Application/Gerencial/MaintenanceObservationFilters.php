<?php

declare(strict_types=1);

namespace App\Application\Gerencial;

use DateTimeImmutable;
use DomainException;

/**
 * Filtros del listado de OT observadas del resultado gerencial.
 *
 * El período sigue la misma fecha que el resultado de viajes: finalización de
 * la OT. El motivo permite abrir el listado desde cada contador sin perder el
 * scope de camión y período.
 */
final readonly class MaintenanceObservationFilters
{
    public const REASONS = ['sin_monto', 'sin_conversion', 'sin_desglose', 'todas'];
    public const DEFAULT_REASON = 'sin_monto';

    public function __construct(
        public string $from,
        public string $to,
        public ?int $branchId = null,
        public ?int $equipmentId = null,
        public string $reason = self::DEFAULT_REASON,
        public bool $includeParts = true,
    ) {
    }

    /** @param array<string,mixed> $query */
    public static function fromQuery(array $query, ?DateTimeImmutable $today = null): self
    {
        $today ??= new DateTimeImmutable('today');
        $from = self::date($query['desde'] ?? null, 'La fecha desde')
            ?? $today->modify('first day of this month')->format('Y-m-d');
        $to = self::date($query['hasta'] ?? null, 'La fecha hasta')
            ?? $today->format('Y-m-d');
        if ($from > $to) {
            throw new DomainException('La fecha desde no puede ser posterior a la fecha hasta.');
        }

        $reason = trim((string) ($query['motivo'] ?? self::DEFAULT_REASON));
        if (! in_array($reason, self::REASONS, true)) {
            $reason = self::DEFAULT_REASON;
        }

        $includeParts = ! self::isFalse($query['incluir_repuestos'] ?? null);

        return new self(
            $from,
            $to,
            self::positiveInt($query['sucursal'] ?? null, 'La sucursal'),
            self::positiveInt($query['equipo'] ?? null, 'El equipo'),
            $reason,
            $includeParts,
        );
    }

    /** @return array{from:string,to:string,branchId:?int,equipmentId:?int,reason:string,includeParts:bool} */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'branchId' => $this->branchId,
            'equipmentId' => $this->equipmentId,
            'reason' => $this->reason,
            'includeParts' => $this->includeParts,
        ];
    }

    private static function date(mixed $value, string $label): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $raw) {
            throw new DomainException($label . ' no es una fecha válida (AAAA-MM-DD).');
        }

        return $raw;
    }

    private static function positiveInt(mixed $value, string $label): ?int
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }
        $parsed = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($parsed === false) {
            throw new DomainException($label . ' indicada no es válida.');
        }

        return (int) $parsed;
    }

    private static function isFalse(mixed $value): bool
    {
        return in_array(strtolower(trim((string) ($value ?? ''))), ['0', 'false', 'no', 'off'], true);
    }
}
