<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Application\Notifications\Port\ExpirationProposalNoticeContextReader;
use App\Application\Notifications\Port\ExpirationProposalNoticeQueue;
use App\Application\Notifications\Port\ExpirationProposalResponsibleNotifier;
use App\Application\Notifications\Port\GlobalNotificationSettingsStore;
use App\Application\Notifications\Port\NotificationClock;
use App\Application\Notifications\Port\WhatsAppNotificationGateway;
use App\Domain\Notifications\DriverNotificationTypes;

/**
 * Avisa por WhatsApp a los «Responsable de mantenimiento» de la empresa que
 * un chofer acaba de crear una regularización PENDIENTE desde la página
 * pública.
 *
 * Se invoca después del commit de SubmitExpirationProposal: si algo acá
 * falla, la propuesta ya creada queda intacta y el chofer ve su
 * confirmación. La entrega es idempotente por clave determinística
 * (empresa, regularización, usuario).
 */
final readonly class NotifyResponsiblesOfExpirationProposal implements ExpirationProposalResponsibleNotifier
{
    public const EVENT_TYPE = DriverNotificationTypes::EXPIRATION_PROPOSAL_PENDING;

    public function __construct(
        private ExpirationProposalNoticeContextReader $contextReader,
        private ExpirationProposalNoticeQueue $noticeQueue,
        private WhatsAppNotificationGateway $gateway,
        private GlobalNotificationSettingsStore $settings,
        private NotificationClock $clock,
        private ExpirationProposalNoticeMessageBuilder $builder,
    ) {
    }

    public function notifyResponsiblesOfProposal(int $regularizationId, string $panelUrl): int
    {
        if ($regularizationId <= 0) {
            return 0;
        }

        if (! $this->gateway->available()) {
            log_message('notice', 'Aviso de propuesta de vencimiento omitido: el canal WhatsApp no está disponible (regularización {regularization}).', [
                'regularization' => $regularizationId,
            ]);

            return 0;
        }

        $context = $this->contextReader->contextForRegularization($regularizationId);
        if ($context === null) {
            log_message('notice', 'Aviso de propuesta de vencimiento omitido: la regularización {regularization} no existe.', [
                'regularization' => $regularizationId,
            ]);

            return 0;
        }

        if (! ($context['whatsappEnabled'] ?? false)) {
            log_message('notice', 'Aviso de propuesta de vencimiento omitido: la empresa {company} no tiene WhatsApp habilitado (regularización {regularization}).', [
                'company' => (int) ($context['companyId'] ?? 0),
                'regularization' => $regularizationId,
            ]);

            return 0;
        }

        $settings = $this->settings->get();
        $pilotEnabled = (bool) ($settings['whatsapp_pilot_enabled'] ?? true);
        $pilotPhone = $this->gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? ''));
        $globalInstanceId = trim((string) ($settings['whatsapp_instance_id'] ?? 'default'));

        $instanceId = trim((string) ($context['whatsappInstanceId'] ?? ''));
        if ($instanceId === '') {
            $instanceId = $globalInstanceId === '' ? 'default' : $globalInstanceId;
        }

        $extraction = is_array($context['extraction'] ?? null) ? $context['extraction'] : [];
        $warnings = $extraction['advertencias'] ?? null;
        $hasWarnings = is_array($warnings) && $warnings !== [];

        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $companyId = (int) $context['companyId'];
        $queued = 0;
        $validRecipients = 0;

        foreach ($context['recipients'] ?? [] as $recipient) {
            $userId = (int) ($recipient['userId'] ?? 0);
            if ($userId <= 0) {
                continue;
            }

            $realPhone = $this->gateway->normalizePhone((string) ($recipient['phone'] ?? ''));
            if ($realPhone === null) {
                continue;
            }

            $destination = $pilotEnabled ? $pilotPhone : $realPhone;
            if ($destination === null) {
                continue;
            }
            $validRecipients++;

            $message = $this->builder->build(
                companyName: (string) ($context['companyName'] ?? ''),
                recipientName: (string) ($recipient['name'] ?? ''),
                driverName: (string) ($context['driverName'] ?? ''),
                equipmentLabel: (string) ($context['equipmentLabel'] ?? ''),
                expirationType: (string) ($context['expirationType'] ?? ''),
                currentExpiresAt: $context['currentExpiresAt'] ?? null,
                proposedExpiresAt: (string) ($context['proposedExpiresAt'] ?? ''),
                hasWarnings: $hasWarnings,
                panelUrl: $panelUrl,
                pilotEnabled: $pilotEnabled,
                realPhoneValid: $realPhone !== null,
            );

            $deliveryKey = 'vencimiento_propuesta_pendiente:empresa:' . $companyId
                . ':regularizacion:' . $regularizationId
                . ':usuario:' . $userId;

            $deliveryId = $this->noticeQueue->enqueueExpirationProposalNoticeForUser(
                $companyId,
                $context['equipmentId'] ?? null,
                $userId,
                self::EVENT_TYPE,
                $deliveryKey,
                $destination,
                $instanceId,
                $message,
                $now,
            );
            if ($deliveryId > 0) {
                $queued++;
            }
        }

        if ($validRecipients === 0) {
            log_message('notice', 'Aviso de propuesta de vencimiento sin destinatarios válidos: ningún responsable de mantenimiento de la empresa {company} tiene un teléfono válido para WhatsApp (regularización {regularization}).', [
                'company' => $companyId,
                'regularization' => $regularizationId,
            ]);
        }

        return $queued;
    }
}
