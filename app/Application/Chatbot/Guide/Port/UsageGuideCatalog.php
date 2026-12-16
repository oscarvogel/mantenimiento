<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Guide\Port;

use App\Application\Chatbot\Guide\UsageGuide;

interface UsageGuideCatalog
{
    /**
     * @return list<UsageGuide>
     */
    public function all(): array;
}
