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
        $modules = [
            AssetsCapabilities::definitions(),
            MeasurementCapabilities::definitions(),
            TripsCapabilities::definitions(),
            PreventiveMaintenanceCapabilities::definitions(),
            WorkOrdersCapabilities::definitions(),
            NotificationsCapabilities::definitions(),
            ChatbotCapabilities::definitions(),
        ];
        $ids = [];
        foreach ($modules as $definitions) {
            foreach ($definitions as $tool) {
                $id = $tool->capability?->id;
                if ($id === null || $tool->isWrite || isset($ids[$id]) || isset($this->tools[$tool->name])) {
                    throw new \LogicException('Capacidad de lectura inválida o duplicada.');
                }
                $ids[$id] = true;
                $this->register($tool);
            }
        }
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
