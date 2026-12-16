<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

final class WhatsAppPhone
{
    public static function normalize(?string $phone): ?string
    {
        $raw = trim((string) $phone);
        if ($raw === '') {
            return null;
        }

        // Se aceptan formatos humanos habituales: +54 9 3755 56-7158,
        // (+54) 9 3764.12.3456, etc. Se quitan separadores y el + inicial; el
        // resto debe ser estrictamente numérico (cualquier letra sigue siendo
        // inválida).
        $raw = preg_replace('/[\s\p{Zs}]+/u', '', $raw) ?? '';
        $raw = str_replace(['(', ')', '-', '.', '/'], '', $raw);
        if (str_starts_with($raw, '+')) {
            $raw = substr($raw, 1);
        }
        if ($raw === '' || preg_match('/^[0-9]+$/', $raw) !== 1) {
            return null;
        }
        if (preg_match('/^[1-9][0-9]{9,14}$/', $raw) !== 1) {
            return null;
        }

        if (str_starts_with($raw, '54')) {
            return preg_match('/^549[0-9]{10}$/', $raw) === 1 ? $raw : null;
        }
        if (str_starts_with($raw, '55')) {
            return preg_match('/^55[0-9]{10,11}$/', $raw) === 1 ? $raw : null;
        }
        if (str_starts_with($raw, '56')) {
            return preg_match('/^56[0-9]{9}$/', $raw) === 1 ? $raw : null;
        }

        return $raw;
    }
}
