<?php

declare(strict_types=1);

namespace App\Domain\WorkOrders;

use DomainException;

/**
 * Línea de costo aplicada a una orden de trabajo.
 *
 * Es el snapshot que se congela al cerrar: concepto, nombre, cantidad, importe unitario
 * e importe resultante. El importe se calcula acá y no se acepta del exterior, para que
 * el total de la orden sea siempre la suma de sus líneas y no un número que alguien
 * escribió aparte.
 *
 * La aritmética es entera a propósito: cantidad con tres decimales e importe unitario
 * con cuatro se llevan a enteros y el resultado se redondea una sola vez, al centavo.
 */
final readonly class OrderCostLine
{
    public const CATEGORIA_MANO_OBRA = 'MANO_OBRA';
    public const CATEGORIA_REPUESTOS = 'REPUESTO';
    public const CATEGORIA_OTROS = 'OTRO';

    /** @var list<string> */
    public const CATEGORIAS = [self::CATEGORIA_MANO_OBRA, self::CATEGORIA_REPUESTOS, self::CATEGORIA_OTROS];

    public const ORIGEN_LISTA = 'LISTA';
    public const ORIGEN_AJUSTADO = 'AJUSTADO';
    public const ORIGEN_INFORMADO = 'INFORMADO';

    /** @var list<string> */
    public const ORIGENES = [self::ORIGEN_LISTA, self::ORIGEN_AJUSTADO, self::ORIGEN_INFORMADO];

    public const MAX_CANTIDAD_MICRO = 9_999_999;
    public const MAX_PRECIO_MICRO = 99_999_999_999;
    public const MAX_IMPORTE_CENTAVOS = 99_999_999_999_999;

    private function __construct(
        public ?int $conceptId,
        public string $category,
        public string $name,
        public string $quantity,
        public string $unitPrice,
        public string $amount,
        public string $priceOrigin,
    ) {
    }

    /**
     * @param int|null $conceptId   Concepto del catálogo, o null para una línea informada a mano.
     * @param string   $listPrice   Importe unitario vigente en el catálogo, si la línea viene de un concepto.
     */
    public static function create(?int $conceptId, string $category, string $name, mixed $quantity, mixed $unitPrice, ?string $listPrice = null): self
    {
        $normalizedCategory = strtoupper(trim($category));
        if (! in_array($normalizedCategory, self::CATEGORIAS, true)) {
            throw new DomainException('La categoría del concepto de costo no es válida.');
        }

        $normalizedName = trim($name);
        if ($normalizedName === '') {
            throw new DomainException('Cada concepto de costo debe tener un nombre.');
        }
        if (mb_strlen($normalizedName) > 120) {
            throw new DomainException('El nombre de un concepto de costo no puede superar los 120 caracteres.');
        }

        $quantityMicro = self::scaled($quantity, 3, 'La cantidad del concepto de costo');
        if ($quantityMicro <= 0) {
            throw new DomainException('La cantidad de un concepto de costo debe ser mayor a cero.');
        }
        if ($quantityMicro > self::MAX_CANTIDAD_MICRO) {
            throw new DomainException('La cantidad de un concepto de costo supera el máximo permitido.');
        }

        $priceMicro = self::scaled($unitPrice, 4, 'El importe unitario del concepto de costo');
        if ($priceMicro > self::MAX_PRECIO_MICRO) {
            throw new DomainException('El importe unitario de un concepto de costo supera el máximo permitido.');
        }

        // cantidad (1e3) × importe unitario (1e4) = valor × 1e7; el centavo es valor × 1e2.
        $amountCents = intdiv($quantityMicro * $priceMicro + 50_000, 100_000);
        if ($amountCents > self::MAX_IMPORTE_CENTAVOS) {
            throw new DomainException('El importe de un concepto de costo supera el máximo permitido.');
        }

        return new self(
            $conceptId,
            $normalizedCategory,
            $normalizedName,
            self::format($quantityMicro, 3),
            self::format($priceMicro, 4),
            self::format($amountCents, 2),
            self::resolvePriceOrigin($conceptId, $priceMicro, $listPrice === null ? null : self::scaled($listPrice, 4, 'El importe de lista')),
        );
    }

    /**
     * El origen del precio dice si el importe salió de la lista, si el operador lo ajustó
     * o si lo informó a mano sin concepto. Gerencia necesita esa distinción para no
     * presentar un precio de lista como gasto real.
     */
    public static function resolvePriceOrigin(?int $conceptId, int $priceMicro, ?int $listPriceMicro): string
    {
        if ($conceptId === null || $listPriceMicro === null) {
            return self::ORIGEN_INFORMADO;
        }

        return $priceMicro === $listPriceMicro ? self::ORIGEN_LISTA : self::ORIGEN_AJUSTADO;
    }

    /** @return array<string,mixed> */
    public function toRow(): array
    {
        return [
            'concepto_id' => $this->conceptId,
            'categoria' => $this->category,
            'nombre' => $this->name,
            'cantidad' => $this->quantity,
            'importe_unitario' => $this->unitPrice,
            'importe' => $this->amount,
            'origen_precio' => $this->priceOrigin,
        ];
    }

    public function amountCents(): int
    {
        return self::scaled($this->amount, 2, 'El importe del concepto de costo');
    }

    private static function scaled(mixed $value, int $decimals, string $label): int
    {
        $normalized = str_replace(',', '.', trim((string) ($value ?? '')));
        if ($normalized === '' || ! preg_match('/^\d+(?:\.\d{1,' . $decimals . '})?$/', $normalized)) {
            throw new DomainException($label . ' debe ser un valor no negativo con hasta ' . $decimals . ' decimales.');
        }

        [$integer, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        if (strlen($integer) > 12) {
            throw new DomainException($label . ' supera el máximo permitido.');
        }

        return ((int) $integer * (10 ** $decimals)) + (int) str_pad($fraction, $decimals, '0');
    }

    private static function format(int $scaled, int $decimals): string
    {
        $divisor = 10 ** $decimals;

        return intdiv($scaled, $divisor) . '.' . str_pad((string) ($scaled % $divisor), $decimals, '0', STR_PAD_LEFT);
    }
}
