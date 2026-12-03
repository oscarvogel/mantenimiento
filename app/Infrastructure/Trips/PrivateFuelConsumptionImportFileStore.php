<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Trips\Port\FuelConsumptionImportFileStore;
use DomainException;
use RuntimeException;

/**
 * Almacenamiento privado del reporte de consumos.
 *
 * Ruta: writable/uploads/trip-fuel-consumption/{empresa}/{viaje}/{usuario}/{token}.xlsx
 * El token no reemplaza la autorización: el controlador vuelve a validar
 * empresa, sucursal y permiso en cada paso.
 */
final class PrivateFuelConsumptionImportFileStore implements FuelConsumptionImportFileStore
{
    public function __construct(
        private readonly string $rootPath = WRITEPATH . 'uploads/trip-fuel-consumption',
    ) {
    }

    public function store(string $temporaryPath, int $companyId, int $actorUserId, int $tripId): string
    {
        if (! is_file($temporaryPath) || $companyId <= 0 || $actorUserId <= 0 || $tripId <= 0) {
            throw new RuntimeException('No se pudo acceder al reporte temporal.');
        }

        $token = bin2hex(random_bytes(24));
        $directory = $this->directory($companyId, $actorUserId, $tripId);
        $destination = $directory . DIRECTORY_SEPARATOR . $token . '.xlsx';
        if (! copy($temporaryPath, $destination)) {
            throw new RuntimeException('No se pudo guardar el reporte de consumos.');
        }
        @chmod($destination, 0660);

        return $token;
    }

    public function pathFor(int $companyId, int $actorUserId, int $tripId, string $token): string
    {
        $token = $this->normalizeToken($token);
        $path = $this->directory($companyId, $actorUserId, $tripId) . DIRECTORY_SEPARATOR . $token . '.xlsx';
        if (! is_file($path)) {
            throw new DomainException('La vista previa venció. Volvé a subir el reporte de consumos.');
        }

        return $path;
    }

    public function discard(int $companyId, int $actorUserId, int $tripId, string $token): void
    {
        try {
            $path = $this->pathFor($companyId, $actorUserId, $tripId, $token);
        } catch (DomainException) {
            return;
        }
        @unlink($path);
    }

    public function cleanUp(int $olderThanSeconds = 86400): void
    {
        $limit = time() - max(0, $olderThanSeconds);
        foreach (glob(rtrim($this->rootPath, '\\/') . '/*/*/*/*.xlsx') ?: [] as $file) {
            $modified = @filemtime($file);
            if ($modified !== false && $modified < $limit) {
                @unlink($file);
            }
        }
    }

    private function directory(int $companyId, int $actorUserId, int $tripId): string
    {
        if ($companyId <= 0 || $actorUserId <= 0 || $tripId <= 0) {
            throw new DomainException('La importación solicitada no es válida.');
        }
        $directory = rtrim($this->rootPath, '\\/')
            . DIRECTORY_SEPARATOR . $companyId
            . DIRECTORY_SEPARATOR . $tripId
            . DIRECTORY_SEPARATOR . $actorUserId;
        if (! is_dir($directory) && ! mkdir($directory, 0770, true) && ! is_dir($directory)) {
            throw new RuntimeException('No se pudo crear el almacenamiento privado del reporte.');
        }

        return $directory;
    }

    private function normalizeToken(string $token): string
    {
        $token = strtolower(trim($token));
        if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
            throw new DomainException('La vista previa no es válida. Volvé a subir el reporte de consumos.');
        }

        return $token;
    }
}
