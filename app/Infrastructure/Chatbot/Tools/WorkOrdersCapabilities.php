<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Domain\Chatbot\ReadCapability;
use App\Domain\Chatbot\ToolDefinition;

final class WorkOrdersCapabilities
{
    /** @return iterable<ToolDefinition> */
    public static function definitions(): iterable
    {
        yield ToolDefinition::read(
            name: 'listar_ordenes_trabajo',
            description: 'Lista órdenes de trabajo con filtros por estado, equipo, origen y fechas. ESTA es la tool obligatoria para preguntas como "qué OT tengo abiertas", "qué órdenes están abiertas", "qué OT tengo pendientes" o "qué órdenes están en proceso". No responder esas preguntas con planes preventivos. Devuelve links generados por backend.',
            parameters: [
                'state' => ['type' => 'string', 'description' => 'Estado opcional en lenguaje natural: abierta, pendiente, en proceso, espera repuestos, cerrada/finalizada o cancelada', 'required' => false],
                'states' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 64], 'maxItems' => 12, 'description' => 'Lista opcional de estados', 'required' => false],
                'equipment_id' => ['type' => 'integer', 'description' => 'ID interno del equipo si se desea filtrar', 'required' => false],
                'origin' => ['type' => 'string', 'enum' => ['PREVENTIVO', 'CORRECTIVO'], 'description' => 'PREVENTIVO o CORRECTIVO', 'required' => false],
                'from' => ['type' => 'string', 'format' => 'date', 'description' => 'Fecha desde YYYY-MM-DD', 'required' => false],
                'to' => ['type' => 'string', 'format' => 'date', 'description' => 'Fecha hasta YYYY-MM-DD', 'required' => false],
                'limit' => ['type' => 'integer', 'maximum' => 25, 'description' => 'Máximo a devolver (default 20, max 25)', 'required' => false],
            ],
            permission: 'ordenes.ver',
            handlerClass: ListWorkOrdersTool::class,
            capability: new ReadCapability(
                id: 'SOL-03',
                context: 'WorkOrders',
                title: 'Listar órdenes de trabajo',
                useCase: \App\Application\Chatbot\Port\WorkOrderListReadModel::class,
                renderer: 'table',
                resolvers: ['equipo'],
            ),
        );

        yield ToolDefinition::read(
            name: 'consultar_orden_trabajo',
            description: 'Consulta el detalle completo de una OT ya identificada: equipo, estado, servicio, fechas, tareas, costos disponibles y links generados por backend.',
            parameters: [
                'work_order_id' => ['type' => 'integer', 'description' => 'ID interno de la orden de trabajo'],
            ],
            permission: 'ordenes.ver',
            handlerClass: ConsultWorkOrderTool::class,
            capability: new ReadCapability(
                id: 'SOL-05',
                context: 'WorkOrders',
                title: 'Consultar orden de trabajo',
                useCase: \App\Application\WorkOrders\Port\WorkOrderPrintReadModel::class,
                renderer: 'detail',
                resolvers: ['ot'],
            ),
        );
    }
}
