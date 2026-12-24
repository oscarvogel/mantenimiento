<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot;

use App\Application\Chatbot\Support\ReadToolPolicy;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;
use PHPUnit\Framework\TestCase;

final class ReadToolPolicyTest extends TestCase
{
    public function testProductionReadContractsAcceptRepresentativeRequests(): void
    {
        $cases = [
            'buscar_equipo' => ['query' => 'CAM-014'],
            'consultar_equipo' => ['equipment_id' => 14],
            'consultar_ultima_lectura' => ['equipment_id' => 14],
            'consultar_planes_equipo' => ['equipment_id' => 14, 'state' => 'VENCIDO'],
            'listar_equipos_por_estado_plan' => ['state' => 'PROXIMO', 'limit' => 20],
            'listar_ordenes_trabajo' => ['states' => ['abierta', 'cerrada'], 'from' => '2024-02-29', 'limit' => 25],
            'consultar_orden_trabajo' => ['work_order_id' => 3],
            'listar_alertas_operativas' => ['severity' => 'INFO'],
            'analizar_prioridades_operativas' => ['limit' => 10],
            'analizar_salud_equipos' => [],
            'listar_guias_de_uso' => [],
            'consultar_guia_de_uso' => ['guide_key' => 'viajes.crear'],
            'consultar_cuenta_choferes' => [],
        ];
        $registry = new StaticToolRegistry();
        self::assertEqualsCanonicalizing(array_keys($cases), array_column($registry->all(), 'name'));
        foreach ($cases as $name => $arguments) {
            $tool = $registry->find($name);
            self::assertFalse($tool->isWrite);
            self::assertTrue(ReadToolPolicy::validArguments($tool, $arguments), $name);
        }
    }

    public function testMalformedArgumentsCannotBeCoercedOrSilentlyIgnored(): void
    {
        $registry = new StaticToolRegistry();
        foreach ([
            ['buscar_equipo', ['query' => str_repeat('á', 256)]],
            ['buscar_equipo', ['query' => '   ']],
            ['consultar_equipo', []],
            ['consultar_equipo', ['equipment_id' => 0]],
            ['consultar_equipo', ['equipment_id' => '14']],
            ['consultar_equipo', ['equipment_id' => 14, 'sucursal_id' => 2]],
            ['listar_equipos_por_estado_plan', ['state' => 'OTRO']],
            ['listar_ordenes_trabajo', ['states' => [['a']]]],
            ['listar_ordenes_trabajo', ['states' => ['state' => 'abierta']]],
            ['listar_ordenes_trabajo', ['from' => '2025-02-29']],
            ['listar_ordenes_trabajo', ['from' => '2026-11-12', 'to' => '2026-11-11']],
            ['listar_ordenes_trabajo', ['limit' => 26]],
            ['listar_alertas_operativas', ['severity' => null]],
            ['analizar_prioridades_operativas', ['limit' => 11]],
            ['consultar_cuenta_choferes', ['busqueda' => str_repeat('á', 81)]],
            ['consultar_cuenta_choferes', ['busqueda' => '   ']],
        ] as [$name, $arguments]) {
            self::assertFalse(ReadToolPolicy::validArguments($registry->find($name), $arguments), $name);
        }
    }
}
