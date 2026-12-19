<?php

declare(strict_types=1);

namespace App\Application\Expirations;

use App\Application\Expirations\Port\DriverExpirationDigestReader;
use App\Application\Expirations\Port\ExpirationPublicLinkRepository;
use App\Application\Expirations\Port\ExpirationRegularizationRepository;
use App\Application\Expirations\Port\ExpirationUnitOfWork;
use App\Domain\Expirations\ExpirationRegularization;
use DateTimeImmutable;
use DomainException;

/**
 * Envía la propuesta del chofer desde la página pública: revalida en servidor
 * el enlace, la asignación vigente, el conjunto del token y las fechas; crea
 * la regularización PENDIENTE con el adjunto ya almacenado en privado y
 * consume el enlace. No confía en la IA ni en el cliente.
 */
final class SubmitExpirationProposal
{
    public function __construct(
        private readonly ExpirationRegularizationRepository $regularizations,
        private readonly ExpirationPublicLinkRepository $links,
        private readonly DriverExpirationDigestReader $digestReader,
        private readonly ExpirationUnitOfWork $unitOfWork,
    ) {
    }

    /**
     * @param array<string, mixed> $link fila del enlace resuelto por hash
     * @param array<string, mixed> $extraction extracción de la IA acotada ([] = carga manual)
     * @param array{path:string,name:string,mime:string,bytes:int} $attachment archivo ya guardado en el almacenamiento privado
     * @return int id de la regularización creada
     */
    public function execute(
        array $link,
        int $expirationId,
        DateTimeImmutable $proposedExpiresAt,
        ?DateTimeImmutable $issuedAt,
        ?string $documentNumber,
        array $extraction,
        array $attachment,
        DateTimeImmutable $now,
    ): int {
        $status = ExpirationPublicLinkAccess::classify($link, $now);
        if ($status !== ExpirationPublicLinkAccess::VALID) {
            throw new DomainException(match ($status) {
                ExpirationPublicLinkAccess::EXPIRED => 'Este enlace venció (las 72 horas ya pasaron). Pedí uno nuevo al responsable de mantenimiento.',
                ExpirationPublicLinkAccess::USED => 'Este enlace ya fue usado para enviar una propuesta. Si necesitás enviar otra, pedí uno nuevo.',
                default => 'Este enlace ya no está vigente. Pedí uno nuevo al responsable de mantenimiento.',
            });
        }

        $companyId = (int) ($link['empresa_id'] ?? 0);
        $employeeId = (int) ($link['empleado_id'] ?? 0);
        if ($companyId <= 0 || $employeeId <= 0) {
            throw new DomainException('El enlace no es válido.');
        }

        $nowDate = new DateTimeImmutable($now->format('Y-m-d'));
        $proposedExpiresAt = new DateTimeImmutable($proposedExpiresAt->format('Y-m-d'));
        if ($issuedAt !== null) {
            $issuedAt = new DateTimeImmutable($issuedAt->format('Y-m-d'));
            if ($issuedAt > $proposedExpiresAt) {
                throw new DomainException('La fecha de emisión no puede ser posterior al nuevo vencimiento.');
            }
        }

        // El vencimiento debe pertenecer al conjunto del token (fecha de la
        // entrega que lo originó) y seguir activo; el lector compartido ya
        // excluye inactivos, borrados y regularizaciones PENDIENTE.
        $item = null;
        foreach ($this->digestReader->itemsForDriver($companyId, $employeeId, ExpirationPublicLinkAccess::deliveryDate($link)) as $candidate) {
            if ((int) $candidate['expiration_id'] === $expirationId) {
                $item = $candidate;
                break;
            }
        }
        if ($item === null) {
            throw new DomainException('Ese vencimiento ya no está entre los que te avisaron o dejó de estar vigente.');
        }

        // La asignación puede haber cambiado entre el mensaje y la subida.
        if (! $this->digestReader->driverIsAssignedToEquipment($companyId, $employeeId, (int) $item['equipment_id'], $nowDate)) {
            throw new DomainException('Ya no estás asignado a este equipo, así que no se puede enviar la propuesta desde este enlace.');
        }

        $currentExpiresAt = new DateTimeImmutable($item['expires_at']->format('Y-m-d'));
        if ($proposedExpiresAt === $currentExpiresAt) {
            throw new DomainException('La fecha propuesta es igual a la vigente. Revisá la fecha del comprobante.');
        }
        if ($proposedExpiresAt < $currentExpiresAt) {
            throw new DomainException('La fecha propuesta debe ser posterior al vencimiento vigente ('
                . $currentExpiresAt->format('d/m/Y') . ').');
        }

        $warnings = ExpirationProposalWarnings::fromExtraction($extraction, (string) $item['plate'], (string) $item['type']);
        $extraction['advertencias'] = $warnings;
        $extraction['vencimiento_vigente_al_enviar'] = $currentExpiresAt->format('Y-m-d');
        $extraction['metodo_carga'] = ($extraction['metodo_carga'] ?? '') === 'IA' ? 'IA' : 'MANUAL';

        $regularization = new ExpirationRegularization(
            $companyId,
            $expirationId,
            $employeeId,
            $nowDate,
            $proposedExpiresAt,
            issuedAt: $issuedAt,
            documentNumber: $documentNumber,
            extraction: $extraction,
        );

        return $this->unitOfWork->transactional(function () use ($regularization, $attachment, $companyId, $link, $now): int {
            $regularizationId = $this->regularizations->createPending($regularization);
            $this->regularizations->addAttachment(
                $companyId,
                $regularizationId,
                (string) $attachment['path'],
                (string) $attachment['name'],
                (string) $attachment['mime'],
                (int) $attachment['bytes'],
            );
            $this->links->markUsed((int) ($link['id'] ?? 0), $now->format('Y-m-d H:i:s'));

            return $regularizationId;
        });
    }
}
