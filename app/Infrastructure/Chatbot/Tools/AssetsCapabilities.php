<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Domain\Chatbot\ReadCapability;
use App\Domain\Chatbot\ToolDefinition;

final class AssetsCapabilities
{
    /** @return iterable<ToolDefinition> */
    public static function definitions(): iterable
    {
        yield ToolDefinition::read(
            name: 'buscar_equipo',
            description: 'Busca un equipo por código, patente o chasis. Usar solo cuando todavía no se conoce un equipment_id inequívoco o cuando el usuario escribió explícitamente un identificador nuevo. Para identificadores devuelve exact_match=true solo si existe coincidencia exacta. Si exact_match=false e items está vacío, NO usar suggestions como equipo confirmado: ofrecerlas y pedir confirmación.',
            parameters: ['query' => ['type' => 'string', 'description' => 'Código, patente o chasis escrito por el usuario']],
            permission: 'equipos.ver',
            handlerClass: SearchEquipmentTool::class,
            capability: new ReadCapability(
                id: 'EQP-01',
                context: 'Assets',
                title: 'Buscar equipo',
                useCase: \App\Application\Assets\Port\EquipmentListReadModel::class,
                renderer: 'table',
            ),
        );

        yield ToolDefinition::read(
            name: 'consultar_equipo',
            description: 'Consulta la ficha resumida de un equipo ya identificado por equipment_id. Usar para responder estado, sucursal, kilometraje actual, horas actuales, marca/modelo y datos básicos. Si el equipo ya apareció antes en la conversación con su ID y el usuario usa una referencia como "el camión" o "ese equipo", reutilizar ese ID.',
            parameters: [
                'equipment_id' => ['type' => 'integer', 'description' => 'ID interno del equipo previamente resuelto'],
            ],
            permission: 'equipos.ver',
            handlerClass: ConsultEquipmentTool::class,
            capability: new ReadCapability(
                id: 'EQP-03',
                context: 'Assets',
                title: 'Consultar equipo',
                useCase: \App\Application\Assets\GetEquipmentDetails::class,
                renderer: 'detail',
                resolvers: ['equipo'],
            ),
        );

        yield ToolDefinition::read(
            name: 'analizar_salud_equipos',
            description: 'Analiza la salud/riesgo de los equipos activos con score determinístico basado en preventivos vencidos, correctivos abiertos y recientes, espera de repuestos y antigüedad de lecturas. Usar para preguntas como "qué equipo me preocupa más", "cuáles son los equipos en peor estado" o "qué móviles tienen más riesgo".',
            parameters: [
                'limit' => ['type' => 'integer', 'maximum' => 10, 'description' => 'Cantidad de equipos a devolver (default 5, max 10)', 'required' => false],
            ],
            permission: 'equipos.ver',
            handlerClass: AnalyzeEquipmentHealthTool::class,
            capability: new ReadCapability(
                id: 'ACC-13',
                context: 'Assets',
                title: 'Analizar salud de equipos',
                useCase: \App\Application\Chatbot\Port\EquipmentHealthReadModel::class,
                renderer: 'table',
            ),
        );
    }
}
