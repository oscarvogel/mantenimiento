<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\ClosedTripResultReadModel;
use App\Domain\Trips\DriverLiquidationPercentage;
use App\Domain\Trips\TripCompanyResult;
use App\Domain\Trips\TripDistance;
use App\Domain\Trips\TripKpis;
use DomainException;

/**
 * Resultado consolidado de los viajes operativos cerrados en un período.
 *
 * El universo son los viajes FINALIZADOS cuya fecha de cierre cae en el rango.
 * La regla de facturación, costo y margen es TripCompanyResult: la misma que
 * usa la ficha del viaje. Un viaje con datos estructurales incompletos se
 * informa como sin resultado; nunca se completa con cero.
 */
final class GetClosedTripResults
{
    private const PER_PAGE = 25;

    private const QUALITY_LABELS = [
        'COMPLETO' => 'Completo',
        'COMBUSTIBLE_SIN_PRECIO' => 'Combustible sin precio',
        'SIN_TRAMOS' => 'Sin tramos',
        'SIN_FACTURACION' => 'Facturación incompleta',
        'MULTIPLES_CHOFERES' => 'Más de un chofer',
        'SIN_PORCENTAJE' => 'Sin porcentaje de chofer',
        'SIN_LIQUIDACION' => 'Liquidación incompleta',
    ];

    public function __construct(
        private readonly ClosedTripResultReadModel $readModel,
        private readonly TripDistance $distance = new TripDistance(),
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, ClosedTripResultFilters $filters, int $page = 1): array
    {
        if ($actor->isSuperAdmin()
            || $actor->companyId() === null
            || ! $actor->hasPermission('viajes.ver')
            || ! $actor->hasPermission('viajes.economico.ver')) {
            throw new DomainException('No tenés permiso para analizar el resultado de los viajes.');
        }
        if ($page < 1) {
            throw new DomainException('La página solicitada no es válida.');
        }

        $companyId = $actor->companyId();
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        $options = $branchIds === []
            ? ['branches' => [], 'equipment' => [], 'drivers' => [], 'customers' => []]
            : $this->readModel->options($companyId, $branchIds);
        $rawRows = $branchIds === []
            ? []
            : $this->readModel->trips($companyId, $branchIds, $filters);

        $trips = array_map(fn (array $row): array => $this->compute($row), $rawRows);
        $trips = $this->sort($trips, $filters->sort);

        $summary = $this->summarize($trips);
        $quality = $this->quality($trips);
        $pagination = $this->pagination($trips, $page);

        return [
            'filters' => $filters->toArray() + ['branchName' => $this->branchName($options['branches'], $filters->branchId)],
            'options' => $options,
            'summary' => $summary,
            'quality' => $quality,
            'monthly' => $this->grouped($trips, static fn (array $trip): array => [$trip['month'], $trip['month']], true),
            'branches' => $this->grouped($trips, static fn (array $trip): array => [$trip['branch_id'], $trip['branch']]),
            'equipment' => $this->withEquipmentIds($this->grouped($trips, static fn (array $trip): array => [$trip['equipment_key'], $trip['equipment']])),
            'drivers' => $this->grouped($trips, static fn (array $trip): array => [$trip['driver_key'], $trip['driver']]),
            'customers' => $this->grouped($trips, static fn (array $trip): array => [$trip['customer_key'], $trip['customer']]),
            'trips' => array_slice($trips, ($pagination['page'] - 1) * self::PER_PAGE, self::PER_PAGE),
            'pagination' => $pagination,
            'links' => [
                'index' => base_url('gerencial/viajes'),
                'portal' => base_url('inicio'),
                'history' => base_url('viajes/operativos'),
            ],
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function compute(array $row): array
    {
        $drivers = $row['drivers'] ?? [];
        $driversCount = count($drivers);
        $driverId = $driversCount === 1 ? ($drivers[0]['empleado_id'] ?? null) : null;
        $percentage = $driversCount === 1
            ? DriverLiquidationPercentage::resolve(
                $drivers[0]['porcentaje_liquidacion'] ?? null,
                $drivers[0]['master_percentage'] ?? null,
                $row['company_default_percentage'] ?? null,
            )
            : DriverLiquidationPercentage::resolve(null, null, null);
        $percentageValue = $percentage->value();

        $legs = $row['legs'] ?? [];
        $hasLegs = $legs !== [];
        $invoiceComplete = $hasLegs;
        $liquidationComplete = $hasLegs;
        $totalInvoice = 0.0;
        $totalCommission = 0.0;
        $tonnage = 0.0;
        $tonnageKnown = false;
        foreach ($legs as $leg) {
            $invoice = $leg['flete_facturacion_ars'] ?? null;
            $liquidation = $leg['flete_liquidacion_ars'] ?? null;
            if ($invoice === null) {
                $invoiceComplete = false;
            } else {
                $totalInvoice += (float) $invoice;
            }
            if ($liquidation === null) {
                $liquidationComplete = false;
            } else {
                if ($percentageValue !== null) {
                    $totalCommission += round((float) $liquidation * $percentageValue / 100, 2);
                }
            }
            if (($leg['toneladas'] ?? null) !== null) {
                $tonnage += (float) $leg['toneladas'];
                $tonnageKnown = true;
            }
        }
        $commission = $percentageValue === null || ! $liquidationComplete ? null : round($totalCommission, 2);

        $otherEarnings = 0.0;
        foreach ($row['other_earnings'] ?? [] as $earning) {
            if ($driverId !== null && (int) ($earning['empleado_id'] ?? 0) !== (int) $driverId) {
                continue;
            }
            $otherEarnings += (float) ($earning['importe_ars'] ?? 0);
        }

        $km = $this->distance->reliable(
            ($row['km_salida'] ?? null) === null ? null : (int) $row['km_salida'],
            ($row['km_regreso'] ?? null) === null ? null : (int) $row['km_regreso'],
        );
        $result = TripCompanyResult::fromTotals(
            $invoiceComplete ? $totalInvoice : null,
            (float) ($row['fuel_ars'] ?? 0),
            (float) ($row['expenses_ars'] ?? 0),
            $commission,
            $otherEarnings,
            $hasLegs,
            $km,
            (float) ($row['fuel_liters'] ?? 0),
        );
        $kpis = TripKpis::calculate(
            $km,
            $result->liters(),
            $result->fuel(),
            $result->revenue(),
            $result->cost(),
            $result->margin(),
            $tonnageKnown ? $tonnage : null,
            null,
        );

        $quality = 'COMPLETO';
        if (! $hasLegs) {
            $quality = 'SIN_TRAMOS';
        } elseif (! $invoiceComplete) {
            $quality = 'SIN_FACTURACION';
        } elseif ($driversCount > 1) {
            $quality = 'MULTIPLES_CHOFERES';
        } elseif ($percentageValue === null) {
            $quality = 'SIN_PORCENTAJE';
        } elseif (! $liquidationComplete || $commission === null) {
            $quality = 'SIN_LIQUIDACION';
        } elseif ((int) ($row['fuel_without_price'] ?? 0) > 0) {
            $quality = 'COMBUSTIBLE_SIN_PRECIO';
        }

        $firstLeg = $legs[0] ?? null;
        $driver = $driversCount === 1
            ? (string) ($drivers[0]['label'] ?? 'Chofer')
            : ($driversCount > 1 ? 'Múltiples choferes' : 'Sin chofer');
        $customer = $firstLeg['cliente'] ?? null;
        $equipmentId = ($row['tractor_id'] ?? null) === null ? null : (int) $row['tractor_id'];

        return [
            'id' => (int) $row['id'],
            'numero' => (int) $row['numero'],
            'fecha_cierre' => substr((string) $row['fecha_regreso'], 0, 10),
            'month' => substr((string) $row['fecha_regreso'], 0, 7),
            'branch_id' => (int) $row['sucursal_id'],
            'branch' => $row['sucursal'] ?? 'Sin sucursal',
            'tractor' => $row['tractor'] ?? null,
            'equipment_id' => $equipmentId,
            'equipment_key' => $equipmentId === null ? 'sin-tractor' : 'equipment:' . $equipmentId,
            'equipment' => $row['tractor'] ?? 'Sin tractor',
            'driver' => $driver,
            'driver_key' => $driver,
            'customer' => $customer ?? 'Sin cliente',
            'customer_key' => $customer ?? 'Sin cliente',
            'route' => $firstLeg === null ? 'Sin recorrido' : (string) $firstLeg['origen'] . ' → ' . (string) $firstLeg['destino'],
            'revenue' => $result->revenue(),
            'fuel' => $result->fuel(),
            'expenses' => $result->expenses(),
            'commission' => $result->commission(),
            'other_earnings' => $result->otherEarnings(),
            'operating_cost' => $result->cost(),
            'margin' => $result->margin(),
            'margin_pct' => $result->marginPct(),
            'km' => $result->km(),
            'liters' => $result->liters(),
            'liters_per_100' => $kpis['liters_per_100_km'],
            'revenue_per_km' => $kpis['invoice_per_km'],
            'cost_per_km' => $kpis['cost_per_km'],
            'fuel_per_km' => $kpis['fuel_cost_per_km'],
            'margin_per_km' => $kpis['margin_per_km'],
            'cost_per_liter' => $result->cost() === null || $result->liters() <= 0
                ? null
                : round($result->cost() / $result->liters(), 2),
            'tonnage' => $tonnageKnown ? round($tonnage, 2) : null,
            'has_result' => $result->hasResult(),
            'quality' => $quality,
            'quality_label' => self::QUALITY_LABELS[$quality] ?? $quality,
            'fuel_without_price' => (int) ($row['fuel_without_price'] ?? 0),
            'alerts' => array_values(array_filter([
                ($row['fuel_without_price'] ?? 0) > 0 ? 'combustible_sin_precio' : null,
                $km === null ? 'sin_km' : null,
            ])),
            'url' => base_url('viajes/operativos/' . (int) $row['id']),
        ];
    }

    /** @param list<array<string,mixed>> $trips @return list<array<string,mixed>> */
    private function sort(array $trips, string $sort): array
    {
        usort($trips, static function (array $a, array $b) use ($sort): int {
            if ($sort === 'fecha_desc') {
                return strcmp((string) $b['fecha_cierre'], (string) $a['fecha_cierre']);
            }
            $aMargin = $a['margin'];
            $bMargin = $b['margin'];
            if ($aMargin === null && $bMargin === null) {
                return strcmp((string) $b['fecha_cierre'], (string) $a['fecha_cierre']);
            }
            if ($aMargin === null) {
                return 1;
            }
            if ($bMargin === null) {
                return -1;
            }
            $comparison = (float) $aMargin <=> (float) $bMargin;

            return $sort === 'margen_asc' ? $comparison : -$comparison;
        });

        return $trips;
    }

    /** @param list<array<string,mixed>> $trips @return array<string,mixed> */
    private function summarize(array $trips): array
    {
        $bucket = $this->emptyBucket();
        foreach ($trips as $trip) {
            $this->add($bucket, $trip);
        }
        $summary = $this->finishBucket($bucket);
        $summary['fuel_without_price_trips'] = count(array_filter(
            $trips,
            static fn (array $trip): bool => $trip['fuel_without_price'] > 0,
        ));
        $summary['trips_without_km'] = count(array_filter(
            $trips,
            static fn (array $trip): bool => $trip['km'] === null,
        ));

        return $summary;
    }

    /** @param list<array<string,mixed>> $trips @return array<string,mixed> */
    private function quality(array $trips): array
    {
        $counts = [];
        foreach ($trips as $trip) {
            $counts[$trip['quality']] = ($counts[$trip['quality']] ?? 0) + 1;
        }
        $rows = [];
        foreach (self::QUALITY_LABELS as $key => $label) {
            if (($counts[$key] ?? 0) === 0) {
                continue;
            }
            $rows[] = [
                'key' => $key,
                'label' => $label,
                'count' => $counts[$key],
                'has_result' => in_array($key, ['COMPLETO', 'COMBUSTIBLE_SIN_PRECIO'], true),
            ];
        }

        return [
            'rows' => $rows,
            'without_result' => count(array_filter($trips, static fn (array $trip): bool => ! $trip['has_result'])),
            'with_warnings' => count(array_filter($trips, static fn (array $trip): bool => $trip['alerts'] !== [])),
        ];
    }

    /**
     * @param list<array<string,mixed>> $trips
     * @param callable(array<string,mixed>):array{0:string,1:string} $key
     * @return list<array<string,mixed>>
     */
    private function grouped(array $trips, callable $key, bool $chronological = false): array
    {
        $groups = [];
        foreach ($trips as $trip) {
            [$id, $label] = $key($trip);
            if (! isset($groups[$id])) {
                $groups[$id] = ['key' => $id, 'label' => $label] + $this->emptyBucket();
            }
            $this->add($groups[$id], $trip);
        }

        $finished = array_map(fn (array $group): array => [
            'key' => $group['key'],
            'label' => $group['label'],
        ] + $this->finishBucket($group), array_values($groups));
        if ($chronological) {
            usort($finished, static fn (array $a, array $b): int => strcmp((string) $a['key'], (string) $b['key']));
        } else {
            usort($finished, static fn (array $a, array $b): int => ($b['margin'] ?? -INF) <=> ($a['margin'] ?? -INF));
        }

        return $finished;
    }

    /**
     * El cruce con mantenimiento se hace por ID de equipo, nunca por patente.
     * La clave del grupo es la identidad; la etiqueta es solo presentación.
     *
     * @param list<array<string,mixed>> $groups
     * @return list<array<string,mixed>>
     */
    private function withEquipmentIds(array $groups): array
    {
        foreach ($groups as &$group) {
            $key = (string) ($group['key'] ?? '');
            $group['equipment_id'] = str_starts_with($key, 'equipment:')
                ? (int) substr($key, strlen('equipment:'))
                : null;
        }
        unset($group);

        return $groups;
    }

    /** @param list<array<string,mixed>> $trips @return array{page:int,perPage:int,total:int,pages:int} */
    private function pagination(array $trips, int $page): array
    {
        $total = count($trips);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);

        return ['page' => $page, 'perPage' => self::PER_PAGE, 'total' => $total, 'pages' => $pages];
    }

    /** @return array<string,mixed> */
    private function emptyBucket(): array
    {
        return [
            'trips' => 0,
            'trips_with_result' => 0,
            'revenue' => 0.0,
            'fuel' => 0.0,
            'expenses' => 0.0,
            'commission' => 0.0,
            'other' => 0.0,
            'operating_cost' => 0.0,
            'margin' => 0.0,
            'km' => 0,
            'liters' => 0.0,
            'tonnage' => 0.0,
            'tonnage_known' => false,
        ];
    }

    /** @param array<string,mixed> $bucket @param array<string,mixed> $trip */
    private function add(array &$bucket, array $trip): void
    {
        $bucket['trips']++;
        if (! $trip['has_result']) {
            return;
        }
        $bucket['trips_with_result']++;
        foreach (['revenue', 'fuel', 'expenses', 'operating_cost', 'margin'] as $field) {
            $bucket[$field] += (float) $trip[$field];
        }
        $bucket['commission'] += (float) ($trip['commission'] ?? 0);
        $bucket['other'] += (float) $trip['other_earnings'];
        if ($trip['km'] !== null) {
            $bucket['km'] += (int) $trip['km'];
        }
        $bucket['liters'] += (float) $trip['liters'];
        if ($trip['tonnage'] !== null) {
            $bucket['tonnage'] += (float) $trip['tonnage'];
            $bucket['tonnage_known'] = true;
        }
    }

    /** @param array<string,mixed> $bucket @return array<string,mixed> */
    private function finishBucket(array $bucket): array
    {
        $hasResult = $bucket['trips_with_result'] > 0;
        $revenue = $hasResult ? round($bucket['revenue'], 2) : null;
        $cost = $hasResult ? round($bucket['operating_cost'], 2) : null;
        $margin = $hasResult ? round($bucket['margin'], 2) : null;
        $km = $hasResult && $bucket['km'] > 0 ? (int) $bucket['km'] : null;
        $liters = $hasResult ? round($bucket['liters'], 2) : null;
        $kpis = TripKpis::calculate(
            $km,
            (float) ($liters ?? 0),
            $hasResult ? $bucket['fuel'] : 0.0,
            $revenue,
            $cost,
            $margin,
            $bucket['tonnage_known'] ? $bucket['tonnage'] : null,
            null,
        );

        return [
            'trips' => $bucket['trips'],
            'trips_with_result' => $bucket['trips_with_result'],
            'trips_without_result' => $bucket['trips'] - $bucket['trips_with_result'],
            'revenue' => $revenue,
            'fuel' => $hasResult ? round($bucket['fuel'], 2) : null,
            'expenses' => $hasResult ? round($bucket['expenses'], 2) : null,
            'commission' => $hasResult ? round($bucket['commission'], 2) : null,
            'other_earnings' => $hasResult ? round($bucket['other'], 2) : null,
            'operating_cost' => $cost,
            'margin' => $margin,
            'margin_pct' => $hasResult && $revenue !== null && $revenue > 0
                ? round($margin / $revenue * 100, 1)
                : null,
            'km' => $km,
            'liters' => $liters,
            'liters_per_100' => $kpis['liters_per_100_km'],
            'revenue_per_km' => $kpis['invoice_per_km'],
            'cost_per_km' => $kpis['cost_per_km'],
            'fuel_per_km' => $kpis['fuel_cost_per_km'],
            'margin_per_km' => $kpis['margin_per_km'],
            'cost_per_liter' => $cost === null || $liters === null || $liters <= 0 ? null : round($cost / $liters, 2),
            'tonnage' => $bucket['tonnage_known'] ? round($bucket['tonnage'], 2) : null,
        ];
    }

    /** @param list<array{id:int,code:string,name:string}> $branches */
    private function branchName(array $branches, ?int $branchId): ?string
    {
        if ($branchId === null) {
            return null;
        }
        foreach ($branches as $branch) {
            if ($branch['id'] === $branchId) {
                return $branch['name'];
            }
        }

        return null;
    }
}
