<?php

declare(strict_types=1);

namespace App\Application\Expirations;

use DateTimeImmutable;

/** Clasificación de un enlace público de vencimientos según su estado. */
final class ExpirationPublicLinkAccess
{
    public const VALID = 'VIGENTE';
    public const EXPIRED = 'EXPIRADO';
    public const REVOKED = 'REVOCADO';
    public const USED = 'USADO';

    /** @param array<string, mixed> $link fila de vencimiento_enlaces_publicos */
    public static function classify(array $link, DateTimeImmutable $now): string
    {
        if (! empty($link['usado_at'])) {
            return self::USED;
        }
        if (! empty($link['revocado_at'])) {
            return self::REVOKED;
        }

        $expiresAt = new DateTimeImmutable((string) ($link['expira_at'] ?? ''));
        if ($expiresAt <= $now) {
            return self::EXPIRED;
        }

        return self::VALID;
    }

    /**
     * Fecha del digest que originó el enlace (clave_entrega ...:fecha:YYYYMMDD).
     * Es la fecha de referencia del conjunto de vencimientos del token: el
     * chofer puede abrir el enlace dentro de las 72 h sin que el conjunto le
     * cambie por los hitos diarios. Fallback: 72 h antes de la expiración.
     *
     * @param array<string, mixed> $link
     */
    public static function deliveryDate(array $link): DateTimeImmutable
    {
        if (preg_match('/:fecha:(\d{8})$/', (string) ($link['clave_entrega'] ?? ''), $matches) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Ymd', $matches[1]);
            if ($date !== false) {
                return $date;
            }
        }

        $expiresAt = new DateTimeImmutable((string) ($link['expira_at'] ?? 'now'));

        return $expiresAt->modify('-72 hours');
    }
}
