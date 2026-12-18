<?php

declare(strict_types=1);

namespace App\Domain\Chatbot;

/** Metadatos internos de una lectura. No se envían al modelo. */
final readonly class ReadCapability
{
    /** @param list<string> $resolvers */
    public function __construct(
        public string $id,
        public string $context,
        public string $title,
        public string $useCase,
        public string $renderer,
        public array $resolvers = [],
        public string $version = '1.0',
    ) {}
}
