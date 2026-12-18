<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Domain\Chatbot\ReadCapability;
use App\Domain\Chatbot\ToolDefinition;

final class MeasurementCapabilities
{
    /** @return iterable<ToolDefinition> */
    public static function definitions(): iterable
    {
        yield ToolDefinition::read(
            name: 'consultar_ultima_lectura',
            description: 'Obtiene la última lectura registrada de kilómetros y/o horas de un equipo ya identificado. Es la tool preferida para preguntas como "cuántos km tiene", "cuántas horas tiene", "qué kilometraje tiene" o "cuál fue la última lectura". No usar tools de planes para esas preguntas.',
            parameters: [
                'equipment_id' => ['type' => 'integer', 'description' => 'ID interno del equipo previamente resuelto'],
            ],
            permission: 'lecturas.ver',
            handlerClass: ConsultLatestReadingTool::class,
            capability: new ReadCapability(
                id: 'LEC-02',
                context: 'Measurement',
                title: 'Consultar última lectura',
                useCase: \App\Application\Measurement\ListReadingHistoryHandler::class,
                renderer: 'detail',
                resolvers: ['equipo'],
            ),
        );
    }
}
