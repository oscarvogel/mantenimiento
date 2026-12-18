<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Domain\Chatbot\ReadCapability;
use App\Domain\Chatbot\ToolDefinition;

final class ChatbotCapabilities
{
    /** @return iterable<ToolDefinition> */
    public static function definitions(): iterable
    {
        yield ToolDefinition::read(
            name: 'listar_guias_de_uso',
            description: 'Lista el índice de guías operativas de uso del sistema disponibles en el catálogo: clave, módulo, título, para qué sirve (when_to_use) y si el usuario puede usarla (available). Usala primero ante una pregunta de uso o navegación para elegir qué guía corresponde; no devuelve pasos ni links.',
            parameters: [
                'module' => ['type' => 'string', 'description' => 'Filtra por módulo (por ejemplo trips)', 'required' => false],
            ],
            permission: 'chatbot.usar',
            handlerClass: ListUsageGuidesTool::class,
            capability: new ReadCapability(
                id: 'ACC-15',
                context: 'Chatbot',
                title: 'Listar guías de uso',
                useCase: \App\Application\Chatbot\Guide\ListUsageGuides::class,
                renderer: 'table',
            ),
        );

        yield ToolDefinition::read(
            name: 'consultar_guia_de_uso',
            description: 'Devuelve la guía operativa de uso elegida: pasos, datos requeridos, estado previo, bloqueos habituales y un link autorizado sólo cuando el estado es found. Si el usuario no tiene permiso responde forbidden sin pasos ni link. No ejecuta acciones ni consulta datos reales de un viaje.',
            parameters: [
                'guide_key' => ['type' => 'string', 'description' => 'Clave de la guía elegida del índice (por ejemplo viajes.crear)', 'required' => true],
            ],
            permission: 'chatbot.usar',
            handlerClass: GetUsageGuideTool::class,
            capability: new ReadCapability(
                id: 'ACC-16',
                context: 'Chatbot',
                title: 'Consultar guía de uso',
                useCase: \App\Application\Chatbot\Guide\GetUsageGuide::class,
                renderer: 'detail',
            ),
        );
    }
}
