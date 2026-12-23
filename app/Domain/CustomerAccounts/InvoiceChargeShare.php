<?php

declare(strict_types=1);

namespace App\Domain\CustomerAccounts;

/**
 * Parte proporcional del total de una factura electrónica que corresponde a un
 * tramo cuando una factura cubre más de un tramo (#662).
 *
 * El neto facturado de cada tramo reparte el total del comprobante (con IVA y
 * demás conceptos). Si falta el neto, se sugiere el total sin repartir.
 */
final class InvoiceChargeShare
{
    public static function suggested(float $total, float $tramoNet, float $comprobanteNet): float
    {
        if ($comprobanteNet > 0 && $tramoNet > 0) {
            return round($total * $tramoNet / $comprobanteNet, 2, PHP_ROUND_HALF_UP);
        }

        return $total;
    }
}
