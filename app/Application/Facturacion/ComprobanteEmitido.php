<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use DateTimeImmutable;

/**
 * Resultado de emitir o consultar un comprobante.
 *
 * Un rechazo, un pendiente o un error del portal son resultados con estado y
 * mensaje, no excepciones: el operador tiene que verlos. `existente` indica
 * que la referencia ya estaba emitida y se devolvió el comprobante previo
 * (idempotencia).
 */
final readonly class ComprobanteEmitido
{
    public function __construct(
        public int $comprobanteId,
        public string $estado,
        public string $referenciaExterna,
        public ?int $numero = null,
        public ?string $cae = null,
        public ?DateTimeImmutable $caeVencimiento = null,
        public ?string $codigo = null,
        public ?string $mensaje = null,
        public bool $existente = false,
    ) {
    }
}
