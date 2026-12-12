<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Estado del comprobante que facturó un tramo, para mostrar en la ficha del
 * viaje y en la ficha del comprobante.
 *
 * `numeroVisible` es el número formateado que ve el operador; `numero` el
 * entero crudo. Un comprobante autorizado trae número y CAE; uno pendiente
 * todavía no.
 */
final readonly class EstadoTramoFacturado
{
    public function __construct(
        public int $tramoId,
        public int $comprobanteId,
        public ?int $numero,
        public ?string $numeroVisible,
        public string $estado,
        public ?string $cae,
    ) {
    }
}
