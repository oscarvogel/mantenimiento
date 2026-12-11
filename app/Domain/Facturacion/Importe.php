<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DomainException;

/**
 * Importe monetario de Facturación: string decimal con dos decimales, nunca
 * negativo.
 *
 * Se guarda en centavos enteros para que sumar no introduzca error binario.
 * `valor()` devuelve siempre la forma canónica que espera ARCA ("1210.00").
 */
final readonly class Importe
{
    private function __construct(private int $centavos)
    {
    }

    public static function desdeString(string $valor): self
    {
        return new self(Decimal::parse($valor, 2, 'importe'));
    }

    public static function desdeCentavos(int $centavos): self
    {
        if ($centavos < 0) {
            throw new DomainException('Un importe de Facturación no puede ser negativo.');
        }

        return new self($centavos);
    }

    public static function cero(): self
    {
        return new self(0);
    }

    public function centavos(): int
    {
        return $this->centavos;
    }

    public function valor(): string
    {
        return Decimal::format($this->centavos, 2);
    }

    public function sumar(self $otro): self
    {
        return new self(Decimal::sum($this->centavos, $otro->centavos));
    }

    public function esCero(): bool
    {
        return $this->centavos === 0;
    }

    public function igualA(self $otro): bool
    {
        return $this->centavos === $otro->centavos;
    }
}
