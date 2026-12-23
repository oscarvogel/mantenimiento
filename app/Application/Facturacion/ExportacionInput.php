<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use DateTimeImmutable;

/**
 * Datos de operación de la Factura E que llegan de la pantalla.
 *
 * Solo contiene los datos de la operación: el país destino, el domicilio y
 * los identificadores del receptor salen del padrón de clientes al emitir.
 */
final readonly class ExportacionInput
{
    public function __construct(
        public int $tipoExpo,
        public string $formaPago,
        public ?string $incoterms,
        public ?string $incotermsDs,
        public int $idiomaCbte = 1,
        public ?DateTimeImmutable $fechaPago = null,
        public ?string $permisoExistente = null,
    ) {
    }
}
