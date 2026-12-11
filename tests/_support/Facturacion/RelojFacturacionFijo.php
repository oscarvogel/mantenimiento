<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\Port\FacturacionClock;
use DateTimeImmutable;

final readonly class RelojFacturacionFijo implements FacturacionClock
{
    public function __construct(private DateTimeImmutable $ahora)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->ahora;
    }
}
