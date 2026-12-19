<?php

declare(strict_types=1);

namespace App\Application\Expirations;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Expirations\Port\ExpirationRegularizationRepository;
use App\Application\Expirations\Port\ExpirationUnitOfWork;
use App\Application\Expirations\Port\ExpirationVersionWriter;
use App\Domain\Expirations\Expiration;
use App\Domain\Expirations\ExpirationRegularizationStatus;
use App\Domain\Expirations\ExpirationSubjectType;
use DateTimeImmutable;
use DomainException;
use RuntimeException;

/**
 * Revisión del responsable sobre una regularización propuesta por un chofer.
 *
 * Aprobar aplica la renovación en la misma transacción (nueva versión
 * activa, anterior al historial, marca APROBADO y auditoría; si la auditoría
 * falla, rollback). Si el vencimiento ya fue renovado manualmente, aborta
 * sin marcar la propuesta. Rechazar exige motivo y libera el vencimiento.
 * Ninguna de las dos operaciones se expone al agente/chatbot (Fase 1 P0).
 */
final class ReviewExpirationRegularization
{
    public function __construct(
        private readonly ExpirationRegularizationRepository $regularizations,
        private readonly ExpirationVersionWriter $versionWriter,
        private readonly ExpirationUnitOfWork $unitOfWork,
        private readonly AuditTrail $audit,
    ) {
    }

    /** @return array{status:string,regularization_id:int,new_expiration_id:?int} */
    public function approve(int $companyId, int $regularizationId, int $actorUserId, DateTimeImmutable $now): array
    {
        return $this->unitOfWork->transactional(function () use ($companyId, $regularizationId, $actorUserId, $now): array {
            $context = $this->regularizations->findReviewContext($companyId, $regularizationId);
            if ($context === null) {
                throw new DomainException('La regularización no existe.');
            }
            if ((string) $context['estado'] !== ExpirationRegularizationStatus::PENDING->value) {
                return [
                    'status' => 'YA_REVISADA',
                    'regularization_id' => $regularizationId,
                    'new_expiration_id' => null,
                ];
            }

            $expirationId = (int) $context['vencimiento_id'];
            $expiration = $this->versionWriter->lockExpiration($companyId, $expirationId);
            if ($expiration === null || (int) ($expiration['activo'] ?? 0) !== 1 || ! empty($expiration['deleted_at'])) {
                throw new DomainException('Esta propuesta quedó superada: el vencimiento ya fue renovado por otro medio. No se modificó el vencimiento vigente; revisá la regularización.');
            }

            $subjectType = ExpirationSubjectType::from((string) ($context['sujeto_tipo'] ?? $expiration['sujeto_tipo']));
            $subjectId = (int) ($context['equipo_id'] ?? $expiration['equipo_id'] ?? 0);
            $typeId = (int) ($context['tipo_vencimiento_id'] ?? $expiration['tipo_vencimiento_id']);
            if ($subjectType !== ExpirationSubjectType::EQUIPMENT || $subjectId <= 0) {
                throw new DomainException('La revisión desde esta pantalla solo aplica a vencimientos de equipos.');
            }

            $latestActiveId = $this->versionWriter->latestActiveExpirationId($companyId, $typeId, $subjectType, $subjectId);
            if ($latestActiveId !== $expirationId) {
                throw new DomainException('Esta propuesta quedó superada: hay una versión activa más reciente del vencimiento. No se modificó el vencimiento vigente; revisá la regularización.');
            }

            $proposedExpiresAt = new DateTimeImmutable((string) $context['nueva_fecha_vencimiento']);
            $currentExpiresAt = new DateTimeImmutable((string) $expiration['fecha_vencimiento']);
            $current = new Expiration(
                $companyId,
                $typeId,
                $subjectType,
                $subjectId,
                $currentExpiresAt,
                (int) ($context['dias_aviso_previo'] ?? 30),
                empty($expiration['fecha_emision']) ? null : new DateTimeImmutable((string) $expiration['fecha_emision']),
                isset($expiration['numero_documento']) && $expiration['numero_documento'] !== null ? (string) $expiration['numero_documento'] : null,
                isset($expiration['observaciones']) && $expiration['observaciones'] !== null ? (string) $expiration['observaciones'] : null,
                isset($expiration['sucursal_id']) && $expiration['sucursal_id'] !== null ? (int) $expiration['sucursal_id'] : null,
                $expirationId,
            );
            $issuedAt = ! empty($context['propuesta_fecha_emision'])
                ? new DateTimeImmutable((string) $context['propuesta_fecha_emision'])
                : null;
            $documentNumber = isset($context['propuesta_numero_documento']) && $context['propuesta_numero_documento'] !== null && trim((string) $context['propuesta_numero_documento']) !== ''
                ? (string) $context['propuesta_numero_documento']
                : null;
            $renewed = $current->renewedVersion(
                $proposedExpiresAt,
                $issuedAt,
                $documentNumber,
                'Renovación por regularización aprobada #' . $regularizationId . ' (propuesta del chofer).',
            );

            if ($this->versionWriter->activeVersionExistsForDate(
                $companyId,
                $typeId,
                $subjectType,
                $subjectId,
                $renewed->expiresAt->format('Y-m-d'),
                $expirationId,
            )) {
                throw new DomainException('Ya existe una versión activa de este vencimiento para la fecha propuesta. No se aplicó la regularización.');
            }

            $nowText = $now->format('Y-m-d H:i:s');
            $branchId = isset($expiration['sucursal_id']) && $expiration['sucursal_id'] !== null ? (int) $expiration['sucursal_id'] : null;
            $newExpirationId = $this->versionWriter->insertVersion([
                'empresa_id' => $companyId,
                'sucursal_id' => $branchId,
                'tipo_vencimiento_id' => $typeId,
                'sujeto_tipo' => $subjectType->value,
                'equipo_id' => $subjectId,
                'empleado_id' => null,
                'fecha_emision' => $renewed->issuedAt?->format('Y-m-d'),
                'fecha_vencimiento' => $renewed->expiresAt->format('Y-m-d'),
                'numero_documento' => $renewed->documentNumber,
                'observaciones' => $renewed->notes,
                'origen' => 'REGULARIZACION',
                'importacion_id' => null,
                'activo' => 1,
                'created_by' => $actorUserId,
                'updated_by' => $actorUserId,
                'created_at' => $nowText,
                'updated_at' => $nowText,
            ]);
            $this->versionWriter->reconcileActiveVersions($companyId, $typeId, $subjectType, $subjectId, $actorUserId);
            if (! $this->versionWriter->versionIsActive($companyId, $newExpirationId)) {
                throw new RuntimeException('La nueva versión del vencimiento no quedó activa.');
            }

            $this->regularizations->approve($companyId, $regularizationId, $actorUserId, $nowText);

            $this->audit->record(new AuditEntry(
                scope: $branchId !== null ? AuditScope::SUCURSAL : AuditScope::EMPRESA,
                companyId: $companyId,
                branchId: $branchId,
                action: AuditAction::VENCIMIENTO_REGULARIZACION_APROBADA,
                entity: 'vencimiento_regularizaciones',
                entityId: (string) $regularizationId,
                actorUserId: $actorUserId,
                actorCompanyId: $companyId,
                before: [
                    'fecha_vencimiento' => $currentExpiresAt->format('Y-m-d'),
                    'vencimiento_id' => $expirationId,
                    'estado' => ExpirationRegularizationStatus::PENDING->value,
                ],
                after: [
                    'fecha_vencimiento' => $renewed->expiresAt->format('Y-m-d'),
                    'vencimiento_id' => $expirationId,
                    'nueva_version_id' => $newExpirationId,
                    'estado' => ExpirationRegularizationStatus::APPROVED->value,
                    'origen' => 'regularizacion:' . $regularizationId,
                ],
                reason: 'regularizacion:' . $regularizationId,
                occurredAt: $now,
            ));

            return [
                'status' => 'APROBADA',
                'regularization_id' => $regularizationId,
                'new_expiration_id' => $newExpirationId,
            ];
        });
    }

    /** @return array{status:string,regularization_id:int,new_expiration_id:?int} */
    public function reject(int $companyId, int $regularizationId, int $actorUserId, string $reason, DateTimeImmutable $now): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('El motivo de rechazo es obligatorio.');
        }

        return $this->unitOfWork->transactional(function () use ($companyId, $regularizationId, $actorUserId, $reason, $now): array {
            $context = $this->regularizations->findReviewContext($companyId, $regularizationId);
            if ($context === null) {
                throw new DomainException('La regularización no existe.');
            }
            if ((string) $context['estado'] !== ExpirationRegularizationStatus::PENDING->value) {
                return [
                    'status' => 'YA_REVISADA',
                    'regularization_id' => $regularizationId,
                    'new_expiration_id' => null,
                ];
            }

            $this->regularizations->reject($companyId, $regularizationId, $actorUserId, $reason, $now->format('Y-m-d H:i:s'));

            $branchId = isset($context['sucursal_id']) && $context['sucursal_id'] !== null ? (int) $context['sucursal_id'] : null;
            $this->audit->record(new AuditEntry(
                scope: $branchId !== null ? AuditScope::SUCURSAL : AuditScope::EMPRESA,
                companyId: $companyId,
                branchId: $branchId,
                action: AuditAction::VENCIMIENTO_REGULARIZACION_RECHAZADA,
                entity: 'vencimiento_regularizaciones',
                entityId: (string) $regularizationId,
                actorUserId: $actorUserId,
                actorCompanyId: $companyId,
                before: [
                    'fecha_vencimiento' => isset($context['fecha_vencimiento_actual']) ? (string) $context['fecha_vencimiento_actual'] : null,
                    'vencimiento_id' => (int) $context['vencimiento_id'],
                    'estado' => ExpirationRegularizationStatus::PENDING->value,
                ],
                after: [
                    'fecha_vencimiento' => isset($context['fecha_vencimiento_actual']) ? (string) $context['fecha_vencimiento_actual'] : null,
                    'vencimiento_id' => (int) $context['vencimiento_id'],
                    'estado' => ExpirationRegularizationStatus::REJECTED->value,
                    'origen' => 'regularizacion:' . $regularizationId,
                ],
                reason: $reason,
                occurredAt: $now,
            ));

            return [
                'status' => 'RECHAZADA',
                'regularization_id' => $regularizationId,
                'new_expiration_id' => null,
            ];
        });
    }
}
