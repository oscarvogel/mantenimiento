<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Port;

interface WorkspaceConversations extends ConversationRepository
{
    public function renameOwned(int $id, int $user, int $company, string $title): bool;
}
