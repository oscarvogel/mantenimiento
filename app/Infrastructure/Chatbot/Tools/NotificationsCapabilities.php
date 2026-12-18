<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Domain\Chatbot\ReadCapability;
use App\Domain\Chatbot\ToolDefinition;

final class NotificationsCapabilities
{
    /** @return iterable<ToolDefinition> */
    public static function definitions(): iterable
    {
        yield ToolDefinition::read(
            name: 'listar_alertas_operativas',
            description: 'Lista alertas operativas VIGENTES del usuario actual a partir del estado real del sistema. Usar para preguntas como "qué tengo urgente", "qué debería atender hoy", "hay algo vencido" o "qué requiere atención".',
            parameters: [
                'severity' => ['type' => 'string', 'enum' => ['CRITICA', 'ADVERTENCIA', 'INFO'], 'description' => 'Filtro opcional: CRITICA, ADVERTENCIA o INFO', 'required' => false],
                'limit' => ['type' => 'integer', 'maximum' => 20, 'description' => 'Máximo a devolver (default 10, max 20)', 'required' => false],
            ],
            permission: 'notificaciones.ver',
            handlerClass: ListOperationalAlertsTool::class,
            capability: new ReadCapability(
                id: 'ACC-11',
                context: 'Notifications',
                title: 'Listar alertas operativas',
                useCase: \App\Application\Notifications\Port\OperationalNotificationEventSource::class,
                renderer: 'table',
            ),
        );

        yield ToolDefinition::read(
            name: 'analizar_prioridades_operativas',
            description: 'Analiza y ordena las prioridades operativas actuales con un score determinístico y auditable. Es la tool obligatoria para preguntas como "qué debería atender primero", "qué hago hoy", "ordenáme lo urgente" o "cuáles son las prioridades".',
            parameters: [
                'limit' => ['type' => 'integer', 'maximum' => 10, 'description' => 'Cantidad de prioridades a devolver (default 5, max 10)', 'required' => false],
            ],
            permission: 'notificaciones.ver',
            handlerClass: AnalyzeOperationalPrioritiesTool::class,
            capability: new ReadCapability(
                id: 'ACC-12',
                context: 'Notifications',
                title: 'Analizar prioridades operativas',
                useCase: \App\Application\Chatbot\Port\OperationalPriorityReadModel::class,
                renderer: 'table',
            ),
        );
    }
}
