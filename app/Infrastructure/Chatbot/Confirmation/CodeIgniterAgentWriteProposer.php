<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Confirmation;

use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\ConfirmationService;
use App\Application\Chatbot\Confirmation\RegisterReadingCapability;
use App\Application\Chatbot\Port\AgentWriteProposer;
use App\Application\Identity\ActorContext;
use App\Infrastructure\Chatbot\Tools\AgentWriteCapabilities;
use CodeIgniter\Database\BaseConnection;

final class CodeIgniterAgentWriteProposer implements AgentWriteProposer
{
    public function __construct(
        private readonly BaseConnection $database,
        private readonly ConfirmationService $confirmations,
    ) {
    }

    /** @return list<\App\Domain\Chatbot\ToolDefinition> */
    public function availableFor(ActorContext $actor): array
    {
        return AgentWriteCapabilities::availableFor($actor);
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    public function propose(ActorContext $actor, int $conversationId, string $name, array $arguments): array
    {
        $branchId = $this->resolveBranch($actor, $name, $arguments);

        return $this->confirmations->propose($actor, $conversationId, $branchId, $name, $arguments);
    }

    /**
     * La sucursal se deriva del equipo en el servidor y del alcance del actor.
     * Un equipo inexistente, de otra empresa o de una sucursal no autorizada se
     * informa como no disponible sin revelar si existe.
     *
     * @param array<string, mixed> $arguments
     */
    private function resolveBranch(ActorContext $actor, string $name, array $arguments): int
    {
        if ($name !== RegisterReadingCapability::NAME) {
            throw ConfirmationError::denied();
        }

        $companyId = $actor->companyId();
        $equipmentId = $arguments['equipment_id'] ?? null;
        if ($actor->isSuperAdmin() || $companyId === null || ! is_int($equipmentId) || $equipmentId <= 0) {
            throw ConfirmationError::unavailable();
        }

        $row = $this->database->table('equipos')
            ->select('sucursal_id')
            ->where('id', $equipmentId)
            ->where('empresa_id', $companyId)
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();
        if ($row === null) {
            throw ConfirmationError::unavailable();
        }

        $branchId = (int) $row['sucursal_id'];
        if ($branchId <= 0 || ! $actor->canAccessBranch($companyId, $branchId)) {
            throw ConfirmationError::unavailable();
        }

        return $branchId;
    }
}
