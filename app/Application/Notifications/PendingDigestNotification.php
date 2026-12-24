<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use DateTimeImmutable;

/**
 * Notificación PENDIENTE de un usuario, ya acotada a su empresa, que el
 * armador del resumen puede contrastar contra los eventos vigentes.
 * El subject sólo se usa en avisos que no vienen de la fuente de eventos
 * (por ejemplo, la lectura semanal incumplida resuelta por el adaptador).
 */
final readonly class PendingDigestNotification
{
    public function __construct(
        private int $companyId,
        private string $type,
        private string $logicalKey,
        private ?DateTimeImmutable $createdAt,
        private ?string $entityType = null,
        private ?string $entityId = null,
        private ?string $subject = null,
    ) {
    }

    public function companyId(): int { return $this->companyId; }
    public function type(): string { return $this->type; }
    public function logicalKey(): string { return $this->logicalKey; }
    public function createdAt(): ?DateTimeImmutable { return $this->createdAt; }
    public function entityType(): ?string { return $this->entityType; }
    public function entityId(): ?string { return $this->entityId; }
    public function subject(): ?string { return $this->subject; }
}
