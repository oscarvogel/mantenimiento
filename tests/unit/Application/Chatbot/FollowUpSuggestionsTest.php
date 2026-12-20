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

    public function testGuiaConsultadaDerivaChipsDeSusGuiaRelacionadas(): void
    {
        $titles = [
            'neumaticos.colocacion' => 'Colocar, extraer un neumático y enviarlo a gomería',
            'neumaticos.deposito' => 'Consultar el depósito de neumáticos y registrar movimientos',
        ];

        self::assertSame(
            ['¿Cómo colocar, extraer un neumático y enviarlo a gomería?'],
            FollowUpSuggestions::fromResults([
                $this->toolResult('consultar_guia_de_uso', [
                    'status' => 'found',
                    'guide' => ['key' => 'neumaticos.alta', 'related_keys' => ['neumaticos.colocacion']],
                ]),
            ], $titles),
        );
    }

    public function testGuiaDeFacturacionDerivaConsultaDeComprobantes(): void
    {
        $titles = ['facturacion.consultar' => 'Consultar e imprimir comprobantes emitidos'];

        self::assertSame(
            ['¿Cómo consultar e imprimir comprobantes emitidos?'],
            FollowUpSuggestions::fromResults([
                $this->toolResult('consultar_guia_de_uso', [
                    'status' => 'found',
                    'guide' => ['key' => 'facturacion.emitir', 'related_keys' => ['facturacion.consultar']],
                ]),
            ], $titles),
        );
    }

    public function testGuiaTienePrioridadSobreElEjeGenerico(): void
    {
        $titles = ['neumaticos.colocacion' => 'Colocar, extraer un neumático y enviarlo a gomería'];

        self::assertSame(
            ['¿Cómo colocar, extraer un neumático y enviarlo a gomería?'],
            FollowUpSuggestions::fromResults([
                $this->toolResult('consultar_guia_de_uso', [
                    'status' => 'found',
                    'guide' => ['key' => 'neumaticos.alta', 'related_keys' => ['neumaticos.colocacion']],
                ]),
                $this->toolResult('listar_ordenes_trabajo'),
            ], $titles),
        );
    }

    public function testGuiaRelacionadaDesconocidaOSiMismaNoGeneraChip(): void
    {
        self::assertSame([], FollowUpSuggestions::fromResults([
            $this->toolResult('consultar_guia_de_uso', [
                'status' => 'found',
                'guide' => [
                    'key' => 'neumaticos.alta',
                    'related_keys' => ['neumaticos.alta', 'clave.inexistente'],
                ],
            ]),
        ], ['neumaticos.alta' => 'Dar de alta un neumático en el padrón']));
    }

    public function testIgnoraResultadosFallidos(): void
    {
        self::assertSame([], FollowUpSuggestions::fromResults([
            $this->toolResult('consultar_equipo', ['code' => 'OJG526'], success: false),
        ]));
    }
}
