<?php

declare(strict_types=1);

namespace App\Application\Gerencial\Port;

/**
 * Lectura de las OT finalizadas que alimentan el resultado gerencial de viajes.
 *
 * El puerto pertenece al consumidor (Gerencial) y devuelve costos crudos de
 * `ordenes_trabajo`; la regla de qué es un monto verificable y cómo se separan
 * los repuestos vive en el dominio de WorkOrders. No cruza empresas ni
 * sucursales fuera del scope recibido.
 */
interface MaintenanceCostReadModel
{
    /**
     * @param list<int>|null $branchIds null = todas las sucursales autorizadas; [] = ninguna
     * @param list<int>|null $equipmentIds null = todos los equipos con OT; [] = ninguno
     * @return list<array<string,mixed>>
     */
    public function orders(
        int $companyId,
        ?array $branchIds,
        string $from,
        string $to,
        ?array $equipmentIds = null,
        ?int $branchId = null,
        ?int $equipmentId = null,
    ): array;
}
