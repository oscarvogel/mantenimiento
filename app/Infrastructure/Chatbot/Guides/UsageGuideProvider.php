<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Proveedor de guías de un módulo. Sumar un módulo nuevo es crear un proveedor
 * que implemente esta interfaz y registrarlo en StaticUsageGuideCatalog.
 */
interface UsageGuideProvider
{
    public function module(): string;

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array;
}
