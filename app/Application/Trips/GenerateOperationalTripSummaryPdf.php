<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripSummaryPdfRenderer;
use App\Domain\Trips\Trip;
use Closure;
use DomainException;

/**
 * Resumen imprimible del viaje: KPI del viaje y el detalle completo.
 *
 * Con el viaje En curso se imprime igual, marcado como borrador: los datos
 * pueden cambiar hasta que se cierre (pedido operativo, 20/11/2026). Un viaje
 * Planificado o Cancelado no tiene recorrido que resumir.
 *
 * Es un documento interno de la empresa: exige el permiso económico, igual
 * que la pantalla {@see GetTripCompanyResult}.
 */
final class GenerateOperationalTripSummaryPdf
{
    private readonly Closure $today;

    public function __construct(
        private readonly GetOperationalTrip $getTrip,
        private readonly OperationalTripSummaryPdfRenderer $renderer,
        ?Closure $today = null,
    ) {
        $this->today = $today ?? static fn (): string => date('Y-m-d');
    }

    public function execute(ActorContext $actor, int $tripId): string
    {
        // Es un documento interno: muestra facturación, costo y margen.
        if (! $actor->hasPermission(GetTripCompanyResult::PERMISSION)) {
            throw new DomainException('No tenés permiso para descargar el resumen económico del viaje.');
        }
        $trip = $this->getTrip->execute($actor, $tripId);
        $status = $trip['trip']['estado'] ?? null;
        if (! in_array($status, [Trip::EN_CURSO, Trip::FINALIZADO], true)) {
            throw new DomainException('El resumen PDF se puede descargar cuando el viaje está en curso o finalizado.');
        }

        $today = ($this->today)();
        $trip['summary'] = [
            'draft' => $status === Trip::EN_CURSO,
            'generated_on' => $today,
            'consumption_source' => $trip['consumption']['source'] ?? null,
            'kpis' => TripResultKpis::fromDetail($trip, $today),
        ];

        return $this->renderer->render($trip);
    }
}
