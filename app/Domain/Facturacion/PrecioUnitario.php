<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

/**
 * Precio unitario de un renglón, con cuatro decimales como la columna real.
 * No puede ser negativo.
 */
final readonly class PrecioUnitario
{
    private function __construct(private int $escalaCuatro)
    {
    }

    public static function desdeString(string $valor): self
    {
        return new self(Decimal::parse($valor, 4, 'precio unitario'));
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
