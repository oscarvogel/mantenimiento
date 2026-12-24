<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Application\Assets\Port\EquipmentListReadModel;
use App\Application\Chatbot\Port\ToolExecutor as ToolExecutorPort;
use App\Application\Chatbot\Port\ToolRegistry;
use App\Application\Chatbot\Support\ReadToolPolicy;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ToolCallResult;
use App\Domain\Chatbot\ToolHandler;
use App\Infrastructure\WorkOrders\CodeIgniterChatbotWorkOrderListReadModel;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderPrintReadModel;

final class ToolExecutor implements ToolExecutorPort
{
    /** @var array<string, ToolHandler> */
    private array $handlers = [];

    public function __construct(
        EquipmentListReadModel $equipmentListReadModel,
        private readonly ToolRegistry $registry = new StaticToolRegistry(),
    ) {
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
        $driverAccountReadModel = new \App\Infrastructure\Trips\CodeIgniterDriverAccountReadModel($database);
        $this->handlers['consultar_cuenta_choferes'] = new ConsultDriverAccountsTool(
            new \App\Application\Trips\ListDriverAccounts($driverAccountReadModel),
            new \App\Application\Trips\GetDriverAccount($driverAccountReadModel),
            $links,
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
        $definition = $this->registry->find($toolName);
        $handler = $this->handlers[$toolName] ?? null;
        if ($handler === null || ! ReadToolPolicy::available($definition, $actor)
            || $definition->name !== $toolName || ! ReadToolPolicy::validArguments($definition, $args)) {
            return ToolCallResult::failure('invalid', $toolName, 'La consulta no está disponible con esos datos.');
        }

        try {
            $result = $handler->execute($args, $actor);
            return ToolCallResult::success('exec_' . uniqid(), $toolName, $result);
        } catch (\Throwable) {
            return ToolCallResult::failure('error_' . uniqid(), $toolName, 'No se pudo completar la consulta.');
        }
    }
}
