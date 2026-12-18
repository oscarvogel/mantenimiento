<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Command;

final readonly class SendMessageCommand
{
    public function __construct(
        public int $conversationId,
        public string $content,
        public bool $streaming = false,
        public string $screen = '',
    ) {}
}
