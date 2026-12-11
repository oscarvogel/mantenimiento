<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\Port\FacturacionClock;
use DateTimeImmutable;

final class SystemFacturacionClock implements FacturacionClock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }
}
