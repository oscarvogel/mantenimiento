<?php

declare(strict_types=1);

namespace App\Application\Chatbot;

use App\Application\Chatbot\Port\WorkspaceConversations;
use App\Application\Chatbot\Port\DraftStore;
use App\Application\Identity\ActorContext;
use DomainException;

final readonly class ChatWorkspace
{
    public function __construct(private WorkspaceConversations $conversations, private DraftStore $drafts) {}

    private function company(ActorContext $actor): int
    {
        if ($actor->isSuperAdmin() || ! $actor->hasPermission('chatbot.usar') || ! $actor->companyId()) {
            throw new DomainException('No tenés acceso al Centro de Operaciones.');
        }
        return $actor->companyId();
    }

    public function read(ActorContext $actor, int $offset = 0): array
    {
        $company = $this->company($actor);
        $user = $actor->userId();
        $recent = $this->conversations->findByUser($user, $company, 31, max(0, $offset));
        return [
            'conversations' => array_map(static fn ($c) => [
                'id' => $c->id, 'title' => $c->titulo ?: 'Conversación ' . $c->id,
                'updatedAt' => $c->updatedAt->format(DATE_ATOM),
            ], array_slice($recent, 0, 30)),
            'more' => count($recent) > 30,
            'drafts' => $this->drafts->active($company, $user),
        ];
    }

    public function rename(ActorContext $actor, array $fields): string
    {
        $company = $this->company($actor);
        $id = filter_var($fields['conversationId'] ?? null, FILTER_VALIDATE_INT);
        $title = $fields['title'] ?? null;
        if (array_diff(array_keys($fields), ['conversationId', 'title']) || ! $id || $id < 1
            || ! is_string($title) || ! preg_match('/\A[^\p{Cc}\p{Cf}]{1,100}\z/u', $title)
            || ! preg_match('/\S/u', $title)) {
            throw new DomainException('Escribí un nombre de 1 a 100 caracteres en una sola línea.');
        }

        $title = trim($title);
        if (! $this->conversations->renameOwned($id, $actor->userId(), $company, $title)) {
            throw new DomainException('No se pudo cambiar el nombre de esta conversación.');
        }
        return $title;
    }

    public function save(ActorContext $actor, array $fields): void
    {
        $company = $this->company($actor);
        $user = $actor->userId();
        $id = filter_var($fields['id'] ?? 0, FILTER_VALIDATE_INT);
        $revision = filter_var($fields['revision'] ?? 0, FILTER_VALIDATE_INT);
        $conversation = filter_var($fields['conversationId'] ?? null, FILTER_VALIDATE_INT);
        $state = $fields['state'] ?? '';
        $text = $fields['content'] ?? '';
        if (array_diff(array_keys($fields), ['id', 'revision', 'conversationId', 'state', 'content'])
            || $id === false || $revision === false || $id < 0 || $revision < 0 || (($id === 0) !== ($revision === 0))
            || ! in_array($state, ['borrador', 'pendiente', 'archivado'], true)
            || ! is_string($text) || strlen($text) > 16000 || ! mb_check_encoding($text, 'UTF-8')
            || ($state === 'archivado' ? ! $id : trim($text) === '')
            || ! $conversation || ! $this->conversations->findOwned($conversation, $user, $company)) {
            throw new DomainException('Revisá el texto y la conversación del borrador.');
        }

        if (! $this->drafts->save($company, $user, $conversation, trim($text), $state, $id, $revision)) {
            throw new DomainException('El borrador cambió o ya no está disponible. Actualizá la lista.');
        }
    }
}
