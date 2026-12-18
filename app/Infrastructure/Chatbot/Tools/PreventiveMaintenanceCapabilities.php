<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Domain\Chatbot\ReadCapability;
use App\Domain\Chatbot\ToolDefinition;

final class PreventiveMaintenanceCapabilities
{
    /** @return iterable<ToolDefinition> */
    public static function definitions(): iterable
    {
        yield ToolDefinition::read(
            name: 'consultar_planes_equipo',
            description: 'Consulta planes preventivos activos de un equipo ya resuelto. Usar únicamente cuando la intención sea mantenimiento preventivo, vencimientos, próximos servicios o planes. Si el usuario indicó un identificador nuevo y no existe equipment_id confirmado, usar primero buscar_equipo. No usar esta tool para contestar solo kilometraje u horas.',
            parameters: [
                'equipment_id' => ['type' => 'integer', 'description' => 'ID interno del equipo obtenido previamente'],
                'state' => ['type' => 'string', 'enum' => ['AL_DIA', 'PROXIMO', 'VENCIDO', 'SIN_DATOS'], 'description' => 'Filtro opcional: AL_DIA, PROXIMO, VENCIDO o SIN_DATOS', 'required' => false],
            ],
            permission: 'planes.ver',
            handlerClass: ConsultEquipmentPlansTool::class,
            capability: new ReadCapability(
                id: 'MPP-03',
                context: 'PreventiveMaintenance',
                title: 'Consultar planes de equipo',
                useCase: \App\Application\PreventiveMaintenance\ListPreventivePlansHandler::class,
                renderer: 'table',
                resolvers: ['equipo'],
            ),
        );

        yield ToolDefinition::read(
            name: 'listar_equipos_por_estado_plan',
            description: 'Lista equipos con planes preventivos en el estado indicado (VENCIDO, PROXIMO, AL_DIA, SIN_DATOS). Usar solo para intención preventiva. Cada plan incluye cuánto falta o cuánto se superó el objetivo y links generados por backend.',
            parameters: [
                'state' => ['type' => 'string', 'enum' => ['AL_DIA', 'PROXIMO', 'VENCIDO', 'SIN_DATOS'], 'description' => 'Estado a buscar: VENCIDO, PROXIMO, AL_DIA o SIN_DATOS'],
                'limit' => ['type' => 'integer', 'maximum' => 20, 'description' => 'Máximo de equipos a devolver (default 20, max 20)', 'required' => false],
            ],
            permission: 'planes.ver',
            handlerClass: ListEquipmentByPlanStateTool::class,
            capability: new ReadCapability(
                id: 'MPP-04',
                context: 'PreventiveMaintenance',
                title: 'Listar equipos por estado del plan',
                useCase: \App\Application\PreventiveMaintenance\ListPreventivePlansHandler::class,
                renderer: 'table',
            ),
        );
    }
}
