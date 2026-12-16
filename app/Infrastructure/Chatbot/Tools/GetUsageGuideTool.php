<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Application\Chatbot\Guide\GetUsageGuide;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ToolHandler;

final class GetUsageGuideTool implements ToolHandler
{
    public function __construct(
        private readonly GetUsageGuide $getUsageGuide,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function execute(array $args, ActorContext $actor): array
    {
        $guideKey = trim((string) ($args['guide_key'] ?? ''));

        return $this->getUsageGuide->execute($actor, $guideKey);
    }
}
