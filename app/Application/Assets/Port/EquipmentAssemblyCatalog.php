<?php

declare(strict_types=1);

namespace App\Application\Assets\Port;

/**
 * Composición de un camión (tractor) y sus semirremolques vigentes para la
 * pantalla de armado de neumáticos. Responde Assets, dueño de `equipos`,
 * `tipos_equipo` y `equipo_relaciones`.
 *
 * Los ítems incluyen el km actual de la unidad (`km_actual`, nullable) y si su
 * tipo controla km (`controla_km`). El rol tractor/semi se deduce del nombre
 * del tipo de equipo con el criterio ya vigente en este adaptador: es deuda
 * conocida que no se duplica ni se cambia en este contrato.
 */
interface EquipmentAssemblyCatalog
{
    /**
     * Tractores activos en el alcance de sucursales indicado.
     *
     * @param list<int>|null $branchIds null = todas las sucursales de la empresa
     * @return list<array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool}>
     */
    public function activeTractors(int $companyId, ?array $branchIds): array;

    /**
     * Semirremolques vigentes enganchados a los tractores indicados, indexados
     * por tractor. La relación `TRACTOR_ACOPLADO` se acepta en las dos
     * direcciones (se pudo crear desde la ficha del tractor o del semi) y solo
     * cuenta mientras `hasta IS NULL`. Un tractor puede llevar varios semis
     * (bitrén); un semi no se muestran si está fuera del alcance.
     *
     * @param list<int> $tractorIds
     * @param list<int>|null $branchIds
     * @return array<int, list<array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool}>>
     */
    public function activeTrailersByTractor(int $companyId, array $tractorIds, ?array $branchIds): array;

    /**
     * Equipo activo en el alcance, con sus flags de rol. Null si no existe en
     * la empresa, está dado de baja/inactivo o queda fuera de las sucursales.
     *
     * @param list<int>|null $branchIds
     * @return array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool, tractor: bool, trailer: bool}|null
     */
    public function assemblyEquipmentById(int $companyId, int $equipmentId, ?array $branchIds): ?array;
}
