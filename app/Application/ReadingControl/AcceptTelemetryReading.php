<?php

declare(strict_types=1);

namespace App\Application\ReadingControl;

use App\Application\Identity\ActorContext;
use App\Application\MaintenanceCircuit\RegisterReadingAndReevaluate;
use App\Application\Measurement\RegisterReadingCommand;
use App\Application\Measurement\RegisterReadingResult;
use App\Application\ReadingControl\Port\TelemetryReadingLookup;
use App\Domain\Measurement\EquipmentReading;
use App\Domain\Measurement\TelemetryReadingPolicy;
use DomainException;

/**
 * Acepta manualmente el kilometraje de la última instantánea de telemetría de
 * un equipo como una lectura nueva.
 *
 * El cliente solo indica el equipo. El servidor resuelve la telemetría, valida
 * la regla de dominio y coordina lectura + odómetro + reevaluación preventiva
 * en una única transacción. Nunca se ejecuta automáticamente.
 */
final readonly class AcceptTelemetryReading
{
    public const PERMISSION = 'lecturas.cargar';

    public function __construct(
        private TelemetryReadingLookup $telemetry,
        private RegisterReadingAndReevaluate $registerAndReevaluate,
        private TelemetryReadingPolicy $policy = new TelemetryReadingPolicy(),
    ) {
    }

    public function execute(ActorContext $actor, int $equipmentId): RegisterReadingResult
    {
        if ($actor->isSuperAdmin() || $actor->companyId() === null) {
            throw new DomainException('La operación requiere un actor perteneciente a una empresa.');
        }

        if (! $actor->hasPermission(self::PERMISSION)) {
            throw new DomainException('No tenés permiso para aceptar lecturas.');
        }

        if ($equipmentId <= 0) {
            throw new DomainException('El equipo indicado no es válido.');
        }

        $companyId = $actor->companyId();
        $target = $this->telemetry->target($companyId, $equipmentId);
        if ($target === null) {
            throw new DomainException('El equipo no existe, no pertenece a esta empresa o no está activo.');
        }

        if (! $actor->canAccessBranch($companyId, $target->branchId)) {
            throw new DomainException('No tenés acceso a la sucursal de este equipo.');
        }

        $snapshot = $target->snapshot;
        if ($snapshot === null) {
            throw new DomainException('El equipo no tiene datos de telemetría disponibles.');
        }

        $assessment = $this->policy->evaluate(
            $target->currentKm,
            $target->lastReadingAt,
            $snapshot->kilometers,
            $snapshot->observedAt,
            $snapshot->absent,
        );

        if (! $assessment->canAccept()) {
            throw new DomainException($assessment->message ?? 'La telemetría no se puede aceptar.');
        }

        $observedAt = $snapshot->observedAt;
        if ($observedAt === null) {
            throw new DomainException('La telemetría no informa fecha de observación.');
        }

        $provider = $snapshot->provider ?? 'telemetria';
        $unit = $snapshot->externalUnitId ?? (string) $equipmentId;
        $reference = mb_substr(
            sprintf('TELEMETRIA:%s#%s@%s', $provider, $unit, $observedAt->format('Y-m-d H:i:s')),
            0,
            100,
        );
        $notes = sprintf(
            'Lectura aceptada manualmente desde telemetría %s (%s), observada el %s.',
            $provider,
            $unit,
            $observedAt->format('Y-m-d H:i:s'),
        );

        $result = $this->registerAndReevaluate->execute($actor, new RegisterReadingCommand(
            $equipmentId,
            $observedAt,
            $snapshot->kilometers,
            null,
            EquipmentReading::TELEMETRY,
            $reference,
            null,
            $notes,
        ));

        return $result['reading'];
    }
}
