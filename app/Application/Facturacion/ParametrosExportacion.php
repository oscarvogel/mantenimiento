<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Parámetros de exportación que publica el Portal Vogel para la Factura E.
 *
 * Las listas son catálogos de códigos y descripciones; la cotización del
 * dólar viaja como string decimal para no perder precisión.
 */
final readonly class ParametrosExportacion
{
    /**
     * @param list<array{codigo:string,descripcion:string}> $countries
     * @param list<array{codigo:string,descripcion:string}> $units
     * @param list<array{codigo:string,descripcion:string}> $incoterms
     * @param list<array{codigo:string,descripcion:string}> $languages
     */
    public function __construct(
        public array $countries,
        public array $units,
        public array $incoterms,
        public array $languages,
        public string $dolQuotation,
    ) {
    }
}
