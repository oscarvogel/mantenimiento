<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Application\Chatbot\Command\SendMessageCommand;
use DomainException;

final class ChatbotInput
{
    public static function message(array $post): SendMessageCommand
    {
        if (array_diff(array_keys($post), ['conversationId', 'content', 'screen']) !== []) {
            throw new DomainException('El mensaje contiene campos no admitidos.');
        }

        $id = filter_var($post['conversationId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $content = $post['content'] ?? null;
        if (! $id || ! is_string($content) || strlen($content) > 16000 || trim($content) === '' || ! mb_check_encoding($content, 'UTF-8')) {
            throw new DomainException('Elegí una conversación y escribí un mensaje válido de hasta 16 000 bytes.');
        }

        $screen = $post['screen'] ?? '';
        if (! in_array($screen, ['', 'chatbot', 'equipment', 'work-orders', 'trips-operations', 'plans', 'quick-readings', 'dashboard'], true)) {
            throw new DomainException('Contexto de pantalla inválido.');
        }

        return new SendMessageCommand($id, $content, screen: $screen);
    }

    /** @return array{string, string} */
    public static function decision(array $post): array
    {
        $id = $post['confirmation_id'] ?? null;
        $action = $post['action'] ?? 'confirm';
        if (array_diff(array_keys($post), ['confirmation_id', 'action']) !== []
            || ! is_string($id) || ! preg_match('/\A[a-f0-9]{64}\z/', $id)
            || ! in_array($action, ['confirm', 'cancel', 'correct'], true)) {
            throw new DomainException('La confirmación no es válida. Pedí una nueva propuesta.');
        }

        return [$id, $action];
    }
}
