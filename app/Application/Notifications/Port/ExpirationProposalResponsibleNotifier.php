<?php

declare(strict_types=1);

namespace App\Application\Notifications\Port;

/**
 * Avisa por WhatsApp a los responsables de mantenimiento de la empresa que
 * un chofer acaba de subir una propuesta de regularización de vencimiento.
 *
 * Es un aviso posterior a la creación de la propuesta PENDIENTE: nunca forma
 * parte de su transacción y nunca puede revertirla. El enlace que incluye el
 * mensaje solo navega al panel de vencimientos; aprobar sigue exigiendo
 * sesión, permiso, CSRF y alcance en servidor.
 */
interface ExpirationProposalResponsibleNotifier
{
    /**
     * Encola un WhatsApp por responsable con teléfono válido.
     *
     * @return int cantidad de entregas encoladas (0 si no había destinatarios
     *             válidos, la empresa no tiene WhatsApp habilitado o el
     *             canal no está disponible)
     */
    public function notifyResponsiblesOfProposal(int $regularizationId, string $panelUrl): int;
}
