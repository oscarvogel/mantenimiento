<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Confirmation;

use App\Application\Assets\Port\EquipmentRepository;
use App\Application\Identity\ActorContext;
use App\Application\MaintenanceCircuit\RegisterReadingAndReevaluate;
use App\Application\Measurement\Port\Clock;
use App\Application\Measurement\RegisterReadingCommand;
use App\Application\Measurement\RegisterReadingResult;
use App\Domain\Assets\Equipment;
use App\Domain\Measurement\EquipmentReading;
use App\Domain\Measurement\UsageMeasurement;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Primera capacidad de escritura del agente (LEC-01).
 *
 * La vista previa bloquea el equipo y valida con las reglas del dominio sin
 * persistir nada. La confirmación ejecuta el mismo caso de uso que la ficha y
 * la carga rápida. La sucursal siempre la determina el servidor.
 */
final class RegisterReadingCapability implements ConfirmableCapability
{
    public const NAME = 'registrar_lectura';
    public const VERSION = '1';
    public const PERMISSION = 'lecturas.cargar';

    private const ORIGIN_PREFIX = 'AGENTE:';
    private const MODEL_KEYS = ['equipment_id', 'kilometers', 'hours', 'date'];
    private const CANONICAL_KEYS = ['equipment_id', 'recorded_at', 'kilometers', 'hours'];

    public function __construct(
        private readonly EquipmentRepository $equipment,
        private readonly RegisterReadingAndReevaluate $registerReading,
        private readonly Clock $clock,
    ) {
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function permission(): string
    {
        return self::PERMISSION;
    }

    /**
     * Resuelve los argumentos que entrega el modelo (con `date` opcional) a
     * argumentos canónicos con la fecha y hora exactas que se persisten en la
     * propuesta. Para un día anterior se usan las 12:00; para hoy, la hora
     * actual. La zona horaria es la del reloj de la aplicación.
     *
     * @param array<string, mixed> $arguments
     * @return array{equipment_id:int,recorded_at:string,kilometers?:int,hours?:string}
     */
    public function resolveArguments(array $arguments): array
    {
        $data = $this->validateModelArguments($arguments);
        $now = $this->clock->now();
        $timezone = $this->timezoneOf($now);
        $now = $now->setTimezone($timezone);
        $today = $now->format('Y-m-d');
        $date = $data['date'] ?? null;

        if ($date === null || $date === $today) {
            $recordedAt = $now;
        } elseif ($date > $today) {
            throw new ConfirmationError('La fecha de lectura no puede estar en el futuro.', 422);
        } else {
            $recordedAt = $this->parseExact($date . ' 12:00:00', $timezone);
            if ($recordedAt === null) {
                throw new ConfirmationError('La fecha de lectura no es válida.', 422);
            }
        }

        $canonical = [
            'equipment_id' => $data['equipment_id'],
            'recorded_at' => $recordedAt->format('Y-m-d H:i:s'),
        ];
        if ($data['kilometers'] !== null) {
            $canonical['kilometers'] = $data['kilometers'];
        }
        if ($data['hours'] !== null) {
            $canonical['hours'] = $data['hours'];
        }

        return $canonical;
    }

    /** @param array<string, mixed> $arguments */
    public function preview(ActorContext $actor, int $branchId, array $arguments): array
    {
        $companyId = $this->authorizeActor($actor, $branchId);
        $data = $this->canonicalArguments($arguments);
        $equipment = $this->lockedEquipment($actor, $companyId, $branchId, $data['equipment_id']);
        $measurement = UsageMeasurement::from($data['kilometers'], $data['hours']);

        $currentKilometers = $equipment->currentKilometers();
        $currentHoursTenths = $equipment->currentHoursTenths();
        $this->assertNoRegression($measurement, $currentKilometers, $currentHoursTenths);

        try {
            // Valida estado del equipo y tipo con las reglas puras del dominio.
            // La entidad vive solo en memoria: la vista previa no persiste nada.
            $equipment->recordUsage($measurement, false, null);
        } catch (DomainException $exception) {
            throw new ConfirmationError($exception->getMessage(), 422);
        }

        $salto = $equipment->saltoDescartado();
        $warnings = [];
        if ($salto !== null && $salto->esImplausible()) {
            $warnings[] = 'La diferencia de kilometraje parece un error de carga: '
                . $salto->descripcion()
                . ' La lectura se guarda, pero el odómetro del equipo no se actualiza.';
        }

        $equipmentLabel = $equipment->code()
            . ($equipment->plate() === null ? '' : ' (' . $equipment->plate() . ')');
        $items = [
            ['label' => 'Equipo', 'value' => $equipmentLabel],
        ];

        if ($measurement->hasKilometers()) {
            $items[] = [
                'label' => 'Lectura actual (km)',
                'value' => $currentKilometers === null
                    ? 'Sin lectura previa'
                    : $this->formatKilometers($currentKilometers),
            ];
            $items[] = [
                'label' => 'Lectura nueva (km)',
                'value' => $this->formatKilometers((int) $measurement->kilometers()),
            ];
            $items[] = [
                'label' => 'Diferencia (km)',
                'value' => $currentKilometers === null
                    ? 'Primera lectura registrada'
                    : $this->signedKilometers((int) $measurement->kilometers() - $currentKilometers),
            ];
        }

        if ($measurement->hasHours()) {
            $hoursTenths = (int) $measurement->hoursTenths();
            $items[] = [
                'label' => 'Lectura actual (horas)',
                'value' => $currentHoursTenths === null
                    ? 'Sin lectura previa'
                    : $this->formatHoursTenths($currentHoursTenths),
            ];
            $items[] = [
                'label' => 'Lectura nueva (horas)',
                'value' => $this->formatHoursTenths($hoursTenths),
            ];
            $items[] = [
                'label' => 'Diferencia (horas)',
                'value' => $currentHoursTenths === null
                    ? 'Primera lectura registrada'
                    : $this->signedHoursTenths($hoursTenths - $currentHoursTenths),
            ];
        }

        $items[] = [
            'label' => 'Fecha',
            'value' => $data['recorded_at']->format('d/m/Y H:i'),
        ];
        foreach ($warnings as $warning) {
            $items[] = ['label' => 'Advertencia', 'value' => $warning];
        }

        return [
            'title' => 'Registrar lectura',
            'summary' => 'Registrar ' . $this->formatMeasurement($measurement)
                . ' para ' . $equipmentLabel . ' el ' . $data['recorded_at']->format('d/m/Y H:i') . '.',
            'items' => $items,
        ];
    }

    /** @param array<string, mixed> $arguments */
    public function execute(ActorContext $actor, int $branchId, array $arguments, string $idempotencyKey): array
    {
        if (trim($idempotencyKey) === '') {
            throw ConfirmationError::invalid();
        }

        $this->authorizeActor($actor, $branchId);
        // Revalida esquema, sucursal, bloqueo y reglas de dominio en la misma
        // transacción de la confirmación. No persiste en la vista previa.
        $this->preview($actor, $branchId, $arguments);
        $data = $this->canonicalArguments($arguments);

        $command = new RegisterReadingCommand(
            equipmentId: $data['equipment_id'],
            recordedAt: $data['recorded_at'],
            kilometers: $data['kilometers'],
            hours: $data['hours'],
            origin: EquipmentReading::MANUAL,
            originReference: $this->originReference($idempotencyKey),
        );

        $outcome = $this->registerReading->execute($actor, $command);
        $reading = $outcome['reading'];
        $preventive = $outcome['preventive'];

        return [
            'summary' => $this->resultSummary($data, $reading, $preventive),
            'reading_id' => $reading->readingId,
            'equipment_id' => $reading->equipmentId,
            'current_kilometers' => $reading->currentKilometers,
            'current_hours' => $reading->currentHours,
            'overdue_plans' => (int) $preventive['overdue'],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{equipment_id:int,recorded_at:DateTimeImmutable,kilometers:?int,hours:?string}
     */
    private function canonicalArguments(array $arguments): array
    {
        if (array_diff_key($arguments, array_flip(self::CANONICAL_KEYS)) !== []) {
            throw new ConfirmationError('La lectura contiene campos no permitidos.', 422);
        }

        $equipmentId = $this->positiveInteger(
            $arguments['equipment_id'] ?? null,
            'El equipo indicado no es válido.',
        );
        $recordedAtRaw = $arguments['recorded_at'] ?? null;
        if (! is_string($recordedAtRaw)) {
            throw new ConfirmationError('La fecha y hora de la lectura no es válida.', 422);
        }
        $now = $this->clock->now();
        $timezone = $this->timezoneOf($now);
        $recordedAt = $this->parseExact($recordedAtRaw, $timezone);
        if ($recordedAt === null) {
            throw new ConfirmationError('La fecha y hora de la lectura no es válida.', 422);
        }
        if ($recordedAt > $now->setTimezone($timezone)) {
            throw new ConfirmationError('La fecha de lectura no puede estar en el futuro.', 422);
        }

        [$kilometers, $hours] = $this->measurementValues($arguments);
        if ($kilometers === null && $hours === null) {
            throw new ConfirmationError('Indicá kilometraje u horas para registrar la lectura.', 422);
        }

        return [
            'equipment_id' => $equipmentId,
            'recorded_at' => $recordedAt,
            'kilometers' => $kilometers,
            'hours' => $hours,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{equipment_id:int,kilometers:?int,hours:?string,date:?string}
     */
    private function validateModelArguments(array $arguments): array
    {
        if (array_diff_key($arguments, array_flip(self::MODEL_KEYS)) !== []) {
            throw new ConfirmationError('La lectura contiene campos no permitidos.', 422);
        }

        $equipmentId = $this->positiveInteger(
            $arguments['equipment_id'] ?? null,
            'El equipo indicado no es válido.',
        );
        [$kilometers, $hours] = $this->measurementValues($arguments);
        if ($kilometers === null && $hours === null) {
            throw new ConfirmationError('Indicá kilometraje u horas para registrar la lectura.', 422);
        }

        $date = null;
        if (array_key_exists('date', $arguments) && $arguments['date'] !== null) {
            if (! is_string($arguments['date']) || ! $this->validDate($arguments['date'])) {
                throw new ConfirmationError('La fecha de lectura debe tener formato YYYY-MM-DD y ser válida.', 422);
            }
            $date = $arguments['date'];
        }

        return [
            'equipment_id' => $equipmentId,
            'kilometers' => $kilometers,
            'hours' => $hours,
            'date' => $date,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{0:?int,1:?string}
     */
    private function measurementValues(array $arguments): array
    {
        $kilometers = null;
        if (array_key_exists('kilometers', $arguments) && $arguments['kilometers'] !== null) {
            if (! is_int($arguments['kilometers']) || $arguments['kilometers'] < 0) {
                throw new ConfirmationError(
                    'El kilometraje debe ser un número entero mayor o igual a cero.',
                    422,
                );
            }
            $kilometers = $arguments['kilometers'];
        }

        $hours = null;
        if (array_key_exists('hours', $arguments) && $arguments['hours'] !== null) {
            if (! is_string($arguments['hours']) || trim($arguments['hours']) === '') {
                throw new ConfirmationError(
                    'El horómetro debe ser un número positivo con un decimal como máximo.',
                    422,
                );
            }
            try {
                $hoursTenths = UsageMeasurement::parseHours($arguments['hours']);
            } catch (DomainException $exception) {
                throw new ConfirmationError($exception->getMessage(), 422);
            }
            if ($hoursTenths !== null) {
                $hours = intdiv($hoursTenths, 10) . '.' . ($hoursTenths % 10);
            }
        }

        return [$kilometers, $hours];
    }

    private function authorizeActor(ActorContext $actor, int $branchId): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission(self::PERMISSION)
            || $branchId <= 0 || ! $actor->canAccessBranch($companyId, $branchId)) {
            throw ConfirmationError::denied();
        }

        return $companyId;
    }

    private function lockedEquipment(
        ActorContext $actor,
        int $companyId,
        int $branchId,
        int $equipmentId,
    ): Equipment {
        $equipment = $this->equipment->findForUpdate($equipmentId, $companyId);
        if ($equipment === null || ! $actor->canAccessBranch($companyId, $equipment->branchId())) {
            throw ConfirmationError::unavailable();
        }
        if ($equipment->branchId() !== $branchId) {
            throw ConfirmationError::stale();
        }

        return $equipment;
    }

    private function assertNoRegression(
        UsageMeasurement $measurement,
        ?int $currentKilometers,
        ?int $currentHoursTenths,
    ): void {
        $kilometersRegress = $measurement->kilometers() !== null
            && $currentKilometers !== null
            && $measurement->kilometers() < $currentKilometers;
        $hoursRegress = $measurement->hoursTenths() !== null
            && $currentHoursTenths !== null
            && $measurement->hoursTenths() < $currentHoursTenths;
        if ($kilometersRegress || $hoursRegress) {
            throw new ConfirmationError(
                'El valor no puede ser menor que la lectura actual del equipo. Usá la corrección formal en pantalla.',
                422,
            );
        }
    }

    /**
     * @param array{equipment_id:int,recorded_at:DateTimeImmutable,kilometers:?int,hours:?string} $data
     * @param array{evaluated:int,overdue:int,notices:list<int>,resolved:list<int>} $preventive
     */
    private function resultSummary(array $data, RegisterReadingResult $reading, array $preventive): string
    {
        $measurement = UsageMeasurement::from($data['kilometers'], $data['hours']);
        $summary = 'Lectura registrada: ' . $this->formatMeasurement($measurement) . '.';

        if ($data['kilometers'] !== null) {
            $kilometersApplied = $reading->currentKilometers === $data['kilometers'];
            if (! $kilometersApplied) {
                $summary .= ' La diferencia de kilometraje parece un error de carga: el odómetro del equipo no se actualizó.';
            } elseif ($reading->currentKilometers !== null) {
                $summary .= ' El odómetro del equipo quedó en ' . $this->formatKilometers($reading->currentKilometers) . '.';
            }
        }

        if ($data['hours'] !== null) {
            $hoursTenths = UsageMeasurement::parseHours($reading->currentHours);
            if ($hoursTenths !== null) {
                $summary .= ' El horómetro del equipo quedó en ' . $this->formatHoursTenths($hoursTenths) . '.';
            }
        }

        $overdue = (int) $preventive['overdue'];
        if ($overdue > 0) {
            $summary .= $overdue === 1
                ? ' Quedó 1 plan vencido.'
                : ' Quedaron ' . $overdue . ' planes vencidos.';
        } elseif ((int) ($preventive['evaluated'] ?? 0) > 0) {
            $summary .= ' No quedaron planes vencidos.';
        }

        return $summary;
    }

    private function originReference(string $idempotencyKey): string
    {
        return mb_substr(self::ORIGIN_PREFIX . $idempotencyKey, 0, 100);
    }

    private function positiveInteger(mixed $value, string $message): int
    {
        if (! is_int($value) || $value <= 0) {
            throw new ConfirmationError($message, 422);
        }

        return $value;
    }

    private function validDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches) === 1
            && checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function parseExact(string $value, DateTimeZone $timezone): ?DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $parsed->format('Y-m-d H:i:s') === $value ? $parsed : null;
    }

    private function timezoneOf(DateTimeImmutable $now): DateTimeZone
    {
        $timezone = $now->getTimezone();

        return $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone('UTC');
    }

    private function formatMeasurement(UsageMeasurement $measurement): string
    {
        $parts = [];
        if ($measurement->hasKilometers()) {
            $parts[] = $this->formatKilometers((int) $measurement->kilometers());
        }
        if ($measurement->hasHours()) {
            $parts[] = $this->formatHoursTenths((int) $measurement->hoursTenths());
        }

        return implode(' y ', $parts);
    }

    private function formatKilometers(int $kilometers): string
    {
        return number_format($kilometers, 0, ',', '.') . ' km';
    }

    private function signedKilometers(int $difference): string
    {
        if ($difference === 0) {
            return '0 km';
        }
        $sign = $difference > 0 ? '+' : '-';

        return $sign . number_format(abs($difference), 0, ',', '.') . ' km';
    }

    private function formatHoursTenths(int $tenths): string
    {
        $absolute = abs($tenths);
        $whole = number_format(intdiv($absolute, 10), 0, ',', '.');

        return ($tenths < 0 ? '-' : '') . $whole . ',' . ($absolute % 10) . ' h';
    }

    private function signedHoursTenths(int $difference): string
    {
        if ($difference === 0) {
            return '0,0 h';
        }
        $sign = $difference > 0 ? '+' : '-';

        return $sign . $this->formatHoursTenths(abs($difference));
    }
}
