<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Application\Chatbot\Port\ToolRegistry;
use App\Domain\Chatbot\ToolDefinition;

final class StaticToolRegistry implements ToolRegistry
{
    /** @var array<string, ToolDefinition> */
    private array $tools = [];

    public function __construct()
    {
        $this->register(ToolDefinition::read(
            name: 'buscar_equipo',
            description: 'Busca un equipo por código, patente o chasis. Usar solo cuando todavía no se conoce un equipment_id inequívoco o cuando el usuario escribió explícitamente un identificador nuevo. Para identificadores devuelve exact_match=true solo si existe coincidencia exacta. Si exact_match=false e items está vacío, NO usar suggestions como equipo confirmado: ofrecerlas y pedir confirmación.',
            parameters: ['query' => ['type' => 'string', 'description' => 'Código, patente o chasis escrito por el usuario']],
            permission: 'equipos.ver',
            handlerClass: SearchEquipmentTool::class,
        ));

        $this->register(ToolDefinition::read(
            name: 'consultar_equipo',
            description: 'Consulta la ficha resumida de un equipo ya identificado por equipment_id. Usar para responder estado, sucursal, kilometraje actual, horas actuales, marca/modelo y datos básicos. Si el equipo ya apareció antes en la conversación con su ID y el usuario usa una referencia como "el camión" o "ese equipo", reutilizar ese ID.',
            parameters: [
                'equipment_id' => ['type' => 'integer', 'description' => 'ID interno del equipo previamente resuelto'],
            ],
            permission: 'equipos.ver',
            handlerClass: ConsultEquipmentTool::class,
        ));

        $this->register(ToolDefinition::read(
            name: 'consultar_ultima_lectura',
            description: 'Obtiene la última lectura registrada de kilómetros y/o horas de un equipo ya identificado. Es la tool preferida para preguntas como "cuántos km tiene", "cuántas horas tiene", "qué kilometraje tiene" o "cuál fue la última lectura". No usar tools de planes para esas preguntas.',
            parameters: [
                'equipment_id' => ['type' => 'integer', 'description' => 'ID interno del equipo previamente resuelto'],
            ],
            permission: 'lecturas.ver',
            handlerClass: ConsultLatestReadingTool::class,
        ));

        $this->register(ToolDefinition::read(
            name: 'consultar_planes_equipo',
            description: 'Consulta planes preventivos activos de un equipo ya resuelto. Usar únicamente cuando la intención sea mantenimiento preventivo, vencimientos, próximos servicios o planes. Si el usuario indicó un identificador nuevo y no existe equipment_id confirmado, usar primero buscar_equipo. No usar esta tool para contestar solo kilometraje u horas.',
            parameters: [
                'equipment_id' => ['type' => 'integer', 'description' => 'ID interno del equipo obtenido previamente'],
                'state' => ['type' => 'string', 'enum' => ['AL_DIA', 'PROXIMO', 'VENCIDO', 'SIN_DATOS'], 'description' => 'Filtro opcional: AL_DIA, PROXIMO, VENCIDO o SIN_DATOS', 'required' => false],
            ],
            permission: 'planes.ver',
            handlerClass: ConsultEquipmentPlansTool::class,
        ));

        $this->register(ToolDefinition::read(
            name: 'listar_equipos_por_estado_plan',
            description: 'Lista equipos con planes preventivos en el estado indicado (VENCIDO, PROXIMO, AL_DIA, SIN_DATOS). Usar solo para intención preventiva. Cada plan incluye cuánto falta o cuánto se superó el objetivo y links generados por backend.',
            parameters: [
                'state' => ['type' => 'string', 'enum' => ['AL_DIA', 'PROXIMO', 'VENCIDO', 'SIN_DATOS'], 'description' => 'Estado a buscar: VENCIDO, PROXIMO, AL_DIA o SIN_DATOS'],
                'limit' => ['type' => 'integer', 'maximum' => 20, 'description' => 'Máximo de equipos a devolver (default 20, max 20)', 'required' => false],
            ],
            permission: 'planes.ver',
            handlerClass: ListEquipmentByPlanStateTool::class,
        ));

        $this->register(ToolDefinition::read(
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
        ));

        $this->register(ToolDefinition::read(
            name: 'consultar_orden_trabajo',
            description: 'Consulta el detalle completo de una OT ya identificada: equipo, estado, servicio, fechas, tareas, costos disponibles y links generados por backend.',
            parameters: [
                'work_order_id' => ['type' => 'integer', 'description' => 'ID interno de la orden de trabajo'],
            ],
            permission: 'ordenes.ver',
            handlerClass: ConsultWorkOrderTool::class,
        ));

        $this->register(ToolDefinition::read(
            name: 'listar_alertas_operativas',
            description: 'Lista alertas operativas VIGENTES del usuario actual a partir del estado real del sistema. Usar para preguntas como "qué tengo urgente", "qué debería atender hoy", "hay algo vencido" o "qué requiere atención".',
            parameters: [
                'severity' => ['type' => 'string', 'enum' => ['CRITICA', 'ADVERTENCIA', 'INFO'], 'description' => 'Filtro opcional: CRITICA, ADVERTENCIA o INFO', 'required' => false],
                'limit' => ['type' => 'integer', 'maximum' => 20, 'description' => 'Máximo a devolver (default 10, max 20)', 'required' => false],
            ],
            permission: 'notificaciones.ver',
            handlerClass: ListOperationalAlertsTool::class,
        ));

        $this->register(ToolDefinition::read(
            name: 'analizar_prioridades_operativas',
            description: 'Analiza y ordena las prioridades operativas actuales con un score determinístico y auditable. Es la tool obligatoria para preguntas como "qué debería atender primero", "qué hago hoy", "ordenáme lo urgente" o "cuáles son las prioridades".',
            parameters: [
                'limit' => ['type' => 'integer', 'maximum' => 10, 'description' => 'Cantidad de prioridades a devolver (default 5, max 10)', 'required' => false],
            ],
            permission: 'notificaciones.ver',
            handlerClass: AnalyzeOperationalPrioritiesTool::class,
        ));
        $this->register(ToolDefinition::read(
            name: 'analizar_salud_equipos',
            description: 'Analiza la salud/riesgo de los equipos activos con score determinístico basado en preventivos vencidos, correctivos abiertos y recientes, espera de repuestos y antigüedad de lecturas. Usar para preguntas como "qué equipo me preocupa más", "cuáles son los equipos en peor estado" o "qué móviles tienen más riesgo".',
            parameters: [
                'limit' => ['type' => 'integer', 'maximum' => 10, 'description' => 'Cantidad de equipos a devolver (default 5, max 10)', 'required' => false],
            ],
            permission: 'equipos.ver',
            handlerClass: AnalyzeEquipmentHealthTool::class,
        ));

        $this->register(ToolDefinition::read(
            name: 'listar_guias_de_uso',
            description: 'Lista el índice de guías operativas de uso del sistema disponibles en el catálogo: clave, módulo, título, para qué sirve (when_to_use) y si el usuario puede usarla (available). Usala primero ante una pregunta de uso o navegación para elegir qué guía corresponde; no devuelve pasos ni links.',
            parameters: [
                'module' => ['type' => 'string', 'description' => 'Filtra por módulo (por ejemplo trips)', 'required' => false],
            ],
            permission: 'chatbot.usar',
            handlerClass: ListUsageGuidesTool::class,
        ));

        $this->register(ToolDefinition::read(
            name: 'consultar_guia_de_uso',
            description: 'Devuelve la guía operativa de uso elegida: pasos, datos requeridos, estado previo, bloqueos habituales y un link autorizado sólo cuando el estado es found. Si el usuario no tiene permiso responde forbidden sin pasos ni link. No ejecuta acciones ni consulta datos reales de un viaje.',
            parameters: [
                'guide_key' => ['type' => 'string', 'description' => 'Clave de la guía elegida del índice (por ejemplo viajes.crear)', 'required' => true],
            ],
            permission: 'chatbot.usar',
            handlerClass: GetUsageGuideTool::class,
        ));
    }

    public function register(ToolDefinition $tool): void
    {
        $this->tools[$tool->name] = $tool;
    }

    public function all(): array
    {
        return array_values($this->tools);
    }

    public function find(string $name): ?ToolDefinition
    {
        return $this->tools[$name] ?? null;
    }
}
