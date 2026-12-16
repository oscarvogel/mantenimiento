<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\Port\UsageGuideLinkBuilder;

/**
 * Construye la URL de la guía con site_url(), igual que ChatbotEntityLinkBuilder:
 * ninguna ruta ni test conoce un dominio fijo.
 */
final class SiteUrlUsageGuideLinkBuilder implements UsageGuideLinkBuilder
{
    public function build(string $routePath): string
    {
        return site_url(ltrim($routePath, '/'));
    }
}
