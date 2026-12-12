<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\Port\ComprobanteReadModel;

/**
 * Read model mínimo para probar los casos de uso de emisión sin base. Solo
 * resuelve el catálogo de alícuotas, que es lo que necesita
 * `PrepararEmisionComprobante`.
 */
final class InMemoryComprobanteReadModel implements ComprobanteReadModel
{
    /** @var array<int, list<array{id:int,codigo_arca:int,nombre:string,porcentaje:string}>> */
    private array $alicuotas = [];

    /** @param list<array{id:int,codigo_arca:int,nombre:string,porcentaje:string}> $alicuotas */
    public function registrarAlicuotas(int $companyId, array $alicuotas): void
    {
        $this->alicuotas[$companyId] = $alicuotas;
    }

    public function list(int $companyId, ComprobanteFilters $filters): array
    {
        return [
            'rows' => [],
            'pagination' => ['page' => 1, 'perPage' => $filters->perPage, 'total' => 0, 'totalPages' => 1],
        ];
    }

    public function find(int $companyId, int $comprobanteId): ?array
    {
        return null;
    }

    public function searchClientes(int $companyId, string $term, int $limit = 20): array
    {
        return [];
    }

    public function cliente(int $companyId, int $clienteId): ?array
    {
        return null;
    }

    public function alicuotas(int $companyId): array
    {
        return $this->alicuotas[$companyId] ?? [];
    }

    public function alicuota(int $companyId, int $alicuotaId): ?array
    {
        foreach ($this->alicuotas[$companyId] ?? [] as $alicuota) {
            if ($alicuota['id'] === $alicuotaId) {
                return $alicuota;
            }
        }

        return null;
    }
}
