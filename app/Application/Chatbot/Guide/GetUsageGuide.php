<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Guide;

use App\Application\Chatbot\Guide\Port\UsageGuideCatalog;
use App\Application\Chatbot\Guide\Port\UsageGuideLinkBuilder;
use App\Application\Identity\ActorContext;

/**
 * Devuelve la guía completa elegida por el modelo, con su link autorizado.
 *
 * Sólo devuelve pasos y link cuando el actor puede usar la pantalla y la
 * acción. Si la clave no existe responde `not_found`; si existe pero el actor
 * no tiene permiso (o el módulo no está disponible) responde `forbidden` sin
 * pasos ni link. No tiene puertos de escritura.
 */
final class GetUsageGuide
{
    public function __construct(
        private readonly UsageGuideCatalog $catalog,
        private readonly UsageGuideLinkBuilder $links,
        private readonly ?UsageGuideAccess $access = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(ActorContext $actor, string $guideKey): array
    {
        $key = trim($guideKey);
        if ($key === '') {
            return $this->notFound();
        }

        $guide = null;
        foreach ($this->catalog->all() as $candidate) {
            if ($candidate->key === $key) {
                $guide = $candidate;
                break;
            }
        }

        if ($guide === null) {
            return $this->notFound();
        }

        $access = $this->access ?? new UsageGuideAccess();
        if (! $access->canUse($actor, $guide)) {
            return $this->forbidden($guide);
        }

        return [
            'status' => 'found',
            'guide' => $guide->toArray(),
            'links' => [
                'guide' => $this->links->build($guide->routePath),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function forbidden(UsageGuide $guide): array
    {
        return [
            'status' => 'forbidden',
            'title' => $guide->title,
            'message' => 'La guía «' . $guide->title . '» existe, pero tu usuario no tiene permiso para usar esa pantalla; pedí acceso a un administrador.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notFound(): array
    {
        return [
            'status' => 'not_found',
            'message' => 'No existe una guía de uso con esa clave. No invento pasos ni enlaces.',
        ];
    }
}
