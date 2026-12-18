<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Port;

interface DraftStore
{
    public function active(int $company, int $user): array;

    public function save(int $company, int $user, int $conversation, string $text, string $state, int $id, int $revision): bool;
}
