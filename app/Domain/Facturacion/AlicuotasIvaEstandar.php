<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

/**
 * Alícuotas de IVA estándar de ARCA.
 *
 * Es la única fuente de la lista: la consume el seeder (cuando hay CLI) y la
 * pantalla de configuración de Facturación (en Ferozo no hay CLI). El código
 * ARCA es el que viaja en la autorización; el porcentaje se guarda como
 * DECIMAL(6,3) para que el cálculo de netos no dependa de punto flotante.
 */
final class AlicuotasIvaEstandar
{
    /** @var array<int, array{nombre: string, porcentaje: string}> */
    public const ALICUOTAS = [
        3 => ['nombre' => 'IVA 0%', 'porcentaje' => '0.000'],
        4 => ['nombre' => 'IVA 10,5%', 'porcentaje' => '10.500'],
        5 => ['nombre' => 'IVA 21%', 'porcentaje' => '21.000'],
        6 => ['nombre' => 'IVA 27%', 'porcentaje' => '27.000'],
        8 => ['nombre' => 'IVA 5%', 'porcentaje' => '5.000'],
        9 => ['nombre' => 'IVA 2,5%', 'porcentaje' => '2.500'],
    ];
}
