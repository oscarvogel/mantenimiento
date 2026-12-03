<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

use App\Application\Trips\FuelConsumptionReportRow;

/**
 * Lee el reporte de consumos de la tarjeta de combustible.
 *
 * El adaptador es el único que conoce el formato XLSX: devuelve filas planas
 * ya normalizadas. Un problema de una fila no invalida el archivo completo:
 * viaja en `errors` para que la vista previa lo muestre antes de importar.
 */
interface FuelConsumptionReportReader
{
    /** @return list<FuelConsumptionReportRow> */
    public function read(string $path): array;
}
