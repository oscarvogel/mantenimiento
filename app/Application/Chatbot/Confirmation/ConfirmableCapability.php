<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Confirmation;

use App\Application\Identity\ActorContext;

/**
 * Adaptador de un caso de uso transaccional de riesgo ordinario.
 * No registrar operaciones sensibles, secretos ni efectos externos irreversibles.
 */
interface ConfirmableCapability
{
    public function version(): string;

    public function permission(): string;

    /**
     * Valida esquema, permisos, sucursal y entidades en el caso de uso real.
     * Bloquea los registros relevantes y devuelve una vista previa determinista
     * con el estado que cambiaría. Ante faltantes o ambigüedad lanza ConfirmationError.
     */
    public function preview(ActorContext $actor, int $branchId, array $arguments): array;

    /**
     * Mismo caso de uso y transacción que la interfaz tradicional. Debe lanzar
     * ante fallo y devolver solo el resultado autorizado apto para persistir.
     */
    public function execute(ActorContext $actor, int $branchId, array $arguments, string $idempotencyKey): array;
}
