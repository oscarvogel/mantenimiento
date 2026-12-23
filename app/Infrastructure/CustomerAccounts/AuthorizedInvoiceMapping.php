<?php

declare(strict_types=1);

namespace App\Infrastructure\CustomerAccounts;

use DateTimeImmutable;

/**
 * Mapeo y validación compartidos del comprobante autorizado vinculado a un
 * tramo (#662). Lo usan el read model de la cola y el lookup de revalidación,
 * para que ambos ofrezcan exactamente los mismos datos.
 */
final class AuthorizedInvoiceMapping
{
    private const TIPOS = [
        1 => 'FACTURA_A',
        6 => 'FACTURA_B',
        11 => 'FACTURA_C',
        19 => 'FACTURA_E',
    ];

    private const MONEDAS = [
        'PES' => 'ARS',
        'DOL' => 'USD',
        'EUR' => 'EUR',
    ];

    /**
     * @return array{tipo:string,punto_venta:int,numero:int,numero_documento:string,fecha:string,moneda:string,cotizacion:float|null,importe_total:float}|null
     */
    public static function map(
        mixed $tipo,
        mixed $puntoVenta,
        mixed $numero,
        mixed $fecha,
        mixed $moneda,
        mixed $cotizacion,
        mixed $importeTotal,
    ): ?array {
        $tipo = self::tipo($tipo);
        $moneda = self::moneda($moneda);
        if ($tipo === null || $moneda === null) {
            return null;
        }
        if ($numero === null || ! is_numeric($numero)) {
            return null;
        }
        if ($puntoVenta === null || ! is_numeric($puntoVenta)) {
            return null;
        }
        $fechaTexto = trim((string) ($fecha ?? ''));
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaTexto);
        if ($parsed === false || $parsed->format('Y-m-d') !== $fechaTexto) {
            return null;
        }
        $total = is_numeric($importeTotal) ? (float) $importeTotal : 0.0;
        if ($total <= 0) {
            return null;
        }
        $rate = self::cotizacion($moneda, $cotizacion);
        if ($moneda !== 'ARS' && $rate === null) {
            return null;
        }

        $puntoVenta = (int) $puntoVenta;
        $numero = (int) $numero;

        return [
            'tipo' => $tipo,
            'punto_venta' => $puntoVenta,
            'numero' => $numero,
            'numero_documento' => sprintf('%04d-%08d', $puntoVenta, $numero),
            'fecha' => $fechaTexto,
            'moneda' => $moneda,
            'cotizacion' => $rate,
            'importe_total' => $total,
        ];
    }

    private static function tipo(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        return self::TIPOS[(int) $value] ?? null;
    }

    private static function moneda(mixed $value): ?string
    {
        $code = strtoupper(trim((string) ($value ?? '')));

        return self::MONEDAS[$code] ?? null;
    }

    private static function cotizacion(string $moneda, mixed $value): ?float
    {
        if ($moneda === 'ARS') {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }
        $rate = (float) $value;

        return $rate > 0 ? $rate : null;
    }
}
