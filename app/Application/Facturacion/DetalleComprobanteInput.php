<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Renglón que entra desde la capa que llama al caso de uso.
 *
 * Los importes son string decimal, nunca `float`. La cantidad y el precio
 * admiten hasta cuatro decimales; el importe se deriva en el dominio. La
 * alícuota llega con su id de catálogo y su porcentaje: el cálculo es de
 * dominio y no consulta la base. El código de ARCA de la alícuota viaja
 * separado del id de catálogo porque es el valor que exige la autorización.
 */
final readonly class DetalleComprobanteInput
{
    public function __construct(
        public string $descripcion,
        public string $cantidad,
        public string $precioUnitario,
        public ?int $alicuotaIvaId,
        public string $alicuotaIvaPorcentaje,
        public ?int $equipoId = null,
        public ?int $alicuotaIvaCodigoArca = null,
        public ?int $umed = null,
        public ?string $codigoExportacion = null,
        public ?string $bonificacion = null,
    ) {
    }
}
