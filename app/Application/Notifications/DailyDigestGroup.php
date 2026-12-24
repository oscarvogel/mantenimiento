<?php

declare(strict_types=1);

namespace App\Application\Notifications;

final readonly class DailyDigestGroup
{
    /** @param list<DailyDigestItem> $items */
    public function __construct(
        private int $order,
        private string $header,
        private array $items,
        private bool $inline = false,
    ) {
    }

    public function order(): int { return $this->order; }
    public function header(): string { return $this->header; }
    /** @return list<DailyDigestItem> */
    public function items(): array { return $this->items; }
    public function isInline(): bool { return $this->inline; }
    public function countsAsTopic(): bool { return $this->order <= 8; }
}
