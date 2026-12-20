<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

/** Base imponible e IVA calculados para una alícuota. */
final readonly class AlicuotaCalculada
{
    public function __construct(
        public ?int $alicuotaIvaId,
        public string $porcentaje,
        public Importe $baseImponible,
        public Importe $importe,
        public ?int $codigoArca = null,
    ) {
    }
}
