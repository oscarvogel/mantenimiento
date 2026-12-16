<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Guide\Port;

interface UsageGuideLinkBuilder
{
    /**
     * Construye la URL absoluta de una ruta interna relativa a la instalación.
     */
    public function build(string $routePath): string;
}
