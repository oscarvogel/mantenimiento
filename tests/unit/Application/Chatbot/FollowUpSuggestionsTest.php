<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot;

use App\Application\Chatbot\Support\FollowUpSuggestions;
use App\Domain\Chatbot\ToolCallResult;
use PHPUnit\Framework\TestCase;

final class FollowUpSuggestionsTest extends TestCase
{
    private function toolResult(string $name, array $payload = [], bool $success = true): ToolCallResult
    {
        return $success
            ? ToolCallResult::success('call_1', $name, $payload)
            : ToolCallResult::failure('call_1', $name, 'error de prueba');
    }

    public function testConEquipoResueltoSugierePlanesOtYLectura(): void
    {
        $suggestions = FollowUpSuggestions::fromResults([
            $this->toolResult('buscar_equipo', [
                'exact_match' => true,
                'items' => [['codigo' => 'OJG526', 'patente' => 'OJG526']],
            ]),
            $this->toolResult('consultar_equipo', ['code' => 'OJG526', 'plate' => 'OJG526']),
        ]);

        self::assertSame([
            'Ver planes de OJG526',
            'Órdenes de trabajo de OJG526',
            'Última lectura de OJG526',
        ], $suggestions);
    }

    public function testNoRepiteLoQueElTurnoYaConsulto(): void
    {
        $suggestions = FollowUpSuggestions::fromResults([
            $this->toolResult('consultar_equipo', ['code' => 'ABC123']),
            $this->toolResult('consultar_planes_equipo', ['equipment_id' => 7]),
            $this->toolResult('consultar_ultima_lectura', ['equipment_id' => 7]),
        ]);

        self::assertSame(['Órdenes de trabajo de ABC123'], $suggestions);
    }

    public function testBusquedaSinCoincidenciaExactaNoDerivaEquipo(): void
    {
        $suggestions = FollowUpSuggestions::fromResults([
            $this->toolResult('buscar_equipo', [
                'exact_match' => false,
                'items' => [],
                'suggestions' => [['codigo' => 'OJG526']],
            ]),
        ]);

        self::assertSame([], $suggestions);
    }

    public function testListadoPorEstadoDePlanSugiereCruceConOt(): void
    {
        self::assertSame(
            ['Cruzar con las órdenes de trabajo abiertas', 'Mostrame lo crítico'],
            FollowUpSuggestions::fromResults([$this->toolResult('listar_equipos_por_estado_plan')]),
        );
    }

    public function testListadoDeOtYAlertasUsanSugerenciasDelEjeCorrespondiente(): void
    {
        self::assertSame(
            ['Ver vencimientos pendientes', 'Mostrame lo crítico'],
            FollowUpSuggestions::fromResults([$this->toolResult('listar_ordenes_trabajo')]),
        );
        self::assertSame(
            ['Ver mantenimientos preventivos pendientes', 'Revisar las OT que requieren atención'],
            FollowUpSuggestions::fromResults([$this->toolResult('analizar_prioridades_operativas')]),
        );
    }

    public function testGuiaSinEquipoNiListadoDevuelveVacio(): void
    {
        self::assertSame([], FollowUpSuggestions::fromResults([
            $this->toolResult('consultar_guia_de_uso', ['key' => 'viajes.pago_liquidacion']),
        ]));
        self::assertSame([], FollowUpSuggestions::fromResults([]));
    }

    public function testIgnoraResultadosFallidos(): void
    {
        self::assertSame([], FollowUpSuggestions::fromResults([
            $this->toolResult('consultar_equipo', ['code' => 'OJG526'], success: false),
        ]));
    }
}
