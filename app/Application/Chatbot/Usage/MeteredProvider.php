<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Usage;

use App\Application\Chatbot\Port\AIProvider;
use App\Application\Chatbot\Port\AIResponse;

/** Se crea para un solo turno. Una respuesta con herramientas puede requerir varias rondas. */
final class MeteredProvider implements AIProvider
{
    public int $calls = 0;
    public int $bytes = 0;
    public ?int $tokens = 0;

    public function __construct(private readonly AIProvider $provider) {}

    public function sendMessage(array $messages, array $tools = []): AIResponse
    {
        return $this->measure($messages, $tools, fn () => $this->provider->sendMessage($messages, $tools));
    }

    public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
    {
        return $this->measure($messages, $tools, fn () => $this->provider->sendMessageStreaming($messages, $tools, $onChunk));
    }

    private function measure(array $messages, array $tools, callable $call): AIResponse
    {
        $definitions = array_map(static fn ($tool) => $tool->toFunctionCallingFormat(), $tools);
        $this->bytes += strlen(json_encode([$messages, $definitions], JSON_THROW_ON_ERROR));
        ++$this->calls;
        $previous = $this->tokens;
        $this->tokens = null;
        $response = $call();
        if ($previous !== null && $response->tokensUsed !== null && $response->tokensUsed >= 0
            && $response->tokensUsed <= PHP_INT_MAX - $previous) {
            $this->tokens = $previous + $response->tokensUsed;
        }
        return $response;
    }
}
