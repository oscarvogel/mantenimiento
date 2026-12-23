<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

/**
 * Datos canónicos del comprobante electrónico autorizado vinculado a un tramo
 * (#662), ya mapeados a las monedas y tipos de Cuenta corriente.
 */
final readonly class LegAuthorizedInvoice
{
    public function __construct(
        public int $comprobanteId,
        public string $tipo,
        public string $numeroDocumento,
        public string $fecha,
        public string $moneda,
        public ?float $cotizacion,
    ) {
    }
}
