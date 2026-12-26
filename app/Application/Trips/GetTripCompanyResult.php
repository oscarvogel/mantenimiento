<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Domain\Trips\Trip;
use Closure;
use DomainException;

/**
 * Resultado del viaje para la empresa: facturación, costos, comisión y margen.
 *
 * La pantalla del viaje es la que se usa para liquidar con el chofer, así que
 * no muestra el margen ni los costos de la empresa (decisión del cliente,
 * 02/12/2026). Esos valores viven acá, detrás de `viajes.economico.ver`. También
 * el estado de facturación y la emisión de facturas del viaje (26/12/2026).
 *
 * Reutiliza el cálculo de {@see GetOperationalTrip}, con su mismo scope de
 * empresa y sucursal: no hay un segundo cálculo de margen.
 */
final class GetTripCompanyResult
{
    public const PERMISSION = 'viajes.economico.ver';

    private const TOTALS = [
        'has_legs', 'invoice_ars', 'invoice_complete', 'liquidation_ars', 'liquidation_complete',
        'legs_without_amounts', 'commission_ars', 'other_earnings_ars', 'fuel_amount_ars',
        'fuel_liters', 'fuel_liters_camara_fria', 'fuel_without_price', 'fuel_liters_without_price',
        'expense_amount_ars', 'direct_cost_ars', 'assigned_costs_ars', 'unassigned_costs_ars',
        'operating_cost_ars', 'margin_ars', 'margin_pct',
    ];

    private const LEG_FIELDS = [
        'id', 'orden', 'origen', 'destino', 'cliente_id', 'cliente', 'cliente_codigo', 'km', 'toneladas', 'fecha_fin',
        'moneda', 'cotizacion', 'flete_facturacion', 'flete_facturacion_ars',
        'moneda_liquidacion', 'cotizacion_liquidacion', 'flete_liquidacion', 'flete_liquidacion_ars',
        'modo_liquidacion', 'modo_liquidacion_label',
        'commission_ars', 'assigned_fuel_ars', 'assigned_expenses_ars', 'assigned_costs_ars',
        'margin_ars', 'margin_pct',
        'facturacion', 'puede_facturar', 'motivo_bloqueo', 'cliente_facturacion_id',
    ];

    private readonly Closure $today;

    public function __construct(private readonly GetOperationalTrip $getTrip, ?Closure $today = null)
    {
        $this->today = $today ?? static fn (): string => date('Y-m-d');
    }

    public static function canView(ActorContext $actor): bool
    {
        return ! $actor->isSuperAdmin() && $actor->companyId() !== null && $actor->hasPermission(self::PERMISSION);
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, int $tripId): array
    {
        if (! self::canView($actor)) {
            throw new DomainException('No tenés permiso para ver el resultado del viaje para la empresa.');
        }

        $detail = $this->getTrip->execute($actor, $tripId);
        $status = (string) ($detail['trip']['estado'] ?? '');
        if ($status === Trip::CANCELADO) {
            throw new DomainException('Un viaje anulado no tiene resultado para la empresa.');
        }

        $trip = $detail['trip'] ?? [];
        $totals = $detail['totals'] ?? [];

        return [
            'trip' => [
                'id' => $trip['id'] ?? $tripId,
                'numero' => $trip['numero'] ?? null,
                'estado' => $status,
                'estado_label' => $trip['estado_label'] ?? $status,
                'sucursal' => $trip['sucursal'] ?? null,
                'fecha_salida_real' => $trip['fecha_salida_real'] ?? null,
                'fecha_regreso_real' => $trip['fecha_regreso_real'] ?? null,
            ],
            'draft' => $status !== Trip::FINALIZADO,
            'totals' => array_intersect_key($totals, array_flip(self::TOTALS)),
            'legs' => array_map(
                static fn (array $leg): array => array_intersect_key($leg, array_flip(self::LEG_FIELDS)),
                $detail['legs'] ?? [],
            ),
            'consumption' => $detail['consumption'] ?? null,
            'facturacion' => $detail['facturacion'] ?? null,
            // El flete de facturación se carga acá: la pantalla del viaje no lo muestra.
            'canEditInvoice' => true,
            'invoiceReasonRequired' => $status === Trip::FINALIZADO,
            'options' => ['currencies' => $detail['options']['currencies'] ?? []],
            'kpis' => TripResultKpis::fromDetail($detail, ($this->today)()),
            'links' => [
                'back' => base_url('viajes/operativos/' . $tripId),
                'summaryPdf' => in_array($status, [Trip::EN_CURSO, Trip::FINALIZADO], true)
                    ? base_url('viajes/operativos/' . $tripId . '/resumen.pdf')
                    : null,
                'legsBase' => base_url('viajes/operativos/' . $tripId . '/tramos/'),
                'billingCreate' => $detail['links']['billingCreate'] ?? null,
                // Abrir un comprobante exige su propio permiso: sin él no se ofrece el enlace.
                'billingBase' => $actor->hasPermission('facturacion.ver')
                    ? ($detail['links']['billingBase'] ?? null)
                    : null,
            ],
        ];
    }
}
