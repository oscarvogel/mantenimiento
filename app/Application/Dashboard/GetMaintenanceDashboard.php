<?php

declare(strict_types=1);

namespace App\Application\Dashboard;

use App\Application\Dashboard\Port\DashboardDuePlans;
use App\Application\Dashboard\Port\DashboardFinancialSummary;
use App\Application\Dashboard\Port\DashboardLatestReadings;
use App\Application\Dashboard\Port\DashboardOverview;
use App\Application\Dashboard\Port\DashboardClock;
use App\Application\Dashboard\Port\DashboardOpenOrderStates;
use App\Application\Identity\ActorContext;
use App\Application\PreventiveMaintenance\ResumenProximoPlan;
use App\Domain\Measurement\ReadingAttentionPolicy;
use App\Domain\PreventiveMaintenance\CriterioPlan;
use App\Domain\PreventiveMaintenance\EstadoPlan;
use DateTimeImmutable;
use DomainException;
use Throwable;

final class GetMaintenanceDashboard
{
    private const STALE_READING_DAYS = 7;

    public function __construct(
        private readonly DashboardOverview $overview,
        private readonly DashboardDuePlans $duePlans,
        private readonly DashboardFinancialSummary $financialSummary,
        private readonly DashboardClock $clock,
        private readonly DashboardOpenOrderStates $openOrderStates,
        private readonly DashboardLatestReadings $latestReadings,
    ) {
    }

    /** @return array<string, mixed> */
    public function execute(ActorContext $actor): array
    {
        if ($actor->isSuperAdmin() || $actor->companyId() === null) {
            throw new DomainException('El tablero operativo requiere una cuenta perteneciente a una empresa.');
        }

        $overview = $this->overview->fetch($actor);
        $financial = $actor->hasPermission('ordenes.ver')
            ? $this->financialSummary->fetch($actor, $this->clock->today())
            : $this->emptyFinancialSummary();
        $equipment = $actor->hasPermission('equipos.ver') ? $overview['equipments'] : [];
        $orders = $actor->hasPermission('ordenes.ver') ? $overview['orders'] : [];
        $latestReadings = $actor->hasPermission('lecturas.ver') || $actor->hasPermission('lecturas.cargar')
            ? $this->latestReadings->byEquipment($actor)
            : [];
        $evaluations = $actor->hasPermission('planes.ver')
            ? $this->duePlans->fetch($actor, $actor->companyId())
            : [];

        $planRows = [];
        foreach ($overview['plans'] as $row) {
            $planRows[(int) $row['id']] = $row;
        }

        $branchNames = [];
        foreach ($overview['branches'] as $branch) {
            $branchNames[(int) $branch['id']] = (string) $branch['nombre'];
        }

        $statusCounts = array_fill_keys(array_column(EstadoPlan::cases(), 'value'), 0);
        $maintenance = [];
        $equipmentIdsWithPlans = [];
        foreach ($evaluations as $result) {
            $plan = $result['plan'];
            $evaluation = $result['evaluation'];
            $state = $evaluation->estado()->value;
            $statusCounts[$state]++;
            $equipmentIdsWithPlans[$plan->equipoId()] = true;
            $row = $planRows[(int) $plan->id()] ?? null;
            if ($row === null) {
                continue;
            }
            $maintenance[] = [
                'planId' => (int) $plan->id(),
                'equipmentId' => $plan->equipoId(),
                'equipmentCode' => (string) $row['equipo_codigo'],
                'serviceName' => (string) $row['servicio_nombre'],
                'branchName' => (string) ($row['sucursal_nombre'] ?? $branchNames[(int) $row['sucursal_id']] ?? ''),
                'status' => $state,
                'statusLabel' => $this->statusLabel($evaluation->estado()),
                'remaining' => $this->remainingText($row, $evaluation->criteriosDisparadores()),
                'priority' => $plan->prioridad(),
            ];
        }
        usort($maintenance, static fn (array $left, array $right): int => [
            'VENCIDO' => 0, 'PROXIMO' => 1, 'SIN_DATOS' => 2, 'AL_DIA' => 3,
        ][$left['status']] <=> [
            'VENCIDO' => 0, 'PROXIMO' => 1, 'SIN_DATOS' => 2, 'AL_DIA' => 3,
        ][$right['status']]);

        $activeEquipment = count(array_filter($equipment, static fn (array $item): bool => $item['estado'] === 'ACTIVO'));
        $equipmentWithoutPlans = count(array_filter(
            $equipment,
            static fn (array $item): bool => $item['estado'] === 'ACTIVO'
                && ! isset($equipmentIdsWithPlans[(int) $item['id']]),
        ));
        $openOrders = count(array_filter($orders, static fn (array $item): bool => ! in_array($item['estado'], ['FINALIZADA', 'CANCELADA'], true)));
        $openCorrectiveOrders = count(array_filter($orders, static fn (array $item): bool => ($item['origen'] ?? '') === 'CORRECTIVO'
            && ! in_array($item['estado'], ['FINALIZADA', 'CANCELADA'], true)));

        $readingControl = $this->readingControl($equipment, $latestReadings, $branchNames);
        $preventiveTotal = $statusCounts[EstadoPlan::AL_DIA->value]
            + $statusCounts[EstadoPlan::PROXIMO->value]
            + $statusCounts[EstadoPlan::VENCIDO->value];
        $preventiveCompliance = $preventiveTotal > 0
            ? (int) round(($statusCounts[EstadoPlan::AL_DIA->value] / $preventiveTotal) * 100)
            : null;
        $charts = [
            'preventiveByState' => $actor->hasPermission('planes.ver')
                ? $this->preventiveChart($statusCounts)
                : [],
            'openOrdersByState' => $actor->hasPermission('ordenes.ver')
                ? $this->openOrdersChart($this->openOrderStates->fetch($actor))
                : [],
        ];

        return [
            'company' => $overview['company'],
            'branches' => $overview['branches'],
            'metrics' => [
                'equipmentTotal' => count($equipment),
                'equipmentActive' => $activeEquipment,
                'equipmentWithoutPlans' => $equipmentWithoutPlans,
                'plansConfigured' => count($planRows),
                'maintenanceDueSoon' => $statusCounts[EstadoPlan::PROXIMO->value],
                'maintenanceOverdue' => $statusCounts[EstadoPlan::VENCIDO->value],
                'maintenanceMissingData' => $statusCounts[EstadoPlan::SIN_DATOS->value],
                'maintenanceScheduled' => $statusCounts[EstadoPlan::AL_DIA->value],
                'preventiveCompliance' => $preventiveCompliance,
                'openOrders' => $openOrders,
                'openCorrectiveOrders' => $openCorrectiveOrders,
                'equipmentWithReadingControl' => $readingControl['trackedActive'],
                'equipmentWithoutReading' => $readingControl['withoutReading'],
                'equipmentWithStaleReading' => $readingControl['staleReading'],
                'staleReadingDays' => self::STALE_READING_DAYS,
            ],
            'readingAttention' => $readingControl['attention'],
            'upcomingMaintenance' => array_slice($maintenance, 0, 8),
            'charts' => $charts,
            'financial' => $financial,
        ];
    }

    /** @param array<string,int> $statusCounts @return list<array{status:string,label:string,count:int}> */
    private function preventiveChart(array $statusCounts): array
    {
        $labels = [
            EstadoPlan::AL_DIA->value => 'Al día',
            EstadoPlan::PROXIMO->value => 'Próximos',
            EstadoPlan::VENCIDO->value => 'Vencidos',
            EstadoPlan::SIN_DATOS->value => 'Sin datos',
        ];
        $chart = [];
        foreach ([EstadoPlan::AL_DIA, EstadoPlan::PROXIMO, EstadoPlan::VENCIDO, EstadoPlan::SIN_DATOS] as $state) {
            $chart[] = [
                'status' => $state->value,
                'label' => $labels[$state->value],
                'count' => $statusCounts[$state->value] ?? 0,
            ];
        }

        return $chart;
    }

    /** @param array<string,int> $states @return list<array{status:string,label:string,count:int}> */
    private function openOrdersChart(array $states): array
    {
        $labels = [
            'BORRADOR' => 'Borrador',
            'EMITIDA' => 'Emitida',
            'EN_PROCESO' => 'En proceso',
            'EN_ESPERA_REPUESTOS' => 'En espera de repuestos',
            'ESPERA_REPUESTOS' => 'En espera de repuestos',
        ];

        $chart = [];
        foreach ($states as $status => $count) {
            $status = (string) $status;
            if ($status === '' || (int) $count <= 0) {
                continue;
            }
            $chart[] = [
                'status' => $status,
                'label' => $labels[$status] ?? ucfirst(strtolower(str_replace('_', ' ', $status))),
                'count' => (int) $count,
            ];
        }

        return $chart;
    }

    /** @return array<string,mixed> */
    private function emptyFinancialSummary(): array
    {
        return [
            'period' => $this->clock->today()->format('Y-m'),
            'periodLabel' => '',
            'currentMonthArs' => 0.0,
            'previousMonthArs' => 0.0,
            'variationPercentage' => null,
            'preventiveArs' => 0.0,
            'correctiveArs' => 0.0,
            'averagePerEquipmentArs' => 0.0,
            'equipmentWithCost' => 0,
            'missingExchangeRateCount' => 0,
            'history' => [],
            'topEquipment' => [],
        ];
    }

    /**
     * @param list<array<string,mixed>> $equipment
     * @param array<int,array{km:?string,horas:?string}> $latestReadings
     * @param array<int,string> $branchNames
     * @return array{trackedActive:int,withoutReading:int,staleReading:int,attention:list<array<string,mixed>>}
     */
    private function readingControl(array $equipment, array $latestReadings, array $branchNames): array
    {
        $today = $this->clock->today();
        $policy = new ReadingAttentionPolicy();
        $trackedActive = 0;
        $withoutReading = 0;
        $staleReading = 0;
        $attention = [];

        foreach ($equipment as $item) {
            if (($item['estado'] ?? '') !== 'ACTIVO') {
                continue;
            }
            $equipmentId = (int) ($item['id'] ?? 0);
            if ($equipmentId <= 0) {
                continue;
            }

            $tracksKm = (int) ($item['controla_km'] ?? 0) === 1;
            $tracksHours = (int) ($item['controla_horas'] ?? 0) === 1;
            if (! $tracksKm && ! $tracksHours) {
                // El tipo no controla ninguna dimensión: no entra al control
                // de lecturas ni incide en la cobertura de flota.
                continue;
            }
            $trackedActive++;

            $latest = $latestReadings[$equipmentId] ?? ['km' => null, 'horas' => null];
            $result = $policy->evaluate(
                $tracksKm,
                $tracksHours,
                $this->dateOrNull($latest['km'] ?? null),
                $this->dateOrNull($latest['horas'] ?? null),
                $today,
                self::STALE_READING_DAYS,
            );
            if ($result === null) {
                continue;
            }

            if ($result->status === 'SIN_LECTURA') {
                $withoutReading++;
            } else {
                $staleReading++;
            }

            $equipmentLabel = (string) ($item['codigo'] ?? $item['patente'] ?? ('Equipo #' . $equipmentId));
            $branchId = (int) ($item['sucursal_id'] ?? 0);
            $branchName = (string) ($item['sucursal_nombre'] ?? ($branchId > 0 ? ($branchNames[$branchId] ?? '') : ''));
            $attention[] = [
                'equipmentId' => $equipmentId,
                'equipment' => $equipmentLabel,
                'branchName' => $branchName,
                'status' => $result->status,
                'statusLabel' => $result->statusLabel(),
                'lastReadingDate' => $result->lastReadingDateString(),
                'daysSinceReading' => $result->daysSinceReading,
                'detail' => $result->detail(),
            ];
        }

        usort($attention, static function (array $left, array $right): int {
            $leftDays = $left['daysSinceReading'] ?? PHP_INT_MAX;
            $rightDays = $right['daysSinceReading'] ?? PHP_INT_MAX;

            return $rightDays <=> $leftDays;
        });

        return [
            'trackedActive' => $trackedActive,
            'withoutReading' => $withoutReading,
            'staleReading' => $staleReading,
            'attention' => array_slice($attention, 0, 8),
        ];
    }

    private function dateOrNull(?string $value): ?DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<string> $criteria */
    private function remainingText(array $row, array $criteria): string
    {
        $criterion = $criteria[0] ?? null;
        if (($criterion === CriterioPlan::KILOMETRAJE->value || $criterion === null)
            && $row['proximo_km'] !== null && $row['km_actual'] !== null) {
            return ResumenProximoPlan::diferencia((float) $row['proximo_km'] - (float) $row['km_actual'], 'km');
        }
        if (($criterion === CriterioPlan::HOROMETRO->value || $criterion === null)
            && $row['proximas_horas'] !== null && $row['horas_actuales'] !== null) {
            return ResumenProximoPlan::diferencia((float) $row['proximas_horas'] - (float) $row['horas_actuales'], 'h');
        }
        if ($row['proxima_fecha'] !== null) {
            $today = $this->clock->today();
            $target = new DateTimeImmutable((string) $row['proxima_fecha']);

            return ResumenProximoPlan::dias((int) $today->diff($target)->format('%r%a'));
        }

        return 'Sin datos suficientes';
    }

    private function statusLabel(EstadoPlan $status): string
    {
        return match ($status) {
            EstadoPlan::AL_DIA => 'Al día',
            EstadoPlan::PROXIMO => 'Próximo',
            EstadoPlan::VENCIDO => 'Vencido',
            EstadoPlan::SIN_DATOS => 'Sin datos',
        };
    }
}
