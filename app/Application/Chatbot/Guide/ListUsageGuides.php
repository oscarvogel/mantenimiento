<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Guide;

use App\Application\Chatbot\Guide\Port\UsageGuideCatalog;
use App\Application\Identity\ActorContext;

/**
 * Devuelve el índice de guías de uso que existen para que el modelo elija.
 *
 * Cada entrada trae sólo `key`, `module`, `title`, `when_to_use` y
 * `available`; nunca pasos ni links. El modelo decide qué guía corresponde y
 * después la pide con GetUsageGuide. No tiene puertos de escritura.
 */
final class ListUsageGuides
{
    public function __construct(
        private readonly UsageGuideCatalog $catalog,
        private readonly ?UsageGuideAccess $access = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(ActorContext $actor, ?string $module = null): array
    {
        $filter = trim((string) ($module ?? ''));
        $access = $this->access ?? new UsageGuideAccess();

        $items = [];
        foreach ($this->catalog->all() as $guide) {
            if ($filter !== '' && $guide->module !== $filter) {
                continue;
            }

            $items[] = [
                'key' => $guide->key,
                'module' => $guide->module,
                'title' => $guide->title,
                'when_to_use' => $guide->whenToUse,
                'available' => $access->canUse($actor, $guide),
            ];
        }

        return [
            'guides' => $items,
        ];
    }
}
