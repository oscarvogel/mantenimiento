<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\CustomerAccounts\CustomerAccountAccess;
use App\Application\CustomerAccounts\Port\ExchangeRateCatalog;
use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\TripClosingAccountState;
use App\Domain\CustomerAccounts\ChargeDocument;
use App\Domain\CustomerAccounts\CustomerCharge;
use App\Domain\CustomerAccounts\InvoiceChargeShare;

/**
 * Panel «Cierre del viaje».
 *
 * Reutiliza el detalle del viaje (misma autorización, alcance y cálculos) y
 * proyecta solo lo que hace falta para cerrar: fechas de fin, estado en la
 * cuenta corriente del cliente y pago de la liquidación del chofer.
 *
 * No expone datos económicos de la empresa: el flete, el estado y la emisión de
 * facturas están en {@see GetTripCompanyResult} (decisión del cliente,
 * 26/12/2026). Con permiso económico solo avisa si falta facturar, para no dar
 * por resuelto un viaje sin facturar, y enlaza a esa pantalla. El estado de
 * la cuenta corriente solo viaja si el actor tiene permiso para consultarla.
 */
final class GetTripClosingSummary
{
    public function __construct(
        private readonly GetOperationalTrip $detail,
        private readonly ?TripClosingAccountState $accountState = null,
        private readonly ?ExchangeRateCatalog $rates = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, int $tripId): array
    {
        $detail = $this->detail->execute($actor, $tripId);
        $companyId = (int) $actor->companyId();
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();

        $canViewAccount = ! $actor->isSuperAdmin() && $actor->hasPermission(CustomerAccountAccess::VIEW);
        $canFormalize = $canViewAccount && $actor->hasPermission(CustomerAccountAccess::FORMALIZE);

        $accountLegs = $canViewAccount && $this->accountState !== null
            ? $this->accountState->legsForTrip($companyId, $branchIds, $tripId)
            : [];

        $canViewInvoice = GetTripCompanyResult::canView($actor);

        $legs = [];
        foreach ($detail['legs'] ?? [] as $leg) {
            $legId = (int) $leg['id'];
            $legs[] = [
                'id' => $legId,
                'orden' => (int) ($leg['orden'] ?? 0),
                'origen' => $leg['origen'] ?? null,
                'destino' => $leg['destino'] ?? null,
                'cliente_id' => $leg['cliente_id'] ?? null,
                'cliente' => $leg['cliente'] ?? null,
                'flete_liquidacion_ars' => $leg['flete_liquidacion_ars'] ?? null,
                'fecha_inicio' => $leg['fecha_inicio'] ?? null,
                'fecha_fin' => $leg['fecha_fin'] ?? null,
                // Un tramo con comprobante ya no admite cambiar la fecha.
                'falta_fecha_fin' => ($leg['facturacion']['comprobante_id'] ?? null) === null
                    && self::isMissingDate($leg['fecha_fin'] ?? null),
                'cuenta_corriente' => $canViewAccount
                    ? $this->accountRow($accountLegs[$legId] ?? null, $canFormalize)
                    : null,
            ];
        }

        $tractor = null;
        $acoplados = [];
        $choferes = [];
        foreach ($detail['assignments'] ?? [] as $assignment) {
            $role = (string) ($assignment['rol'] ?? '');
            $label = trim((string) ($assignment['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            if ($role === 'TRACTOR' && $tractor === null) {
                $tractor = $label;
            } elseif ($role === 'ACOPLADO') {
                $acoplados[] = $label;
            } elseif ($role === 'CHOFER') {
                $choferes[] = $label;
            }
        }

        $trip = $detail['trip'] ?? [];
        $settlement = $detail['settlement'] ?? null;
        $settlementPayment = $detail['settlement_payment'] ?? null;
        $facturacion = $detail['facturacion'] ?? null;
        $totals = $detail['totals'] ?? [];
        $canCompleteLegEndDate = (string) ($trip['estado'] ?? '') === 'FINALIZADO'
            && ! $actor->isSuperAdmin()
            && $actor->hasPermission('viajes.operar');

        return [
            'canCompleteLegEndDate' => $canCompleteLegEndDate,
            'trip' => [
                'id' => (int) ($trip['id'] ?? $tripId),
                'numero' => (int) ($trip['numero'] ?? 0),
                'estado' => (string) ($trip['estado'] ?? ''),
                'estado_label' => (string) ($trip['estado_label'] ?? ''),
                'sucursal' => $trip['sucursal'] ?? null,
                'fecha_salida_real' => $trip['fecha_salida_real'] ?? null,
                'fecha_regreso_real' => $trip['fecha_regreso_real'] ?? null,
                'tractor' => $tractor,
                'acoplados' => $acoplados,
                'choferes' => $choferes,
            ],
            'legs' => $legs,
            'facturacion' => $facturacion === null || ! $canViewInvoice
                ? null
                : ['estado' => (string) ($facturacion['estado'] ?? '')],
            'cuentaCorriente' => [
                'visible' => $canViewAccount,
                'canFormalize' => $canFormalize,
                // Cargar el cliente en el viaje exige operar viajes; sin ese permiso el link no sirve.
                'canOperateTrips' => $actor->hasPermission('viajes.operar'),
                'modalities' => $canViewAccount ? array_map(
                    static fn (string $key): array => ['value' => $key, 'label' => CustomerCharge::LABELS[$key]],
                    CustomerCharge::LEG_MODALITIES,
                ) : [],
                'invoiceTypes' => $canViewAccount ? ChargeDocument::INVOICE_TYPES : [],
                'currencies' => $canViewAccount ? ($this->rates?->currencies() ?? ['ARS']) : [],
                'currentRates' => $canFormalize ? $this->currentRates($companyId, $accountLegs) : [],
            ],
            'settlement' => [
                'available' => $settlement !== null,
                'driver' => $settlement['driver'] ?? null,
                'total_ars' => $settlement['total_ars'] ?? null,
                'payment' => $settlementPayment,
                'paid' => $settlementPayment !== null,
                'canMarkSettlementPaid' => (bool) ($detail['canMarkSettlementPaid'] ?? false),
                'canVoidSettlementPayment' => (bool) ($detail['canVoidSettlementPayment'] ?? false),
                'multiple_drivers' => (bool) ($totals['multiple_drivers'] ?? false),
                'driver_percentage' => $totals['driver_percentage'] ?? null,
                'legs_without_liquidation' => $totals['legs_without_liquidation'] ?? [],
            ],
            'options' => [
                'paymentMethods' => $detail['options']['paymentMethods'] ?? [],
            ],
            'links' => [
                'legsBase' => base_url('viajes/cierre-comercial/tramos/'),
                'companyResult' => ($detail['canViewCompanyResult'] ?? false)
                    ? base_url('viajes/operativos/' . $tripId . '/resultado-empresa')
                    : null,
                'operationalLegsBase' => base_url('viajes/operativos/' . $tripId . '/tramos/'),
                'markSettlementPaid' => base_url('viajes/operativos/' . $tripId . '/liquidacion/pagar'),
                'voidSettlementPayment' => base_url('viajes/operativos/' . $tripId . '/liquidacion/revertir'),
            ],
        ];
    }

    private static function isMissingDate(mixed $value): bool
    {
        $date = trim((string) ($value ?? ''));

        return $date === '' || str_starts_with($date, '0000-00-00');
    }

    /**
     * Fila comercial del tramo con el importe sugerido de la factura vinculada.
     *
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>|null
     */
    private function accountRow(?array $row, bool $canFormalize): ?array
    {
        if ($row === null) {
            return null;
        }
        if (isset($row['comprobante']) && is_array($row['comprobante'])) {
            $comprobante = $row['comprobante'];
            $comprobante['importe_sugerido'] = InvoiceChargeShare::suggested(
                (float) ($comprobante['importe_total'] ?? 0),
                (float) ($comprobante['importe_neto_tramo'] ?? 0),
                (float) ($comprobante['importe_neto_total'] ?? 0),
            );
            $row['comprobante'] = $comprobante;
        }
        $row['puede_formalizar'] = $canFormalize && ($row['estado_comercial'] ?? null) === 'PENDIENTE';

        return $row;
    }

    /**
     * Cotización vigente de las monedas extranjeras que pueden aparecer al
     * formalizar los tramos del viaje.
     *
     * @param array<int,array<string,mixed>> $accountLegs
     * @return array<string,float|null>
     */
    private function currentRates(int $companyId, array $accountLegs): array
    {
        if ($this->rates === null) {
            return [];
        }
        $rates = [];
        foreach ($accountLegs as $row) {
            $currencies = [strtoupper((string) ($row['moneda'] ?? 'ARS'))];
            if (isset($row['comprobante']['moneda'])) {
                $currencies[] = strtoupper((string) $row['comprobante']['moneda']);
            }
            foreach ($currencies as $currency) {
                if ($currency !== 'ARS' && ! array_key_exists($currency, $rates)) {
                    $rates[$currency] = $this->rates->currentRate($companyId, $currency);
                }
            }
        }

        return $rates;
    }
}
