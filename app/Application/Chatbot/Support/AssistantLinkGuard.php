<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Support;

use App\Domain\Chatbot\Message;

/**
 * Guardián puro de links en la respuesta final del asistente.
 *
 * La IA elige el texto, pero el backend controla qué URLs se pueden mostrar:
 * sólo se conservan las URLs literales devueltas por tools en el campo `links`
 * de la conversación (comprobación exacta). Un link Markdown con una URL no
 * permitida se degrada a su texto; una URL suelta no permitida se elimina.
 *
 * No conoce HTTP, base de datos ni el proveedor de IA.
 */
final class AssistantLinkGuard
{
    /**
     * @param list<string> $allowedUrls
     */
    public static function sanitize(string $text, array $allowedUrls): string
    {
        if ($text === '') {
            return '';
        }

        $allowed = [];
        foreach ($allowedUrls as $url) {
            $trimmed = trim((string) $url);
            if ($trimmed !== '') {
                $allowed[$trimmed] = true;
            }
        }

        $pattern = '/\[([^\]]*)\]\(([^)\s]+)\)|(https?:\/\/[^\s<>()\[\]"\']+)/u';
        $sanitized = preg_replace_callback(
            $pattern,
            static function (array $match) use ($allowed): string {
                if (array_key_exists(1, $match) && isset($match[2]) && $match[2] !== '') {
                    $label = $match[1];
                    $url = $match[2];

                    return isset($allowed[$url]) ? $match[0] : $label;
                }

                $raw = $match[3] ?? '';
                $trailing = '';
                while ($raw !== '' && preg_match('/[.,;:!?]$/', $raw) === 1) {
                    $trailing = substr($raw, -1) . $trailing;
                    $raw = substr($raw, 0, -1);
                }

                if ($raw === '') {
                    return $trailing;
                }

                return isset($allowed[$raw]) ? $raw . $trailing : $trailing;
            },
            $text,
        );

        return $sanitized ?? $text;
    }

    /**
     * Reúne todas las strings URL que aparecen dentro de `links` (a cualquier
     * profundidad) en los resultados de tools del historial.
     *
     * @param list<Message> $messages
     * @return list<string>
     */
    public static function allowedUrlsFromMessages(array $messages): array
    {
        $urls = [];
        foreach ($messages as $message) {
            if ($message->role !== 'tool' || ! is_array($message->toolCalls)) {
                continue;
            }

            self::collectFromLinks($message->toolCalls['result'] ?? [], $urls);
        }

        return array_values(array_unique($urls));
    }

    private static function collectFromLinks(mixed $node, array &$urls): void
    {
        if (! is_array($node)) {
            return;
        }

        foreach ($node as $key => $value) {
            if ($key === 'links') {
                self::collectUrlStrings($value, $urls);
                continue;
            }

            if (is_array($value)) {
                self::collectFromLinks($value, $urls);
            }
        }
    }

    private static function collectUrlStrings(mixed $node, array &$urls): void
    {
        if (is_string($node)) {
            $trimmed = trim($node);
            if (preg_match('~^https?://\S+$~i', $trimmed) === 1) {
                $urls[] = $trimmed;
            }

            return;
        }

        if (is_array($node)) {
            foreach ($node as $child) {
                self::collectUrlStrings($child, $urls);
            }
        }
    }
}
