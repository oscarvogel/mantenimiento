<?php

declare(strict_types=1);

namespace App\Application\MaintenanceCircuit;

use App\Application\Identity\ActorContext;
use App\Application\MaintenanceCircuit\Port\PreventiveOrderClosurePort;
use App\Domain\WorkOrders\OrderCostClosureInput;
use DateTimeImmutable;
use DomainException;

final class ClosePreventiveOrder
{
    private const MAX_MONEY_INTEGER_DIGITS = 12;
    private const MAX_MONEY_CENTS = 99_999_999_999_999;

    public function __construct(private readonly PreventiveOrderClosurePort $closure)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @param bool                 $registerReading When false the output reading stays
     *                                              on the order without updating the
     *                                              equipment snapshot. Used for historical
     *                                              readings imported from documents.
     *
     * @return array<string, mixed>
     */
    public function execute(ActorContext $actor, int $orderId, array $input, bool $registerReading = true): array
    {
        if ($actor->isSuperAdmin() || $actor->companyId() === null) {
            throw new DomainException('El cierre requiere una cuenta perteneciente a una empresa.');
        }
        if (! $actor->hasPermission('ordenes.cerrar')) {
            throw new DomainException('No tenés permiso para cerrar órdenes de trabajo.');
        }
        if ($orderId <= 0) {
            throw new DomainException('La orden de trabajo no es válida.');
        }

        [$performedWork, $taskResults] = $this->normalizeTaskResults($input['trabajo_realizado'] ?? null);

        $serviceDate = trim((string) ($input['fecha_servicio'] ?? ''));
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $serviceDate);
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $serviceDate) {
            throw new DomainException('La fecha del servicio no es válida.');
        }

        $laborCost = $this->nonNegativeMoney($input['costo_mano_obra'] ?? null, 'costo de mano de obra');
        $partsCost = $this->nonNegativeMoney($input['costo_repuestos'] ?? null, 'costo de repuestos');
        $otherCosts = $this->nonNegativeMoney($input['otros_costos'] ?? null, 'otros costos');
        $usesConcepts = $actor->hasPermission('costos_conceptos.ver');
        $costRows = OrderCostClosureInput::normalizeRows($input['costos'] ?? null, $usesConcepts);
        $withoutAmountReason = OrderCostClosureInput::withoutAmountReason($input['costo_sin_monto_motivo'] ?? null);
        OrderCostClosureInput::assertNotSilentlyZero(
            $usesConcepts,
            $costRows !== [],
            $this->hasAnyAmount($laborCost, $partsCost, $otherCosts),
            $withoutAmountReason,
        );

        $closure = [
            'trabajo_realizado' => $performedWork,
            'tareas'             => $taskResults,
            'fecha_servicio'     => $serviceDate,
            'km_salida'          => $this->nullableNonNegativeInteger($input['km_salida'] ?? null, 'kilometraje'),
            'horas_salida'       => $this->nullableNonNegativeDecimal($input['horas_salida'] ?? null, 'horómetro'),
            'observaciones'      => $this->nullable($input['observaciones'] ?? null),
            'costo_mano_obra'    => $laborCost,
            'costo_repuestos'    => $partsCost,
            'otros_costos'       => $otherCosts,
            'costo_total'        => $this->sumMoney($laborCost, $partsCost, $otherCosts),
            'costos'             => $costRows,
            'costo_sin_monto_motivo' => $withoutAmountReason,
            'repuestos'          => $this->normalizeParts($input['repuestos'] ?? null),
        ];

        return $this->closure->close(
            $actor->companyId(),
            $actor->hasAllCompanyBranches() ? null : $actor->branchIds(),
            $orderId,
            $closure,
            $actor->userId(),
            $registerReading,
        );
    }

    /**
     * El endpoint histórico enviaba un único texto para toda la OT. Se conserva esa
     * forma para compatibilidad, pero el flujo operativo nuevo envía un mapa por tarea.
     *
     * @return array{0:string,1:?array<int,array{resultado:string,detalle:string}>}
     */
    private function normalizeTaskResults(mixed $value): array
    {
        if (! is_array($value)) {
            $performedWork = trim((string) $value);
            if ($performedWork === '') {
                throw new DomainException('Debe indicar el resultado de las tareas antes de cerrar la orden.');
            }

            return [$performedWork, null];
        }

        if ($value === []) {
            throw new DomainException('Debe indicar el resultado de las tareas antes de cerrar la orden.');
        }

        $results = [];
        $hasPerformedTask = false;
        foreach ($value as $taskId => $row) {
            if (filter_var($taskId, FILTER_VALIDATE_INT) === false || (int) $taskId <= 0 || ! is_array($row)) {
                throw new DomainException('Se recibió un resultado de tarea inválido.');
            }

            $result = strtoupper(trim((string) ($row['resultado'] ?? '')));
            if (! in_array($result, ['REALIZADA', 'PENDIENTE', 'NO_APLICA'], true)) {
                throw new DomainException('Cada tarea debe marcarse como realizada, pendiente o no aplica.');
            }

            $detail = trim((string) ($row['detalle'] ?? ''));
            if ($result !== 'REALIZADA' && mb_strlen($detail) < 5) {
                throw new DomainException('Cada tarea debe incluir un detalle o motivo de al menos 5 caracteres.');
            }
            if (mb_strlen($detail) > 1000) {
                throw new DomainException('El detalle de una tarea no puede superar los 1000 caracteres.');
            }

            $hasPerformedTask = $hasPerformedTask || $result === 'REALIZADA';
            $results[(int) $taskId] = ['resultado' => $result, 'detalle' => $detail];
        }

        if (! $hasPerformedTask) {
            throw new DomainException('Para finalizar la OT debe existir al menos una tarea realizada.');
        }

        return ['Cierre registrado tarea por tarea.', $results];
    }

    private function nullableNonNegativeInteger(mixed $value, string $label): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
            throw new DomainException("El {$label} de salida debe ser un entero no negativo.");
        }

        return (int) $value;
    }

    private function nullableNonNegativeDecimal(mixed $value, string $label): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $value = str_replace(',', '.', trim((string) $value));
        if (! preg_match('/^\d+(?:\.\d)?$/', $value)) {
            throw new DomainException("El {$label} de salida debe ser no negativo y tener como máximo un decimal.");
        }

        return number_format((float) $value, 1, '.', '');
    }

    private function nonNegativeMoney(mixed $value, string $label): string
    {
        if ($value === null || trim((string) $value) === '') {
            return '0.00';
        }

        $normalized = str_replace(',', '.', trim((string) $value));
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized)) {
            throw new DomainException("El {$label} debe ser un importe no negativo con hasta dos decimales.");
        }

        [$integer, $decimal] = array_pad(explode('.', $normalized, 2), 2, '');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        if (strlen($integer) > self::MAX_MONEY_INTEGER_DIGITS) {
            throw new DomainException("El {$label} supera el importe máximo permitido.");
        }

        return $integer . '.' . str_pad($decimal, 2, '0');
    }

    private function sumMoney(string ...$values): string
    {
        $totalCents = 0;
        foreach ($values as $value) {
            [$integer, $decimal] = explode('.', $value, 2);
            $totalCents += ((int) $integer * 100) + (int) $decimal;
        }

        if ($totalCents > self::MAX_MONEY_CENTS) {
            throw new DomainException('El costo total supera el importe máximo permitido.');
        }

        return intdiv($totalCents, 100) . '.' . str_pad((string) ($totalCents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function hasAnyAmount(string ...$amounts): bool
    {
        foreach ($amounts as $amount) {
            if ($amount !== '0.00') {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string,mixed>> */
    private function normalizeParts(mixed $value): array
    {
        if ($value === null || $value === '') return [];
        if (! is_array($value)) throw new DomainException('El detalle de repuestos no es válido.');
        $parts = [];
        foreach ($value as $row) {
            if (! is_array($row)) throw new DomainException('El detalle de un repuesto no es válido.');
            $description = trim((string) ($row['descripcion'] ?? ''));
            if ($description === '') continue;
            if (mb_strlen($description) > 255) throw new DomainException('La descripción de un repuesto es demasiado extensa.');
            $quantity = str_replace(',', '.', trim((string) ($row['cantidad'] ?? '1')));
            $unitPrice = str_replace(',', '.', trim((string) ($row['precio_unitario'] ?? '0')));
            if (! preg_match('/^\d+(?:\.\d{1,3})?$/', $quantity) || (float) $quantity <= 0) throw new DomainException('La cantidad de un repuesto no es válida.');
            $parts[] = [
                'codigo' => $this->nullable($row['codigo'] ?? null),
                'descripcion' => $description,
                'marca' => $this->nullable($row['marca'] ?? null),
                'numero_serie_lote' => $this->nullable($row['numero_serie_lote'] ?? null),
                'cantidad' => $quantity,
                'precio_unitario' => $this->nonNegativeMoney($unitPrice, 'precio unitario del repuesto'),
                'proveedor_id' => $this->nullablePositiveInteger($row['proveedor_id'] ?? null),
                'comprobante' => $this->nullable($row['comprobante'] ?? null),
                'fecha_colocacion' => $this->nullableDate($row['fecha_colocacion'] ?? null),
                'garantia_fecha' => $this->nullableDate($row['garantia_fecha'] ?? null),
                'garantia_km' => $this->nullableNonNegativeInteger($row['garantia_km'] ?? null, 'kilómetros de garantía'),
                'garantia_horas' => $this->nullableNonNegativeDecimal($row['garantia_horas'] ?? null, 'horas de garantía'),
                'observaciones' => $this->nullable($row['observaciones'] ?? null),
            ];
        }
        return $parts;
    }

    private function nullablePositiveInteger(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') return null;
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value <= 0) throw new DomainException('El proveedor indicado no es válido.');
        return (int) $value;
    }

    private function nullableDate(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) throw new DomainException('La fecha de garantía no es válida.');
        return $value;
    }
}
