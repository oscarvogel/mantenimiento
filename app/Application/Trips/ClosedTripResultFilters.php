<?php

declare(strict_types=1);

namespace App\Application\Trips;

use DateTimeImmutable;
use DomainException;

/**
 * Filtros del resultado gerencial de viajes cerrados.
 *
 * El período es obligatorio en la práctica: si no viene, se usa el mes en
 * curso. La fecha que manda es la de cierre (`fecha_regreso_real`), porque el
 * resultado del viaje se consolida recién al cerrarlo.
 */
final readonly class ClosedTripResultFilters
{
    public const SORTS = ['margen_desc', 'margen_asc', 'fecha_desc'];

    public function __construct(
        public string $from,
        public string $to,
        public ?int $branchId = null,
        public ?int $equipmentId = null,
        public ?int $driverId = null,
        public ?int $customerId = null,
        public string $sort = 'margen_desc',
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

        $sort = trim((string) ($query['orden'] ?? 'margen_desc'));
        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'margen_desc';
        }

        return new self(
            $from,
            $to,
            self::positiveInt($query['sucursal'] ?? null, 'La sucursal'),
            self::positiveInt($query['equipo'] ?? null, 'El equipo'),
            self::positiveInt($query['chofer'] ?? null, 'El chofer'),
            self::positiveInt($query['cliente'] ?? null, 'El cliente'),
            $sort,
        );
    }

    /** @return array{from:string,to:string,branchId:?int,equipmentId:?int,driverId:?int,customerId:?int,sort:string} */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'branchId' => $this->branchId,
            'equipmentId' => $this->equipmentId,
            'driverId' => $this->driverId,
            'customerId' => $this->customerId,
            'sort' => $this->sort,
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
}
