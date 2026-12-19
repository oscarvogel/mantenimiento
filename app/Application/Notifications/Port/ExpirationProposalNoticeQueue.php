<?php

declare(strict_types=1);

namespace App\Application\Notifications\Port;

/**
 * Encola en la cola de entregas WhatsApp (`notificacion_whatsapp_entregas`)
 * el aviso de una propuesta de vencimiento para un usuario responsable.
 */
interface ExpirationProposalNoticeQueue
{
    /**
     * @return int id de la entrega encolada; 0 si la clave de entrega ya
     *             existía (el reintento del aviso no duplica)
     */
    public function enqueueExpirationProposalNoticeForUser(
        int $companyId,
        ?int $equipmentId,
        int $userId,
        string $eventType,
        string $deliveryKey,
        string $phone,
        string $instanceId,
        string $message,
        string $scheduledAt,
    ): int;
}
