<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

/**
 * Guarda el XLSX privado entre la carga y la confirmación de la importación.
 *
 * El archivo nunca queda en la carpeta pública: se guarda bajo una ruta
 * privada por empresa, viaje y usuario, con un token aleatorio. Así una vista
 * previa abierta en un navegador no habilita a otro usuario ni a otro viaje.
 */
interface FuelConsumptionImportFileStore
{
    public function store(string $temporaryPath, int $companyId, int $actorUserId, int $tripId): string;

    public function pathFor(int $companyId, int $actorUserId, int $tripId, string $token): string;

    public function discard(int $companyId, int $actorUserId, int $tripId, string $token): void;

    public function cleanUp(int $olderThanSeconds = 86400): void;
}
