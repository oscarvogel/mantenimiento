<?php

declare(strict_types=1);

namespace App\Application\Trips;

/**
 * Estado de facturación de un viaje, derivado de sus tramos activos.
 *
 * Es una regla de Viajes: Facturación solo responde qué comprobante tiene cada
 * tramo. El agregado se calcula acá, sin base ni framework, para poder
 * probarlo y para que el listado y el detalle usen el mismo criterio.
 *
 * Estados:
 * - `no_facturable`: el viaje está cancelado, no tiene tramos activos, o
 *   ninguno de sus tramos puede facturarse (abiertos, sin cliente con datos
 *   fiscales o sin flete en pesos).
 * - `sin_facturar`: hay al menos un tramo facturable y ninguno vinculado.
 * - `en_proceso`: hay emisiones pendientes y ninguna autorizada.
 * - `parcial`: algunos tramos quedaron facturados y otros no.
 * - `facturado`: todos los tramos activos están en un comprobante autorizado.
 */
final class EstadoFacturacionDeViajeResumen
{
    public const NO_FACTURABLE = 'no_facturable';
    public const SIN_FACTURAR = 'sin_facturar';
    public const PARCIAL = 'parcial';
    public const FACTURADO = 'facturado';
    public const EN_PROCESO = 'en_proceso';

    private const ETIQUETAS = [
        self::NO_FACTURABLE => 'No facturable',
        self::SIN_FACTURAR => 'Sin facturar',
        self::PARCIAL => 'Parcial',
        self::FACTURADO => 'Facturado',
        self::EN_PROCESO => 'En proceso',
    ];

    private const AUTORIZADO = 'AUTORIZADO';
    private const PENDIENTE = 'PENDIENTE';

    /**
     * Agregado del viaje con la información completa del detalle: por cada
     * tramo activo, si se puede facturar y, si está vinculado, el estado de su
     * comprobante.
     *
     * @param list<array{facturable:bool, estado:?string}> $tramos
     */
    public static function porTramos(bool $cancelado, array $tramos): string
    {
        $total = count($tramos);
        if ($cancelado || $total === 0) {
            return self::NO_FACTURABLE;
        }

        $autorizados = 0;
        $pendientes = 0;
        $facturables = 0;
        foreach ($tramos as $tramo) {
            $estado = $tramo['estado'] ?? null;
            if ($estado === self::AUTORIZADO) {
                $autorizados++;
            } elseif ($estado === self::PENDIENTE) {
                $pendientes++;
            }
            if (($tramo['facturable'] ?? false) === true) {
                $facturables++;
            }
        }

        if ($autorizados === $total) {
            return self::FACTURADO;
        }
        if ($pendientes > 0 && $autorizados === 0) {
            return self::EN_PROCESO;
        }
        if (($autorizados + $pendientes) > 0) {
            return self::PARCIAL;
        }
        if ($facturables === 0) {
            return self::NO_FACTURABLE;
        }

        return self::SIN_FACTURAR;
    }

    /**
     * Agregado del listado, donde solo se conocen los conteos del vínculo y
     * la cantidad de tramos activos. No se arriesga `no_facturable` por falta
     * de información: sin vínculos y con tramos se informa `sin_facturar`.
     */
    public static function porConteos(bool $cancelado, int $totalTramos, int $autorizados, int $pendientes): string
    {
        if ($cancelado || $totalTramos <= 0) {
            return self::NO_FACTURABLE;
        }
        if ($autorizados >= $totalTramos) {
            return self::FACTURADO;
        }
        if ($pendientes > 0 && $autorizados === 0) {
            return self::EN_PROCESO;
        }
        if (($autorizados + $pendientes) > 0) {
            return self::PARCIAL;
        }

        return self::SIN_FACTURAR;
    }

    public static function label(string $estado): string
    {
        return self::ETIQUETAS[$estado] ?? $estado;
    }
}
