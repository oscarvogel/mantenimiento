<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use DomainException;

/**
 * QR fiscal de ARCA (RG 4291/2018 y complementarias).
 *
 * El payload oficial es un JSON en base64 dentro de la URL
 * `https://www.afip.gob.ar/fe/qr/?p=...`. El CUIT del campo `cuit` es el del
 * certificado que firmó el comprobante, no el CUIT legal que muestra el
 * encabezado: por eso un comprobante de homologación puede tener los dos
 * distintos.
 *
 * Los valores numéricos viajan como números, como los define la especificación
 * de ARCA; la fecha va en formato `YYYY-MM-DD`, la moneda en tres letras
 * (`PES`) y el código de autorización es `E` (CAE).
 */
final class QrFiscal
{
    public const BASE_URL = 'https://www.afip.gob.ar/fe/qr/?p=';

    /**
     * @param array{
     *     fecha:string,
     *     cuit:string,
     *     punto_venta:int,
     *     tipo_comprobante:int,
     *     numero:int,
     *     importe:string|int|float,
     *     moneda:string,
     *     cotizacion:string|int|float,
     *     tipo_documento:int,
     *     documento:string,
     *     cae:string
     * } $ficha
     */
    public static function url(array $ficha): string
    {
        foreach (['fecha', 'cuit', 'punto_venta', 'tipo_comprobante', 'numero', 'importe', 'moneda', 'cotizacion', 'tipo_documento', 'documento', 'cae'] as $campo) {
            if (! array_key_exists($campo, $ficha)) {
                throw new DomainException('Falta el dato "' . $campo . '" para armar el QR fiscal.');
            }
        }

        $documento = preg_replace('/\D+/', '', (string) $ficha['documento']) ?? '';

        $payload = [
            'ver' => 1,
            'fecha' => (string) $ficha['fecha'],
            'cuit' => (int) $ficha['cuit'],
            'ptoVta' => (int) $ficha['punto_venta'],
            'tipoCmp' => (int) $ficha['tipo_comprobante'],
            'nroCmp' => (int) $ficha['numero'],
            'importe' => (float) $ficha['importe'],
            'moneda' => (string) $ficha['moneda'],
            'ctz' => (float) $ficha['cotizacion'],
            'tipoDocRec' => (int) $ficha['tipo_documento'],
            'nroDocRec' => (int) $documento,
            'tipoCodAut' => 'E',
            'codAut' => (int) $ficha['cae'],
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new DomainException('No se pudo armar el payload del QR fiscal.');
        }

        return self::BASE_URL . urlencode(base64_encode($json));
    }
}
