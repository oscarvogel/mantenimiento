<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Usage;

use App\Application\Chatbot\Port\AIProvider;

final readonly class ProviderPlan
{
    public function __construct(
        public AIProvider $client,
        public string $provider,
        public string $model,
        public bool $ownKey,
        public ?string $currency,
        private ?string $costPerMillion,
    ) {}

    /** Hasta seis decimales por millón, calculado como billonésimas enteras. */
    public function cost(?int $tokens): ?string
    {
        if ($tokens === null || $tokens < 0 || $this->currency === null
            || ! preg_match('/^([0-9]{1,6})(?:\.([0-9]{1,6}))?$/D', $this->costPerMillion ?? '', $parts)) {
            return null;
        }
        $rate = (int) ($parts[1] . str_pad($parts[2] ?? '', 6, '0'));
        if ($rate > 0 && $tokens > intdiv(PHP_INT_MAX, $rate)) {
            return null;
        }
        $amount = $tokens * $rate;
        return sprintf('%d.%012d', intdiv($amount, 1_000_000_000_000), $amount % 1_000_000_000_000);
    }
}
