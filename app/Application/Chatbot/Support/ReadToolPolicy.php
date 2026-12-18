<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Support;

use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ToolDefinition;

/** El despacho ordinario (incluidas las consultas deterministas) es siempre de lectura. */
final class ReadToolPolicy
{
    public static function available(?ToolDefinition $tool, ActorContext $actor): bool
    {
        return $tool !== null && ! $tool->isWrite && $tool->permission !== ''
            && ! $actor->isSuperAdmin() && ($actor->companyId() ?? 0) > 0
            && $actor->hasPermission('chatbot.usar') && $actor->hasPermission($tool->permission);
    }

    public static function validArguments(ToolDefinition $tool, array $arguments): bool
    {
        if (array_diff_key($arguments, $tool->parameters) !== []) {
            return false;
        }
        foreach ($tool->parameters as $key => $schema) {
            if (! array_key_exists($key, $arguments)) {
                if ($schema['required'] ?? true) {
                    return false;
                }
                continue;
            }

            $value = $arguments[$key];
            $valid = match ($schema['type'] ?? null) {
                'integer' => is_int($value) && $value >= ($schema['minimum'] ?? 1)
                    && $value <= ($schema['maximum'] ?? PHP_INT_MAX),
                'string' => self::text($value, $schema['maxLength'] ?? 255)
                    && (! isset($schema['enum']) || in_array(strtoupper($value), $schema['enum'], true))
                    && (($schema['format'] ?? null) !== 'date' || self::date($value)),
                'array' => self::states($value),
                default => false,
            };
            if (! $valid) {
                return false;
            }
        }

        return ! isset($arguments['from'], $arguments['to']) || $arguments['from'] <= $arguments['to'];
    }

    private static function text(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) !== '' && ! str_contains($value, "\0")
            && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= $max;
    }

    private static function date(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match) === 1
            && checkdate((int) $match[2], (int) $match[3], (int) $match[1]);
    }

    private static function states(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 12) {
            return false;
        }
        foreach ($value as $state) {
            if (! self::text($state, 64)) {
                return false;
            }
        }

        return true;
    }
}
