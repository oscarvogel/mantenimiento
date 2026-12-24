<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use DateTimeImmutable;

/**
 * Datos de emisión tal como los arma la capa que llama, todavía sin el
 * porcentaje de IVA resuelto. El preparador completa el comando de emisión con
 * el catálogo de la empresa.
 */
final readonly class ComprobanteEmisionInput
{
    /**
     * @param list<ComprobanteLineaInput> $renglones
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
        public bool $confirmaDiferencia = false,
    ) {
    }
}
