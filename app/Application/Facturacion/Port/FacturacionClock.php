<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use DateTimeImmutable;

interface FacturacionClock
{
    public function now(): DateTimeImmutable;
}
