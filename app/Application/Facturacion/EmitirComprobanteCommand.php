<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use DateTimeImmutable;

/**
 * Comando de emisión de un comprobante.
 *
 * `referenciaExterna` es la clave de idempotencia: la genera quien solicita la
 * emisión y se reutiliza en el reintento y en la consulta de estado. No se
 * inventa una nueva mientras el estado sea incierto.
 */
final readonly class EmitirComprobanteCommand
{
    /**
     * @param list<DetalleComprobanteInput> $renglones
     */
    public function __construct(
        public int $clienteId,
        public int $tipoComprobante,
        public int $puntoVenta,
        public DateTimeImmutable $fecha,
        public string $referenciaExterna,
        public array $renglones,
        public int $concepto = 1,
        public string $moneda = 'PES',
        public string $cotizacion = '1.0000',
        public ?DateTimeImmutable $fechaServicioDesde = null,
        public ?DateTimeImmutable $fechaServicioHasta = null,
        public ?DateTimeImmutable $fechaVencimientoPago = null,
        public ?string $observaciones = null,
        public ?ExportacionInput $exportacion = null,
    ) {
    }
}
