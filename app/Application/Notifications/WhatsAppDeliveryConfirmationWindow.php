<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use DateTimeImmutable;

/**
 * Plazo único durante el cual una entrega WhatsApp en PENDIENTE_CONFIRMACION
 * sigue consultándose al proveedor y cuenta como pendiente.
 *
 * Pasado el plazo, la entrega conserva su estado y no se reenvía: deja de
 * consultarse y de contarse como pendiente en el panel de automatizaciones.
 */
final class WhatsAppDeliveryConfirmationWindow
{
    public const DAYS = 7;

    /**
     * Fecha y hora mínima (inclusive) de COALESCE(updated_at, created_at).
     */
    public static function cutoff(DateTimeImmutable $now): string
    {
        return $now->modify('-' . self::DAYS . ' days')->format('Y-m-d H:i:s');
    }
}
