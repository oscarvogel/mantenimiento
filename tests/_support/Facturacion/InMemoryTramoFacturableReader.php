<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Facturacion\TramoFacturable;

final class InMemoryTramoFacturableReader implements TramoFacturableReader
{
    /** @var array<int, TramoFacturable> */
    private array $tramos = [];

    /** @var list<array{companyId:int, viajeId:int, branchIds:?array}> */
    public array $bloqueos = [];

    public function registrar(TramoFacturable ...$tramos): void
    {
        foreach ($tramos as $tramo) {
            $this->tramos[$tramo->tramoId] = $tramo;
        }
    }

    public function bloquearViaje(int $companyId, int $viajeId, ?array $branchIds): bool
    {
        $this->bloqueos[] = [
            'companyId' => $companyId,
            'viajeId' => $viajeId,
            'branchIds' => $branchIds,
        ];

        if ($companyId <= 0 || $viajeId <= 0 || $branchIds === []) {
            return false;
        }

        // El doble no modela viajes por separado de los tramos: si el pedido
        // es válido, simula que la fila del viaje existe y quedó bloqueada.
        return true;
    }

    public function tramosDeViaje(int $companyId, int $viajeId, ?array $branchIds = null): array
    {
        $tramos = array_filter(
            $this->tramos,
            static fn (TramoFacturable $tramo): bool => $tramo->viajeId === $viajeId,
        );

        return $this->ordenar($tramos);
    }

    public function porIds(int $companyId, array $tramoIds): array
    {
        $tramos = array_filter(
            $this->tramos,
            static fn (TramoFacturable $tramo): bool => in_array($tramo->tramoId, $tramoIds, true),
        );

        return $this->ordenar($tramos);
    }

    /** @param array<int, TramoFacturable> $tramos @return array<int, TramoFacturable> */
    private function ordenar(array $tramos): array
    {
        usort($tramos, static fn (TramoFacturable $a, TramoFacturable $b): int => $a->orden <=> $b->orden);

        $resultado = [];
        foreach ($tramos as $tramo) {
            $resultado[$tramo->tramoId] = $tramo;
        }

        return $resultado;
    }
}
