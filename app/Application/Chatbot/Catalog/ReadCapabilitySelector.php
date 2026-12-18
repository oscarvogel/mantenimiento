<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Catalog;

use App\Application\Chatbot\Port\ToolRegistry;
use App\Application\Chatbot\Support\ReadToolPolicy;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ToolDefinition;

final class ReadCapabilitySelector
{
    /** Las pistas solo reducen la oferta. El ejecutor vuelve a validar permisos y argumentos. */
    private const INTENTS = [
        'Measurement' => '/\b(km|kms|kil[oó]metr\w*|lecturas?|horas?|hor[oó]metros?|measurement|quick-readings)\b/iu',
        'PreventiveMaintenance' => '/\b(plan|planes|preventiv\w+|vencimient\w+|servicios?|preventivemaintenance|plans)\b/iu',
        'WorkOrders' => '/\b(ots?|[oó]rdenes|orden|taller|reparaci[oó]n|workorders|work-orders)\b/iu',
    ];

    /** @return list<ToolDefinition> */
    public static function select(ToolRegistry $registry, ActorContext $actor, string $message, string $context = ''): array
    {
        $matches = array_filter(
            self::INTENTS,
            static fn (string $pattern): bool => preg_match($pattern, $message . ' ' . $context) === 1,
        );

        return array_values(array_filter(
            $registry->all(),
            static function (ToolDefinition $tool) use ($actor, $matches): bool {
                if (! ReadToolPolicy::available($tool, $actor)) {
                    return false;
                }

                // Conservar la búsqueda de equipos, las guías y alertas, incluso en consultas compuestas.
                $module = $tool->capability?->context;
                return $matches === [] || ! isset(self::INTENTS[$module]) || isset($matches[$module]);
            },
        ));
    }
}
