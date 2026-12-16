<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Application\Assets\Port\EquipmentListReadModel;
use App\Application\Chatbot\Port\ToolExecutor as ToolExecutorPort;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ToolCallResult;
use App\Domain\Chatbot\ToolHandler;
use App\Infrastructure\WorkOrders\CodeIgniterChatbotWorkOrderListReadModel;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderPrintReadModel;

final class ToolExecutor implements ToolExecutorPort
{
    /** @var array<string, ToolHandler> */
    private array $handlers = [];

    public function __construct(EquipmentListReadModel $equipmentListReadModel)
    {
        $links = new ChatbotEntityLinkBuilder();
        $this->handlers['buscar_equipo'] = new SearchEquipmentTool($equipmentListReadModel, $links);
        $this->handlers['consultar_equipo'] = new ConsultEquipmentTool($links);
        $this->handlers['consultar_ultima_lectura'] = new ConsultLatestReadingTool($links);
        $this->handlers['consultar_planes_equipo'] = new ConsultEquipmentPlansTool(links: $links);
        $this->handlers['listar_equipos_por_estado_plan'] = new ListEquipmentByPlanStateTool(links: $links);

        $database = db_connect();
        $this->handlers['listar_ordenes_trabajo'] = new ListWorkOrdersTool(
            new CodeIgniterChatbotWorkOrderListReadModel($database),
            $links,
        );
        $this->handlers['consultar_orden_trabajo'] = new ConsultWorkOrderTool(
            new CodeIgniterWorkOrderPrintReadModel($database),
            $links,
        );
        $this->handlers['listar_alertas_operativas'] = new ListOperationalAlertsTool(
            new \App\Infrastructure\Notifications\CodeIgniterOperationalNotificationEventSource(
                new \App\Infrastructure\Notifications\SystemNotificationClock(),
                (int) env('alerts.lecturasVencidasDias', 30),
                (int) env('alerts.ordenDemoradaDias', 5),
                2,
                $database,
            ),
        );
        $priorityEvents = new \App\Infrastructure\Notifications\CodeIgniterOperationalNotificationEventSource(
            new \App\Infrastructure\Notifications\SystemNotificationClock(),
            (int) env('alerts.lecturasVencidasDias', 30),
            (int) env('alerts.ordenDemoradaDias', 5),
            2,
            $database,
        );
        $this->handlers['analizar_prioridades_operativas'] = new AnalyzeOperationalPrioritiesTool(
            new \App\Infrastructure\Chatbot\ReadModel\CodeIgniterOperationalPriorityReadModel(
                $priorityEvents,
                $database,
            ),
        );
        $this->handlers['analizar_salud_equipos'] = new AnalyzeEquipmentHealthTool(
            new \App\Infrastructure\Chatbot\ReadModel\CodeIgniterEquipmentHealthReadModel(
                $database,
                (int) env('alerts.lecturasVencidasDias', 30),
            ),
        );
        $usageGuides = new \App\Infrastructure\Chatbot\Guides\StaticUsageGuideCatalog();
        $guideAccess = new \App\Application\Chatbot\Guide\UsageGuideAccess(
            new \App\Application\Platform\GetPlatformModuleCatalog(),
        );
        $this->handlers['listar_guias_de_uso'] = new ListUsageGuidesTool(
            new \App\Application\Chatbot\Guide\ListUsageGuides($usageGuides, $guideAccess),
        );
        $this->handlers['consultar_guia_de_uso'] = new GetUsageGuideTool(
            new \App\Application\Chatbot\Guide\GetUsageGuide(
                $usageGuides,
                new \App\Infrastructure\Chatbot\Guides\SiteUrlUsageGuideLinkBuilder(),
                $guideAccess,
            ),
        );
    }

    public function execute(string $toolName, array $args, ActorContext $actor): ToolCallResult
    {
        $handler = $this->handlers[$toolName] ?? null;
        if ($handler === null) {
            return ToolCallResult::failure('unknown', $toolName, "Tool '{$toolName}' no encontrada o inactiva.");
        }

        try {
            $result = $handler->execute($args, $actor);
            return ToolCallResult::success('exec_' . uniqid(), $toolName, $result);
        } catch (\Throwable $e) {
            return ToolCallResult::failure('error_' . uniqid(), $toolName, $e->getMessage());
        }
    }
}
