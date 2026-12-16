<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Guide;

use App\Application\Identity\ActorContext;
use App\Application\Platform\GetPlatformModuleCatalog;

/**
 * Política de acceso a una guía de uso: módulo disponible para el actor y
 * permiso de pantalla y de acción. Sólo lee el catálogo de módulos.
 */
final class UsageGuideAccess
{
    public function __construct(
        private readonly ?GetPlatformModuleCatalog $modules = null,
    ) {
    }

    public function canUse(ActorContext $actor, UsageGuide $guide): bool
    {
        if (! $this->moduleAvailable($actor, $guide->module)) {
            return false;
        }
        if (! $actor->hasPermission($guide->permission)) {
            return false;
        }

        return $actor->hasPermission($guide->requiredActionPermission());
    }

    private function moduleAvailable(ActorContext $actor, string $moduleKey): bool
    {
        $modules = ($this->modules ?? new GetPlatformModuleCatalog())->execute($actor);
        foreach ($modules as $module) {
            if (($module['key'] ?? null) === $moduleKey) {
                return ($module['state'] ?? null) === 'available';
            }
        }

        return false;
    }
}
