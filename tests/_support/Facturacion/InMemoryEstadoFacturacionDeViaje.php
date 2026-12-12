<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;

final class InMemoryEstadoFacturacionDeViaje implements EstadoFacturacionDeViaje
{
    /** @var array<int, EstadoTramoFacturado> */
    private array $porTramo = [];

    /** @var array<int, array{autorizados:int, pendientes:int}> */
    private array $porViaje = [];

    public function registrarTramo(EstadoTramoFacturado $estado): void
    {
        $this->porTramo[$estado->tramoId] = $estado;
    }

    public function registrarViaje(int $viajeId, int $autorizados, int $pendientes): void
    {
        $this->porViaje[$viajeId] = ['autorizados' => $autorizados, 'pendientes' => $pendientes];
    }

    public function porTramos(int $companyId, array $tramoIds): array
    {
        return array_filter(
            $this->porTramo,
            static fn (int $tramoId): bool => in_array($tramoId, $tramoIds, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    public function resumenPorViajes(int $companyId, array $viajeIds): array
    {
        return array_filter(
            $this->porViaje,
            static fn (int $viajeId): bool => in_array($viajeId, $viajeIds, true),
            ARRAY_FILTER_USE_KEY,
        );
    }
}
