<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use DateTimeImmutable;

/**
 * Comprobante ya emitido que se asocia a otro, tipicamente el original de una
 * nota de credito.
 *
 * ARCA no tiene una operacion de anulacion: un comprobante con CAE se revierte
 * emitiendo una nota de credito con el comprobante asociado, y esa nota se
 * autoriza con el mismo `authorize()`. El asociado viaja como `CbtesAsoc`.
 */
final readonly class ComprobanteAsociado
{
    public function __construct(
        public int $tipo,
        public int $puntoVenta,
        public int $numero,
        public ?string $cuit = null,
        public ?DateTimeImmutable $fecha = null,
    ) {
    }
}
