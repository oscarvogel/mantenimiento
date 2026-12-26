<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Port;

use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ToolDefinition;

/**
 * Puerto opcional del orquestador para ofrecer herramientas de escritura y
 * crear propuestas confirmables en el servidor. Sin implementación, el chat
 * conserva su comportamiento exclusivamente de lectura.
 */
interface AgentWriteProposer
{
    /** @return list<ToolDefinition> */
    public function availableFor(ActorContext $actor): array;

    /**
     * Crea una propuesta persistida. La sucursal y los argumentos canónicos los
     * determina el servidor; nunca se aceptan del modelo ni del cliente.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function propose(ActorContext $actor, int $conversationId, string $name, array $arguments): array;
}
