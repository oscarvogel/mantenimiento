<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;
use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Application\Trips\Port\TripOdometerTelemetry;
use App\Domain\Trips\DriverLiquidationPercentage;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripCashMovement;
use App\Domain\Trips\TripCompanyResult;
use App\Domain\Trips\TripConsumption;
use App\Domain\Trips\TripFuelDestination;
use App\Domain\Trips\TripReturnOdometer;
use App\Domain\Trips\TripSettlement;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;

final class GetOperationalTrip
{
    public function __construct(
        private readonly OperationalTripReadModel $readModel,
        private readonly ?TripOdometerTelemetry $telemetry = null,
        private readonly ?string $localTimezone = null,
        private readonly ?TramoFacturableReader $tramosFacturables = null,
        private readonly ?EstadoFacturacionDeViaje $estadoFacturacion = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, int $tripId): array
    {
        if ($actor->isSuperAdmin() || $actor->companyId() === null || ! $actor->hasPermission('viajes.ver')) {
            throw new DomainException('No tenés permiso para consultar viajes.');
        }
        if ($tripId <= 0) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $detail = $this->readModel->find($actor->companyId(), $branchIds, $tripId);
        if ($detail === null) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $detail = $this->costs($detail);
        $detail = $this->financials($detail);
        $detail = $this->cierre($detail, (int) $actor->companyId());
        $detail = $this->facturacion($detail, $actor, (int) $actor->companyId());
        $detail['links'] = [
            'detail' => base_url('viajes/operativos/' . $tripId),
            'localities' => base_url('viajes/operativos/localidades'),
            'provinces' => base_url('viajes/operativos/localidades/provincias'),
            'summaryPdf' => base_url('viajes/operativos/' . $tripId . '/resumen.pdf'),
            'driverSettlementPdf' => base_url('viajes/operativos/' . $tripId . '/liquidacion-chofer.pdf'),
            'driverSettlement' => base_url('viajes/operativos/' . $tripId . '/liquidacion-chofer'),
            'companyResult' => base_url('viajes/operativos/' . $tripId . '/resultado-empresa'),
            'markSettlementPaid' => base_url('viajes/operativos/' . $tripId . '/liquidacion/pagar'),
            'voidSettlementPayment' => base_url('viajes/operativos/' . $tripId . '/liquidacion/revertir'),
            'fuel' => base_url('viajes/operativos/' . $tripId . '/combustible'),
            'fuelImport' => base_url('viajes/operativos/' . $tripId . '/combustible/importar'),
            'fuelImportConfirm' => base_url('viajes/operativos/' . $tripId . '/combustible/importar/confirmar'),
            'fuelImportDiscard' => base_url('viajes/operativos/' . $tripId . '/combustible/importar/descartar'),
            'expense' => base_url('viajes/operativos/' . $tripId . '/gastos'),
            'reattributeExpenses' => base_url('viajes/operativos/' . $tripId . '/gastos/reatribuir-caja'),
            'cash' => base_url('viajes/operativos/' . $tripId . '/caja'),
            'earnings' => base_url('viajes/operativos/' . $tripId . '/haberes'),
            'logbook' => base_url('viajes/operativos/' . $tripId . '/diario-bordo'),
            'percentage' => base_url('viajes/operativos/' . $tripId . '/porcentaje'),
            'concept' => base_url('viajes/operativos/' . $tripId . '/conceptos'),
            'category' => base_url('viajes/operativos/' . $tripId . '/categorias-gasto'),
            'legs' => base_url('viajes/operativos/' . $tripId . '/tramos'),
            'update' => base_url('viajes/operativos/' . $tripId),
            'finish' => base_url('viajes/operativos/' . $tripId . '/cerrar'),
            'fuelPending' => base_url('viajes/operativos/combustible-sin-precio'),
            'billingCreate' => base_url('mantenimiento/facturacion/emitir'),
            'billingBase' => base_url('mantenimiento/facturacion/'),
        ];
        $detail['canOperate'] = $actor->hasPermission('viajes.operar');
        // El concepto se puede dar de alta en el lugar: no hace falta salir
        // del viaje para ir a Maestros de Viajes.
        $detail['canCreateConcepts'] = CreateTripConcept::canCreateConcept($actor);
        $detail['canCreateExpenseCategories'] = CreateTripExpenseCategory::canCreateCategory($actor);
        $detail['canRegisterCosts'] = $detail['canOperate']
            && in_array($detail['trip']['estado'] ?? null, [Trip::PLANIFICADO, Trip::EN_CURSO], true);
        $detail['canImportFuel'] = $detail['canRegisterCosts'];
        $detail['canEdit'] = $detail['canRegisterCosts'];
        $detail['canStart'] = $detail['canOperate'] && ($detail['trip']['estado'] ?? null) === Trip::PLANIFICADO;
        $detail['canCancel'] = $detail['canRegisterCosts'];
        $detail['canClose'] = $detail['canOperate'] && ($detail['trip']['estado'] ?? null) === Trip::EN_CURSO;
        $detail['canAddLegs'] = $detail['canRegisterCosts'];
        $detail['canCancelLegs'] = $detail['canRegisterCosts'];
        // La corrección de un tramo de viaje finalizado es explícita y auditada:
        // no reabre el viaje ni habilita la edición normal.
        $detail['canCorrectLegs'] = $detail['canOperate']
            && ($detail['trip']['estado'] ?? null) === Trip::FINALIZADO;
        $detail['cancelled_legs'] = $detail['cancelled_legs'] ?? [];
        // Los precios pendientes se completan aunque el viaje esté finalizado.
        $detail['canCompleteFuelPrices'] = $detail['canOperate']
            && ($detail['trip']['estado'] ?? null) !== Trip::CANCELADO;
        $detail['canViewDriverSettlement'] = $actor->hasPermission(GetDriverSettlement::PERMISSION)
            && ($detail['trip']['estado'] ?? null) !== Trip::CANCELADO;
        $detail['canViewCompanyResult'] = GetTripCompanyResult::canView($actor)
            && ($detail['trip']['estado'] ?? null) !== Trip::CANCELADO;
        // El pago de la liquidación es una acción separada de verla: se exige
        // `viajes.liquidar` y que el viaje esté finalizado.
        $settlementPaid = ($detail['settlement_payment'] ?? null) !== null;
        $detail['settlement_paid'] = $settlementPaid;
        $detail['canMarkSettlementPaid'] = $actor->hasPermission(MarkTripSettlementPaid::PERMISSION)
            && ($detail['trip']['estado'] ?? null) === Trip::FINALIZADO
            && ($detail['settlement'] ?? null) !== null
            && ! $settlementPaid;
        $detail['canVoidSettlementPayment'] = $actor->hasPermission(MarkTripSettlementPaid::PERMISSION)
            && $settlementPaid;

        return $detail;
    }

    /**
     * Estado de facturación por tramo y agregado del viaje.
     *
     * La pantalla necesita, por tramo, si se puede facturar, el motivo cuando
     * no, y el comprobante que lo facturó. El agregado lo decide
     * `EstadoFacturacionDeViajeResumen` a partir de esos datos. Sin los
     * puertos, el detalle queda como antes.
     *
     * @param array<string,mixed> $detail
     * @return array<string,mixed>
     */
    private function facturacion(array $detail, ActorContext $actor, int $companyId): array
    {
        if ($this->tramosFacturables === null && $this->estadoFacturacion === null) {
            return $detail;
        }

        $tripId = (int) ($detail['trip']['id'] ?? 0);
        $cancelado = (string) ($detail['trip']['estado'] ?? '') === Trip::CANCELADO;
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();

        $facturables = $this->tramosFacturables?->tramosDeViaje($companyId, $tripId, $branchIds) ?? [];
        $tramoIds = array_map(static fn (array $leg): int => (int) $leg['id'], $detail['legs'] ?? []);
        $estados = $this->estadoFacturacion?->porTramos($companyId, $tramoIds) ?? [];

        $legs = [];
        $resumenTramos = [];
        foreach ($detail['legs'] ?? [] as $leg) {
            $legId = (int) $leg['id'];
            $facturable = $facturables[$legId] ?? null;
            $estado = $estados[$legId] ?? null;

            $leg['facturacion'] = $estado === null ? null : [
                'comprobante_id' => $estado->comprobanteId,
                'numero' => $estado->numero,
                'numero_visible' => $estado->numeroVisible,
                'estado' => $estado->estado,
                'cae' => $estado->cae,
            ];
            $leg['puede_facturar'] = $facturable?->puedeFacturar ?? false;
            $leg['motivo_bloqueo'] = $facturable?->motivoBloqueo;
            $leg['cliente_facturacion_id'] = $facturable?->clienteId;
            $leg['flete_facturacion_ars'] = $facturable?->fleteFacturacionArs
                ?? ($leg['flete_facturacion_ars'] ?? null);

            $resumenTramos[] = [
                'facturable' => $leg['puede_facturar'],
                'estado' => $estado?->estado,
            ];
            $legs[] = $leg;
        }

        $estadoViaje = EstadoFacturacionDeViajeResumen::porTramos($cancelado, $resumenTramos);
        $detail['legs'] = $legs;
        $detail['facturacion'] = [
            'estado' => $estadoViaje,
            'estado_label' => EstadoFacturacionDeViajeResumen::label($estadoViaje),
            'puede_emitir' => ! $cancelado && $actor->hasPermission('facturacion.emitir'),
        ];

        return $detail;
    }

    /**
     * Estado derivado del recorrido.
     *
     * El estado del viaje no se deduce de los tramos: sólo cambia cuando se
     * cierra el viaje. Como el operador cierra cada tramo con su fecha de
     * fin, desde acá se ve si el recorrido terminó aunque el viaje siga en
     * curso. Se calcula ese dato junto con la fecha de regreso y el odómetro
     * que el cierre sugiere.
     *
     * @param array<string,mixed> $detail
     * @return array<string,mixed>
     */
    private function cierre(array $detail, int $companyId): array
    {
        $legs = $detail['legs'] ?? [];
        $estado = (string) ($detail['trip']['estado'] ?? '');
        $cerrados = 0;
        $fechaCierre = null;
        foreach ($legs as $leg) {
            $endDate = trim((string) ($leg['fecha_fin'] ?? ''));
            if ($endDate === '' || str_starts_with($endDate, '0000-00-00')) {
                continue;
            }
            $cerrados++;
            if ($fechaCierre === null || $endDate > $fechaCierre) {
                $fechaCierre = $endDate;
            }
        }

        $recorridoCerrado = $legs !== [] && $cerrados === count($legs);
        $fechaSugerida = $recorridoCerrado && $fechaCierre !== null ? substr($fechaCierre, 0, 10) : null;
        $kmSalida = ($detail['trip']['km_salida'] ?? null) === null ? null : (int) $detail['trip']['km_salida'];
        $sugerencia = null;
        foreach ($detail['assignments'] ?? [] as $assignment) {
            if (($assignment['rol'] ?? '') !== 'TRACTOR') {
                continue;
            }
            $kmActual = ($assignment['km_actual'] ?? null) === null ? null : (int) $assignment['km_actual'];
            $sugerencia = TripReturnOdometer::suggest(
                $kmSalida,
                $kmActual,
                $estado === Trip::EN_CURSO ? $this->telemetryOdometer($companyId, (int) ($assignment['equipo_id'] ?? 0), $fechaSugerida) : null,
            );
            break;
        }
        $kmSugerido = $sugerencia['km'] ?? null;

        $detail['cierre_pendiente'] = $estado === Trip::EN_CURSO && $recorridoCerrado;
        $detail['recorrido_cerrado'] = $recorridoCerrado;
        // La fecha sugerida es la del ultimo tramo, y solo cuando el recorrido
        // esta cerrado: con el viaje a medio camino no se propone un regreso.
        $detail['fecha_cierre_sugerida'] = $fechaSugerida;
        $detail['km_cierre_sugerido'] = $kmSugerido;
        $detail['km_cierre_sugerencia'] = $sugerencia;

        return $detail;
    }

    /**
     * Odómetro según telemetría hasta el fin del día de regreso (hora local),
     * o el último disponible si el recorrido todavía no tiene fecha de fin.
     * Una falla de la telemetría nunca impide abrir el viaje.
     *
     * @return array{km:int, observed_at:string, provider:string}|null
     */
    private function telemetryOdometer(int $companyId, int $equipmentId, ?string $returnDate): ?array
    {
        if ($this->telemetry === null || $equipmentId <= 0) {
            return null;
        }
        try {
            $untilUtc = null;
            if ($returnDate !== null) {
                $untilUtc = (new DateTimeImmutable($returnDate . ' 23:59:59', new DateTimeZone($this->localTimezone ?? date_default_timezone_get())))
                    ->setTimezone(new DateTimeZone('UTC'))
                    ->format('Y-m-d H:i:s');
            }

            $reading = $this->telemetry->odometerAt($companyId, $equipmentId, $untilUtc);
            if ($reading === null) {
                return null;
            }
            // La telemetría guarda UTC; al operador se le muestra su hora local.
            $reading['observed_at'] = (new DateTimeImmutable($reading['observed_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($this->localTimezone ?? date_default_timezone_get()))
                ->format('Y-m-d H:i:s');

            return $reading;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $detail @return array<string,mixed> */
    private function financials(array $detail): array
    {
        $legs = $detail['legs'] ?? [];
        $assignments = $detail['assignments'] ?? [];
        $fuel = $detail['fuel'] ?? [];
        $expenses = $detail['expenses'] ?? [];

        $drivers = array_values(array_filter(
            $assignments,
            static fn (array $assignment): bool => ($assignment['rol'] ?? '') === 'CHOFER',
        ));
        $driversCount = count($drivers);
        $percentage = null;
        $percentageSource = null;
        if ($driversCount === 1) {
            // El viaje manda, después el maestro y al final el porcentaje por
            // defecto de la empresa: ese último es el respaldo para los
            // choferes que todavía no tienen fila en el maestro.
            $resolved = DriverLiquidationPercentage::resolve(
                ($drivers[0]['porcentaje_liquidacion'] ?? null) === null ? null : (float) $drivers[0]['porcentaje_liquidacion'],
                ($drivers[0]['master_percentage'] ?? null) === null ? null : (float) $drivers[0]['master_percentage'],
                ($detail['company_default_percentage'] ?? null) === null ? null : (float) $detail['company_default_percentage'],
            );
            $percentage = $resolved->value();
            $percentageSource = $resolved->source();
        }
        $driverId = $driversCount === 1 ? ($drivers[0]['empleado_id'] ?? null) : null;
        $otherEarnings = $detail['otherEarnings'] ?? [];
        $otherEarningsAmount = 0.0;
        foreach ($otherEarnings as $row) {
            if ($driverId !== null && (int) ($row['empleado_id'] ?? 0) !== (int) $driverId) {
                continue;
            }
            $otherEarningsAmount += (float) ($row['importe_ars'] ?? 0);
        }

        $legIds = array_fill_keys(array_map(static fn (array $leg): int => (int) $leg['id'], $legs), true);
        $fuelByLeg = [];
        $expenseByLeg = [];
        $totalFuel = 0.0;
        $totalExpenses = 0.0;
        foreach ($fuel as $row) {
            $amount = (float) ($row['importe_ars'] ?? 0);
            $totalFuel += $amount;
            $legId = $row['tramo_id'] ?? null;
            if ($legId !== null && isset($legIds[(int) $legId])) {
                $fuelByLeg[(int) $legId] = ($fuelByLeg[(int) $legId] ?? 0.0) + $amount;
            }
        }
        foreach ($expenses as $row) {
            $amount = (float) ($row['importe_ars'] ?? 0);
            $totalExpenses += $amount;
            $legId = $row['tramo_id'] ?? null;
            if ($legId !== null && isset($legIds[(int) $legId])) {
                $expenseByLeg[(int) $legId] = ($expenseByLeg[(int) $legId] ?? 0.0) + $amount;
            }
        }

        $enrichedLegs = [];
        $totalInvoice = 0.0;
        $totalLiquidation = 0.0;
        $totalAssigned = 0.0;
        $commissions = [];
        $invoiceComplete = true;
        $liquidationComplete = true;
        $legsWithoutAmounts = [];
        foreach ($legs as $leg) {
            $legId = (int) $leg['id'];
            $invoice = $leg['flete_facturacion_ars'] === null ? null : (float) $leg['flete_facturacion_ars'];
            $liquidation = $leg['flete_liquidacion_ars'] === null ? null : (float) $leg['flete_liquidacion_ars'];
            if ($invoice === null || $liquidation === null) {
                $legsWithoutAmounts[] = (int) $leg['orden'];
            }
            if ($invoice === null) {
                $invoiceComplete = false;
            } else {
                $totalInvoice += $invoice;
            }
            if ($liquidation === null) {
                $liquidationComplete = false;
            } else {
                $totalLiquidation += $liquidation;
            }
            $assignedFuel = round($fuelByLeg[$legId] ?? 0.0, 2);
            $assignedExpenses = round($expenseByLeg[$legId] ?? 0.0, 2);
            $assignedCosts = round($assignedFuel + $assignedExpenses, 2);
            $commission = $percentage === null || $liquidation === null ? null : round($liquidation * $percentage / 100, 2);
            $margin = $commission === null || $invoice === null ? null : round($invoice - $assignedCosts - $commission, 2);
            $marginPct = $margin === null || $invoice <= 0 ? null : round($margin / $invoice * 100, 1);

            $totalAssigned += $assignedCosts;
            if ($commission !== null) {
                $commissions[] = $commission;
            }

            $enrichedLegs[] = $leg + [
                'commission_ars' => $commission,
                'assigned_fuel_ars' => $assignedFuel,
                'assigned_expenses_ars' => $assignedExpenses,
                'assigned_costs_ars' => $assignedCosts,
                'margin_ars' => $margin,
                'margin_pct' => $marginPct,
            ];
        }

        $totalCommission = $percentage === null || ! $liquidationComplete ? null : round(array_sum($commissions), 2);
        $unassigned = round($totalFuel + $totalExpenses - $totalAssigned, 2);
        $liquidationTotal = $liquidationComplete ? round($totalLiquidation, 2) : null;
        $companyResult = TripCompanyResult::fromTotals(
            $invoiceComplete ? $totalInvoice : null,
            $totalFuel,
            $totalExpenses,
            $totalCommission,
            $otherEarningsAmount,
            $legs !== [],
            ($detail['consumption']['km'] ?? null) === null ? null : (int) $detail['consumption']['km'],
            (float) ($detail['totals']['fuel_liters'] ?? 0.0),
        );
        $operatingCost = $companyResult->cost();
        $invoiceTotal = $companyResult->revenue();
        $margin = $companyResult->margin();
        $marginPct = $companyResult->marginPct();

        $settlement = null;
        if ($totalCommission !== null) {
            $settlement = new TripSettlement(
                $totalCommission,
                $otherEarningsAmount,
                (float) ($detail['totals']['driver_expenses_ars'] ?? 0),
                (float) ($detail['totals']['cash_expenses_ars'] ?? 0),
                (float) ($detail['totals']['cash_delivered_ars'] ?? 0),
                (float) ($detail['totals']['cash_returned_ars'] ?? 0),
            );
        }

        $detail['settlement'] = $settlement === null ? null : [
            'driver_id' => $driverId === null ? null : (int) $driverId,
            'driver' => $drivers[0]['label'] ?? null,
            'commission_ars' => $settlement->commission(),
            'other_earnings_ars' => $settlement->otherEarnings(),
            'driver_expenses_ars' => $settlement->driverExpenses(),
            'cash_expenses_ars' => $settlement->cashExpenses(),
            'advances_ars' => $settlement->advances(),
            'returns_ars' => $settlement->returns(),
            'account_balance_ars' => $settlement->accountBalance(),
            'total_ars' => $settlement->total(),
        ];

        $detail['legs'] = $enrichedLegs;
        $detail['totals'] = ($detail['totals'] ?? []) + [
            'has_legs' => $legs !== [],
            'invoice_ars' => $invoiceTotal,
            'liquidation_ars' => $liquidationTotal,
            'invoice_complete' => $invoiceComplete,
            'liquidation_complete' => $liquidationComplete,
            'legs_without_amounts' => $legsWithoutAmounts,
            'commission_ars' => $totalCommission,
            'assigned_costs_ars' => round($totalAssigned, 2),
            'unassigned_costs_ars' => $unassigned,
            'operating_cost_ars' => $operatingCost,
            'margin_ars' => $margin,
            'margin_pct' => $marginPct,
            'driver_percentage' => $percentage,
            'driver_percentage_source' => $percentageSource,
            'drivers_count' => $driversCount,
            'multiple_drivers' => $driversCount > 1,
            'other_earnings_ars' => round($otherEarningsAmount, 2),
            'settlement_available' => $settlement !== null,
            'settlement_total_ars' => $settlement?->total(),
        ];

        return $detail;
    }

    /** @param array<string,mixed> $detail @return array<string,mixed> */
    private function costs(array $detail): array
    {
        $fuel = $detail['fuel'] ?? [];
        $expenses = $detail['expenses'] ?? [];
        $cashMovements = $detail['cashMovements'] ?? [];

        $fuelLiters = 0.0;
        $fuelLitersCamaraFria = 0.0;
        $fuelLitersUrea = 0.0;
        $fuelAmount = 0.0;
        $fuelWithoutPrice = 0;
        $fuelLitersWithoutPrice = 0.0;
        $odometers = [];
        foreach ($fuel as $row) {
            $liters = (float) $row['litros'];
            // La cámara fría y la urea suman como costo, no como consumo del
            // camión: el L/100 km se calcula sólo con lo que cargó el tractor.
            $destination = strtoupper(trim((string) ($row['destino'] ?? TripFuelDestination::Tractor->value)));
            $isCamaraFria = $destination === TripFuelDestination::CamaraFria->value;
            $isUrea = $destination === TripFuelDestination::Urea->value;
            if ($isCamaraFria) {
                $fuelLitersCamaraFria += $liters;
            } elseif ($isUrea) {
                $fuelLitersUrea += $liters;
            } else {
                $fuelLiters += $liters;
            }
            if (($row['importe_ars'] ?? null) === null) {
                // Sin precio todavía: suma al consumo pero no al costo.
                $fuelWithoutPrice++;
                $fuelLitersWithoutPrice += $liters;
            } else {
                $fuelAmount += (float) $row['importe_ars'];
            }
            // Solo el odómetro del camión sirve para estimar los km del viaje.
            if (! $isCamaraFria && ! $isUrea && $row['kilometraje'] !== null) {
                $odometers[] = (int) $row['kilometraje'];
            }
        }
        $expenseAmount = 0.0;
        $cashExpenses = 0.0;
        $driverExpenses = 0.0;
        foreach ($expenses as $row) {
            $expenseAmount += (float) $row['importe_ars'];
            $paidBy = (string) ($row['pagado_por'] ?? (($row['pagado_de_caja'] ?? false) ? 'CAJA' : 'EMPRESA'));
            if ($paidBy === 'CAJA') {
                $cashExpenses += (float) $row['importe_ars'];
            } elseif ($paidBy === 'CHOFER') {
                $driverExpenses += (float) $row['importe_ars'];
            }
        }
        $cashDelivered = 0.0;
        $cashReturned = 0.0;
        foreach ($cashMovements as $row) {
            if ((string) ($row['tipo'] ?? '') === TripCashMovement::DEVOLUCION) {
                $cashReturned += (float) $row['importe_ars'];
            } else {
                $cashDelivered += (float) $row['importe_ars'];
            }
        }

        $km = null;
        $source = null;
        $start = $detail['trip']['km_salida'] ?? null;
        $end = $detail['trip']['km_regreso'] ?? null;
        if ($start !== null && $end !== null && (int) $end > (int) $start) {
            $km = (int) $end - (int) $start;
            $source = 'ODOMETRO_VIAJE';
        } elseif (count($odometers) >= 2 && max($odometers) > min($odometers)) {
            $km = max($odometers) - min($odometers);
            $source = 'ODOMETRO_COMBUSTIBLE';
        }

        $detail['totals'] = [
            'fuel_liters' => round($fuelLiters, 2),
            'fuel_liters_camara_fria' => round($fuelLitersCamaraFria, 2),
            'fuel_liters_urea' => round($fuelLitersUrea, 2),
            'fuel_liters_total' => round($fuelLiters + $fuelLitersCamaraFria + $fuelLitersUrea, 2),
            'fuel_amount_ars' => round($fuelAmount, 2),
            'fuel_without_price' => $fuelWithoutPrice,
            'fuel_liters_without_price' => round($fuelLitersWithoutPrice, 2),
            'expense_amount_ars' => round($expenseAmount, 2),
            'direct_cost_ars' => round($fuelAmount + $expenseAmount, 2),
            'cash_delivered_ars' => round($cashDelivered, 2),
            'cash_returned_ars' => round($cashReturned, 2),
            'cash_expenses_ars' => round($cashExpenses, 2),
            'driver_expenses_ars' => round($driverExpenses, 2),
            'cash_balance_ars' => round($cashDelivered - $cashReturned - $cashExpenses, 2),
        ];
        $detail['consumption'] = [
            'km' => $km,
            'liters_per_100' => $km === null ? null : TripConsumption::litersPer100Km($fuelLiters, $km),
            'source' => $source,
            'typical_range' => [
                'min' => TripConsumption::TYPICAL_MIN_LITERS_PER_100,
                'max' => TripConsumption::TYPICAL_MAX_LITERS_PER_100,
            ],
        ];

        return $detail;
    }
}
