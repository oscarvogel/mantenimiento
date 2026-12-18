<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Domain\Chatbot\ToolCallResult;

final class ChatTables
{
    /** @param list<ToolCallResult> $results */
    public static function from(array $results): array
    {
        $tables = [];
        foreach ($results as $result) {
            if (! $result->success) {
                continue;
            }
            $data = $result->result;
            $definition = match ($result->name) {
                'consultar_equipo' => ['Ficha del equipo', ['code' => 'Código', 'plate' => 'Patente', 'branch' => 'Sucursal', 'status' => 'Estado'], 'detail'],
                'buscar_equipo' => ['Equipos', ['codigo' => 'Código', 'patente' => 'Patente', 'estado' => 'Estado'], 'detail'],
                'listar_ordenes_trabajo' => ['Órdenes de trabajo', ['numero' => 'Orden', 'equipment_code' => 'Equipo', 'estado' => 'Estado', 'prioridad' => 'Prioridad'], 'print'],
                'consultar_ultima_lectura' => ['Última lectura', ['recorded_at' => 'Fecha', 'kilometers' => 'Km', 'hours' => 'Horas', 'origin' => 'Origen'], null],
                default => null,
            };
            if ($definition === null) {
                continue;
            }
            [$title, $fields, $link] = $definition;
            $items = match ($result->name) {
                'consultar_equipo' => [$data],
                'consultar_ultima_lectura' => isset($data['reading']) ? [$data['reading']] : [],
                default => $data['items'] ?? [],
            };
            $rows = [];
            foreach (array_slice($items, 0, 20) as $item) {
                $cells = [];
                foreach ($fields as $key => $_) {
                    $cells[] = is_scalar($item[$key] ?? null) ? (string) $item[$key] : '—';
                }
                $rows[] = ['cells' => $cells, 'url' => $link ? ($item['links'][$link] ?? null) : null];
            }
            if ($rows !== []) {
                $tables[] = ['title' => $title, 'columns' => array_values($fields), 'rows' => $rows];
            }
        }
        return array_slice($tables, -4);
    }
}
