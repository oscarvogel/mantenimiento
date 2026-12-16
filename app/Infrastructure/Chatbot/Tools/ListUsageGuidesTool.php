<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Application\Chatbot\Guide\ListUsageGuides;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ToolHandler;

final class ListUsageGuidesTool implements ToolHandler
{
    public function __construct(
        private readonly ListUsageGuides $listUsageGuides,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function execute(array $args, ActorContext $actor): array
    {
        $module = isset($args['module']) && trim((string) $args['module']) !== ''
            ? trim((string) $args['module'])
            : null;

        return $this->listUsageGuides->execute($actor, $module);
    }
}
