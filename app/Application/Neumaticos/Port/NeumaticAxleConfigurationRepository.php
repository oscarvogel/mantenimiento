<?php

declare(strict_types=1);

namespace App\Application\Neumaticos\Port;

use App\Domain\Neumaticos\NeumaticAxleLayout;

/**
 * Configuración de ejes de una unidad para el armado de neumáticos.
 *
 * La configuración vigente se reemplaza completa dentro de la transacción del
 * caso de uso que guarda (`NeumaticsUnitOfWork`). No guarda historial.
 */
interface NeumaticAxleConfigurationRepository
{
    /**
     * Null cuando el equipo todavía no tiene una configuración guardada.
     */
    public function forEquipment(int $companyId, int $equipmentId): ?NeumaticAxleLayout;

    /**
     * Reemplaza los ejes del equipo. Debe ejecutarse dentro de la transacción
     * del caso de uso: borra la configuración anterior e inserta la nueva.
     */
    public function replace(int $companyId, int $equipmentId, NeumaticAxleLayout $layout, int $actorUserId): void;
}
