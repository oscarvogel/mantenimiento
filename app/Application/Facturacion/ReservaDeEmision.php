<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Domain\Facturacion\Comprobante;

/**
 * Reserva de los recursos que una emisión necesita antes de llamar a ARCA.
 *
 * `bloquear` es la primera sentencia de la transacción del paso 1: bloquea la
 * fila que gobierna la reserva (el viaje, en una factura de viaje) con la
 * empresa y las sucursales del actor. Después de bloquear, la emisión busca la
 * referencia externa, arma el comprobante y reserva los tramos.
 *
 * `reservar` relee y valida los tramos dentro de la misma transacción y los
 * vincula al comprobante. Cualquier error revierte también el comprobante
 * recién creado, antes de llamar a ARCA.
 *
 * `liberar` borra los vínculos cuando el comprobante queda RECHAZADO o ERROR,
 * o cuando se descarta una emisión que ARCA no llegó a recibir.
 */
interface ReservaDeEmision
{
    /** Primera sentencia de la transacción del paso 1. */
    public function bloquear(int $companyId): void;

    /**
     * Relee y valida los tramos contra el comprobante ya armado, antes de
     * crearlo: coherencia de cliente, moneda e importe.
     */
    public function validar(int $companyId, Comprobante $comprobante): void;

    /** Relee y valida los tramos dentro de la transacción y los vincula al comprobante. */
    public function reservar(int $companyId, int $comprobanteId): void;

    /** Libera los tramos reservados por el comprobante. */
    public function liberar(int $companyId, int $comprobanteId): void;

    /** Indica si el comprobante ya tiene al menos un tramo vinculado. */
    public function tieneVinculos(int $companyId, int $comprobanteId): bool;
}
