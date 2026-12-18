<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Confirmation;

interface ConfirmationStore
{
    /** Misma transacción para propuesta, caso de uso y auditoría. Cualquier excepción revierte todo. */
    public function transaction(callable $operation): mixed;

    /** @param array<string, int|string|null> $proposal */
    public function insert(array $proposal): void;

    /**
     * Bloqueo exclusivo hasta fin de transacción. Comprobar también el dueño de la conversación.
     * @return array<string, int|string|null>|null
     */
    public function lock(string $id, int $companyId, int $actorId): ?array;

    /** Solo cambia estado y resultado de la fila bloqueada.
     * @param array<string, int|string|null> $proposal
     */
    public function save(array $proposal): void;
}
