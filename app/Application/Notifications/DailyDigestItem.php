<?php

declare(strict_types=1);

namespace App\Application\Notifications;

final readonly class DailyDigestItem
{
    public function __construct(
        private string $subject,
        private string $detail,
        private bool $isNew,
        private int $urgency,
    ) {
    }

    public function subject(): string { return $this->subject; }
    public function detail(): string { return $this->detail; }
    public function isNew(): bool { return $this->isNew; }
    public function urgency(): int { return $this->urgency; }
}
