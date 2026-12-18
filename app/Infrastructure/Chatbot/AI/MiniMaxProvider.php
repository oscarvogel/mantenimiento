<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\AI;

use App\Application\Chatbot\Port\AIProvider;
use App\Application\Chatbot\Port\AIResponse;
use App\Domain\Chatbot\ChatError;
use App\Domain\Chatbot\ToolDefinition;
use App\Infrastructure\Chatbot\AI\DTOs\MiniMaxRequest;
use App\Infrastructure\Chatbot\AI\DTOs\MiniMaxResponse;

final class MiniMaxProvider implements AIProvider
{
    private const MAX_RESPONSE_BYTES = 1048576;
    private ?int $deadline = null;

    public function __construct(
        private readonly AIProviderConfig $config,
    ) {}

    public function sendMessage(array $messages, array $tools = []): AIResponse
    {
        return $this->call($messages, $tools, stream: false, onChunk: null);
    }

    public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
    {
        return $this->call($messages, $tools, stream: true, onChunk: $onChunk);
    }

    private function call(array $messages, array $tools, bool $stream, ?callable $onChunk = null): AIResponse
    {
        if (! $this->config->enabled) {
            throw ChatError::providerError('El asistente está deshabilitado.');
        }
        if ($stream && $onChunk === null) {
            throw new \InvalidArgumentException('sendMessageStreaming requiere un callback $onChunk.');
        }

        $functionTools = array_map(fn (ToolDefinition $t) => $t->toFunctionCallingFormat(), $tools);

        $request = new MiniMaxRequest(
            model: $this->config->model,
            messages: $messages,
            tools: $functionTools,
            stream: $stream,
        );

        $data = $request->toArray();
        if ($stream && $this->config->provider === 'openai') {
            $data['stream_options'] = ['include_usage' => true];
        }
        $payload = json_encode($data, JSON_THROW_ON_ERROR);

        $headers = [
            'Authorization: Bearer ' . $this->config->apiKey,
            'Content-Type: application/json',
            $stream ? 'Accept: text/event-stream' : 'Accept: application/json',
        ];

        $streamBuffer = new MiniMaxStreamBuffer($onChunk);

        // Los pasos encadenados de una misma consulta comparten el presupuesto.
        $this->deadline ??= hrtime(true) + max(1, min(55, $this->config->timeoutSeconds)) * 1_000_000_000;
        $remainingMs = intdiv($this->deadline - hrtime(true), 1_000_000);
        if ($remainingMs <= 0) {
            throw ChatError::providerError('Se agotó el tiempo de la consulta.');
        }

        $raw = '';
        $received = 0;
        $ch = curl_init($this->config->baseUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => ! $stream,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT_MS => $remainingMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(10000, $remainingMs),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received, &$raw, $stream, $streamBuffer): int {
                $received += strlen($chunk);
                if ($received > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                if ($stream) {
                    $streamBuffer->append($chunk);
                } else {
                    $raw .= $chunk;
                }
                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($ok === false || $httpCode !== 200) {
            throw ChatError::providerError('No se pudo completar la consulta. Reintentá en unos minutos.');
        }

        if ($stream) {
            $streamBuffer->close();
            $content = $streamBuffer->accumulatedContent();
            $toolCalls = $streamBuffer->accumulatedToolCalls();
            $tokensUsed = $streamBuffer->accumulatedTokens();
        } else {
            $data = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
            $response = MiniMaxResponse::fromArray($data);
            $content = $response->content;
            $toolCalls = $response->toolCalls;
            $tokensUsed = $response->tokensUsed;
        }

        return new AIResponse(
            content: $content,
            toolCalls: $toolCalls,
            tokensUsed: $tokensUsed,
        );
    }
}
