<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\FacturacionConnection;
use App\Application\Facturacion\Port\FacturacionConnectionStore;

final class InMemoryFacturacionConnectionStore implements FacturacionConnectionStore
{
    /** @var array<int, FacturacionConnection> */
    private array $conexiones = [];

    public function registrar(int $companyId, FacturacionConnection $conexion): void
    {
        $this->conexiones[$companyId] = $conexion;
    }

    public function forCompany(int $companyId): ?FacturacionConnection
    {
        return $this->conexiones[$companyId] ?? null;
    }
}
