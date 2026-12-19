<?php

declare(strict_types=1);

namespace App\Application\Notifications;

/**
 * Texto (español) del WhatsApp que avisa al responsable que un chofer subió
 * el comprobante de un vencimiento. El enlace solo navega al panel: no
 * aprueba nada por sí solo.
 */
final class ExpirationProposalNoticeMessageBuilder
{
    public function build(
        string $companyName,
        string $recipientName,
        string $driverName,
        string $equipmentLabel,
        string $expirationType,
        ?string $currentExpiresAt,
        string $proposedExpiresAt,
        bool $hasWarnings,
        string $panelUrl,
        bool $pilotEnabled,
        bool $realPhoneValid,
    ): string {
        $companyName = trim($companyName);
        $recipientName = trim($recipientName);
        $firstName = trim(explode(' ', $recipientName)[0] ?? '');
        $driverName = trim($driverName);
        $equipmentLabel = trim($equipmentLabel);
        $expirationType = trim($expirationType);

        $pilotHeader = $pilotEnabled
            ? (new PilotMessageHeader())->build(
                'ES',
                $recipientName === '' ? 'Responsable de mantenimiento' : $recipientName,
                $realPhoneValid,
            )
            : '';

        $greeting = $firstName === '' ? 'Hola 👋' : 'Hola ' . $firstName . ' 👋';
        $who = $driverName === '' ? 'Un chofer subió' : $driverName . ' subió';

        $dates = $currentExpiresAt !== null && trim($currentExpiresAt) !== '' && $currentExpiresAt !== $proposedExpiresAt
            ? $this->dmy($currentExpiresAt) . ' → ' . $this->dmy($proposedExpiresAt)
            : $this->dmy($proposedExpiresAt);
        $typeLabel = $expirationType === '' ? 'Vencimiento' : $expirationType;

        $warningLine = $hasWarnings
            ? "⚠️ Tiene advertencias de la IA: revisá la foto antes de aprobar.\n\n"
            : '';

        return $pilotHeader
            . '*' . ($companyName === '' ? 'Empresa' : $companyName) . " · Mantenimiento*\n\n"
            . $greeting . "\n\n"
            . $who . " el comprobante de un vencimiento para que lo revises:\n\n"
            . '🚛 *' . ($equipmentLabel === '' ? 'Equipo' : $equipmentLabel) . "*\n"
            . '• ' . $typeLabel . ': ' . $dates . "\n\n"
            . $warningLine
            . "Revisá la propuesta y autorizala desde la pantalla de vencimientos:\n"
            . trim($panelUrl) . "\n\n"
            . "_Sistema de mantenimiento desarrollado por Vogel Consultoría._";
    }

    private function dmy(string $isoDate): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($isoDate));

        return $date === false ? trim($isoDate) : $date->format('d/m/Y');
    }
}
