<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts\Port;

use App\Domain\CustomerAccounts\LegForecast;
use DateTimeImmutable;

/**
 * Persistencia de la deuda prevista por tramo (#589). Nunca escribe en el libro
 * de la cuenta corriente: el previsto se muestra aparte del saldo exigible.
 */
interface LegForecastRepository
{
    public const VIGENTE = 'VIGENTE';
    public const REEMPLAZADO = 'REEMPLAZADO';
    public const CANCELADO = 'CANCELADO';
    public const FORMALIZADO = 'FORMALIZADO';

    /**
     * Previsto vigente del tramo, bloqueado para la transacción.
     *
     * @return array{id:int,forecast:LegForecast}|null
     */
    public function findActiveForUpdate(int $companyId, int $legId): ?array;

    /** Guarda una versión vigente. `$replacesId` es la versión que reemplaza, si la hay. */
    public function add(int $companyId, LegForecast $forecast, ?int $replacesId, int $userId, DateTimeImmutable $now): int;

    /** Cierra la versión vigente: libera su clave y deja estado, motivo y, al formalizar, el cargo definitivo. */
    public function close(int $companyId, int $forecastId, string $status, string $reason, ?int $chargeId, int $userId, DateTimeImmutable $now): void;

    /** @return list<int> todos los tramos del viaje, incluidos los anulados */
    public function legIdsOfTrip(int $companyId, int $tripId): array;

    /**
     * Sucursal del viaje si existe en la empresa y en las sucursales indicadas
     * (`null` = todas), bloqueando el viaje para la transacción.
     *
     * @param list<int>|null $branchIds
     */
    public function tripBranchForUpdate(int $companyId, ?array $branchIds, int $tripId): ?int;

    public function hasActiveException(int $companyId, int $tripId): bool;

    public function addException(int $companyId, int $branchId, int $tripId, string $reason, int $userId, DateTimeImmutable $now): int;

    /** Levanta la excepción vigente. Devuelve `false` si no había. */
    public function liftException(int $companyId, int $tripId, string $reason, int $userId, DateTimeImmutable $now): bool;
}
