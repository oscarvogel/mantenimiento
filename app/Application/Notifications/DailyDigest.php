<?php

declare(strict_types=1);

namespace App\Application\Notifications;

final readonly class DailyDigest
{
    /** @param list<DailyDigestGroup> $groups */
    public function __construct(private array $groups)
    {
    }

    /** @return list<DailyDigestGroup> */
    public function groups(): array { return $this->groups; }

    public function isEmpty(): bool { return $this->totalItemCount() === 0; }

    /** Cuenta los ítems de los grupos 1 a 8, incluidos los que se recortan al mostrar. */
    public function topicCount(): int
    {
        $count = 0;
        foreach ($this->groups as $group) {
            if ($group->countsAsTopic()) {
                $count += count($group->items());
            }
        }
        return $count;
    }

    public function totalItemCount(): int
    {
        $count = 0;
        foreach ($this->groups as $group) {
            $count += count($group->items());
        }
        return $count;
    }

    public function hasUrgentItems(): bool
    {
        foreach ($this->groups as $group) {
            if ($group->order() <= 3 && $group->items() !== []) {
                return true;
            }
        }
        return false;
    }

    public function hasNewItems(): bool
    {
        foreach ($this->groups as $group) {
            foreach ($group->items() as $item) {
                if ($item->isNew()) {
                    return true;
                }
            }
        }
        return false;
    }

    public function shouldSend(): bool
    {
        return $this->hasUrgentItems() || $this->hasNewItems();
    }
}
