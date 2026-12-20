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
     * @param array<string, string> $guideTitles Mapa clave de guía => título, para nombrar las relacionadas.
     * @return list<string>
     */
    public static function fromResults(array $results, array $guideTitles = []): array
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

        $guideChips = self::guideChips($successful, $guideTitles);
        if ($guideChips !== []) {
            return $guideChips;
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

    /**
     * Chips desde las guías relacionadas de las guías consultadas en el turno.
     * Los títulos del catálogo son frases en infinitivo («Dar de alta un neumático…»),
     * así que el chip es la pregunta «¿Cómo …?», lista para enviar como mensaje.
     *
     * @param list<ToolCallResult> $results
     * @param array<string, string> $guideTitles
     * @return list<string>
     */
    private static function guideChips(array $results, array $guideTitles): array
    {
        if ($guideTitles === []) {
            return [];
        }

        $chips = [];
        foreach ($results as $result) {
            if ($result->name !== 'consultar_guia_de_uso') {
                continue;
            }
            // GetUsageGuide envuelve la guía: ['status' => 'found', 'guide' => [...]].
            $guide = is_array($result->result['guide'] ?? null) ? $result->result['guide'] : $result->result;
            $ownKey = (string) ($guide['key'] ?? '');
            $related = is_array($guide['related_keys'] ?? null) ? $guide['related_keys'] : [];
            foreach ($related as $key) {
                if (! is_string($key) || $key === '' || $key === $ownKey || ! isset($guideTitles[$key])) {
                    continue;
                }
                $title = trim($guideTitles[$key]);
                if ($title === '') {
                    continue;
                }
                $chip = '¿Cómo ' . mb_strtolower(mb_substr($title, 0, 1)) . mb_substr($title, 1) . '?';
                if (! in_array($chip, $chips, true)) {
                    $chips[] = $chip;
                }
            }
        }

        return array_slice($chips, 0, 3);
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
