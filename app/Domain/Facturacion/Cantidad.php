<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

/**
 * Cantidad de un renglón, con cuatro decimales como la columna real.
 * No puede ser negativa.
 */
final readonly class Cantidad
{
    private function __construct(private int $escalaCuatro)
    {
    }

    public static function desdeString(string $valor): self
    {
        return new self(Decimal::parse($valor, 4, 'cantidad'));
    }

    public function escalaCuatro(): int
    {
        return $this->escalaCuatro;
    }

    public function valor(): string
    {
        return Decimal::format($this->escalaCuatro, 4);
    }
}
