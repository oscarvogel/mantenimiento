<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Renglón que llega de la pantalla antes de resolver la alícuota contra el
 * catálogo de la empresa. Solo lleva el id de catálogo: el porcentaje no se
 * confía al navegador.
 */
final readonly class ComprobanteLineaInput
{
    public function __construct(
        public string $descripcion,
        public string $cantidad,
        public string $precioUnitario,
        public int $alicuotaIvaId,
        public ?int $umed = null,
        public ?string $codigoExportacion = null,
        public ?string $bonificacion = null,
    ) {
    }
}
