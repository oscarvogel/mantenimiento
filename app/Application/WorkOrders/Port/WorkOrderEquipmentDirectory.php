<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\Port;

/**
 * Identifica la empresa y la sucursal reales de un equipo.
 *
 * La gomería no puede confiar en la sucursal del neumático: si el neumático se
 * movió a un depósito de otra sucursal, la orden tiene que quedar en el
 * historial del equipo al que pertenece. WorkOrders lee el equipo por su
 * identificador y no comparte el agregado con Registro de activos.
 */
interface WorkOrderEquipmentDirectory
{
    /**
     * @return array{companyId:int, branchId:int}|null null si el equipo no existe
     */
    public function find(int $equipmentId): ?array;
}
