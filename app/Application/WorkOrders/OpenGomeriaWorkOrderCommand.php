<?php

declare(strict_types=1);

namespace App\Application\WorkOrders;

use DateTimeImmutable;

/**
 * Solicitud de apertura de una OT con origen `GOMERIA`.
 *
 * Es el comando propio del contexto de órdenes. Neumáticos llega hasta acá a
 * través de su puerto `GomeriaOrderLauncher`, que traduce
 * `LaunchGomeriaOrderCommand` a este comando.
 */
final readonly class OpenGomeriaWorkOrderCommand
{
    public function __construct(
        public int $companyId,
        public int $branchId,
        public int $equipmentId,
        public int $neumaticId,
        public string $reason,
        public int $kilometers,
        public DateTimeImmutable $at,
    ) {
    }
}
