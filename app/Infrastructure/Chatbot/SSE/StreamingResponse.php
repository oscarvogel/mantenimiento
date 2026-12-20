<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\SSE;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Helper para emitir Server-Sent Events estándar para chat.
 *
 * Formato esperado por el frontend (texto/event-stream):
 *   event: chunk\ndata: "...texto..."\n\n
 *   event: pending_tools\ndata: {...}\n\n
 *   event: error\ndata: "mensaje"\n\n
 *   event: done\ndata: \n\n
 */
final class StreamingResponse
{
    public function __construct(
        private readonly ResponseInterface $response,
    ) {}

    public function sendHeaders(): void
    {
        $this->response
            ->setHeader('Content-Type', 'text/event-stream; charset=utf-8')
            ->setHeader('Cache-Control', 'no-cache, no-transform')
            ->setHeader('Connection', 'keep-alive')
            ->setHeader('X-Accel-Buffering', 'no')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->sendHeaders();
    }

    public function sendChunk(string $text): void
    {
        $this->write("event: chunk\ndata: " . $this->escape($text) . "\n\n");
    }

    /**
     * @param array<int, array<string, mixed>>|array<string, mixed> $toolCalls
     */
    public function sendPendingTools(array $toolCalls): void
    {
        $encoded = json_encode($toolCalls, JSON_THROW_ON_ERROR);
        $this->write("event: pending_tools\ndata: {$encoded}\n\n");
    }

    public function sendTables(array $tables): void
    {
        if ($tables !== []) {
            $this->write("event: tables\ndata: " . json_encode($tables, JSON_THROW_ON_ERROR) . "\n\n");
        }
    }

    public function sendFinal(string $text): void
    {
        $this->write("event: final\ndata: " . $this->escape($text) . "\n\n");
    }

    /**
     * @param list<string> $suggestions
     */
    public function sendSuggestions(array $suggestions): void
    {
        $encoded = json_encode(array_values($suggestions), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->write("event: suggestions\ndata: {$encoded}\n\n");
    }

    public function sendDone(): void
    {
        $this->write("event: screen_events\ndata: [{\"type\":\"refresh\",\"target\":\"conversations\"}]\n\n");
        $this->write("event: done\ndata: \n\n");
    }

    public function sendError(string $message): void
    {
        $this->write("event: error\ndata: " . $this->escape($message) . "\n\n");
    }

    private function write(string $payload): void
    {
        echo $payload;
        if (function_exists('ob_get_level') && ob_get_level() > 0) {
            @ob_flush();
        }
        @flush();
    }

    private function escape(string $text): string
    {
        // SSE requiere escape de \n a \\n dentro del data. Mantener acentos y caracteres.
        return str_replace(["\r", "\n"], ['\\r', '\\n'], $text);
    }
}
