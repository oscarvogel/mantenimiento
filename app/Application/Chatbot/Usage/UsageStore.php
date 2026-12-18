<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Usage;

interface UsageStore
{
    public function start(int $company, int $user, int $conversation): int;
    public function finish(int $company, int $user, int $id, array $result): void;
    public function recent(int $company, int $user): array;
}
