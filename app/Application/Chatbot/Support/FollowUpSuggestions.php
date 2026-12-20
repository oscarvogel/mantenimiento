<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Support;

use App\Domain\Chatbot\ToolCallResult;

/**
 * Sugerencias rápidas que se adaptan al último turno de la conversación.
 *
 * Determinísticas: salen de las herramientas de lectura ya ejecutadas en el
 * turno (y de la entidad resuelta), nunca del texto libre del modelo. Si el
 * turno no da una derivación clara, devuelve [] y la UI conserva las
 * sugerencias genéricas del briefing.
 */
final class FollowUpSuggestions
{
    /**
     * @param list<ToolCallResult> $results
     * @return list<string>
     */
    public static function fromResults(array $results): array
    {
        $successful = array_values(array_filter(
            $results,
            static fn (ToolCallResult $result): bool => $result->success,
        ));
        $names = array_map(static fn (ToolCallResult $result): string => $result->name, $successful);

        $equipment = self::equipmentLabel($successful);
        if ($equipment !== null) {
            $chips = [];
            if (! in_array('consultar_planes_equipo', $names, true)) {
                $chips[] = "Ver planes de {$equipment}";
            }
            if (! in_array('consultar_orden_trabajo', $names, true)) {
                $chips[] = "Órdenes de trabajo de {$equipment}";
            }
            if (! in_array('consultar_ultima_lectura', $names, true)) {
                $chips[] = "Última lectura de {$equipment}";
            }
            return array_slice($chips, 0, 3);
        }

        if (in_array('listar_equipos_por_estado_plan', $names, true)) {
            return ['Cruzar con las órdenes de trabajo abiertas', 'Mostrame lo crítico'];
        }

        if (array_intersect($names, ['listar_ordenes_trabajo', 'consultar_orden_trabajo']) !== []) {
            return ['Ver vencimientos pendientes', 'Mostrame lo crítico'];
        }

        if (array_intersect($names, ['analizar_prioridades_operativas', 'listar_alertas_operativas', 'analizar_salud_equipos']) !== []) {
            return ['Ver mantenimientos preventivos pendientes', 'Revisar las OT que requieren atención'];
        }

        return [];
    }

    /** @param list<ToolCallResult> $results */
    private static function equipmentLabel(array $results): ?string
    {
        foreach ($results as $result) {
            if ($result->name === 'consultar_equipo') {
                $label = trim((string) ($result->result['code'] ?? ''))
                    ?: trim((string) ($result->result['plate'] ?? ''));
                if ($label !== '') {
                    return $label;
                }
            }

            if ($result->name === 'buscar_equipo' && ($result->result['exact_match'] ?? null) === true) {
                $items = is_array($result->result['items'] ?? null) ? $result->result['items'] : [];
                if ($items !== []) {
                    $first = is_array($items[0]) ? $items[0] : [];
                    $label = trim((string) ($first['codigo'] ?? ''))
                        ?: trim((string) ($first['patente'] ?? ''));
                    if ($label !== '') {
                        return $label;
                    }
                }
            }
        }

        return null;
    }
}
