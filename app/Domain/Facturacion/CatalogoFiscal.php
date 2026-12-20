<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

/**
 * Fuente única de los códigos de ARCA que usa la pantalla y el padrón de
 * clientes: tipos de documento del receptor y condiciones de IVA.
 *
 * Consumen esta lista la configuración de Facturación, el read model de
 * comprobantes y el maestro de clientes de Viajes. Que el código viaje con una
 * etiqueta en un solo lugar evita que una pantalla ofrezca una condición que
 * otra no reconoce al emitir.
 */
final class CatalogoFiscal
{
    /** @var array<int,string> */
    public const TIPOS_DOCUMENTO = [
        80 => 'CUIT',
        96 => 'DNI',
        99 => 'Otro',
    ];

    /** @var array<int,string> */
    public const CONDICIONES_IVA = [
        1 => 'Responsable Inscripto',
        4 => 'Exento',
        5 => 'Consumidor Final',
        6 => 'Monotributo',
        7 => 'No Categorizado',
        8 => 'Proveedor del Exterior',
        9 => 'Cliente del Exterior',
        10 => 'IVA Liberado',
        11 => 'Monotributista Social',
        13 => 'Monotributo Independiente',
    ];

    /** @return array<int,string> */
    public static function tiposDocumento(): array
    {
        return self::TIPOS_DOCUMENTO;
    }

    /** @return array<int,string> */
    public static function condicionesIva(): array
    {
        return self::CONDICIONES_IVA;
    }
}
