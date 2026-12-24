<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

use App\Domain\Trips\TripLegCommercialData;

/**
 * Lectura acotada de los datos comerciales guardados de los tramos de un viaje.
 *
 * Vive en un puerto propio para comparar una edición contra lo guardado sin
 * ampliar `TripLegRepository` ni tocar las tablas de Viajes desde Facturación.
 */
interface TripLegCommercialLookup
{
    /** Valores guardados del tramo vigente (no anulado) del viaje y la empresa. */
    public function find(int $companyId, int $tripId, int $legId): ?TripLegCommercialData;

    /** @return list<int> ids de los tramos no anulados del viaje */
    public function activeLegIds(int $companyId, int $tripId): array;
}
