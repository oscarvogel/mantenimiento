<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Catalog;

use App\Application\Chatbot\Port\ToolRegistry;
use App\Domain\Chatbot\ToolHandler;
use LogicException;

final class ReadCapabilityManifest
{
    /** @return array{version: int, capabilities: list<array<string,mixed>>} */
    public static function export(ToolRegistry $registry): array
    {
        $rows = [];
        foreach ($registry->all() as $tool) {
            $meta = $tool->capability;
            if ($tool->isWrite || $meta === null || $tool->permission === ''
                || ! is_a($tool->handlerClass, ToolHandler::class, true)
                || (! class_exists($meta->useCase) && ! interface_exists($meta->useCase))) {
                throw new LogicException('Contrato de lectura incompleto para ' . $tool->name);
            }
            $rows[] = [
                'id' => $meta->id,
                'name' => $tool->name,
                'version' => $meta->version,
                'bounded_context' => $meta->context,
                'type' => 'read',
                'status' => 'AGENT_READY',
                'title' => $meta->title,
                'description' => $tool->description,
                'permission' => $tool->permission,
                'scope' => $meta->context === 'Chatbot' ? ['empresa', 'usuario'] : ['empresa', 'sucursal', 'usuario'],
                'parameters' => $tool->toFunctionCallingFormat()['function']['parameters'],
                'entity_resolvers' => $meta->resolvers,
                'risk' => 'low',
                'confirmation' => 'none',
                'preview_renderer' => null,
                'use_case' => $meta->useCase,
                'adapter' => $tool->handlerClass,
                'idempotency' => 'read_only',
                'audit_events' => [],
                'result_renderers' => [$meta->renderer],
                'screen_refresh' => [],
                'guide' => 'docs/architecture/AGENTIC_READ_CATALOG.md#' . strtolower($meta->id),
                'contract_tests' => [
                    'tests/unit/Application/Chatbot/ReadToolPolicyTest.php',
                    'tests/unit/Application/Chatbot/ReadCapabilityCatalogTest.php',
                ],
                'parity_tests' => $meta->id === 'VIA-01'
                    ? [
                        'tests/unit/Application/Chatbot/ReadCapabilityCatalogTest.php',
                        'tests/unit/Application/Trips/DriverAccountParityTest.php',
                        'tests/unit/Infrastructure/Chatbot/Tools/ConsultDriverAccountsToolTest.php',
                        'tests/feature/DriverAccountsHttpTest.php',
                    ]
                    : (in_array($meta->id, ['EQP-03', 'LEC-02'], true)
                        ? ['tests/unit/Application/Chatbot/ReadCapabilityCatalogTest.php']
                        : []),
                'debt' => 'docs/architecture/AGENTIC_SYSTEM_AUDIT.md (' . $meta->id . ')',
            ];
        }
        return ['version' => 1, 'capabilities' => $rows];
    }
}
