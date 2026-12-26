<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\TripDetailReadModel;
use DomainException;

final class GetTripDetail
{
    /** Importes del tramo importado con los que se factura al cliente. */
    private const COMPANY_SEGMENT_FIELDS = ['precio', 'importe', 'importe_inicial', 'porcentaje_facturacion', 'cobrado'];

    public function __construct(private readonly TripDetailReadModel $readModel)
    {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, int $tripId): array
    {
        if ($actor->isSuperAdmin() || $actor->companyId() === null || ! $actor->hasPermission('viajes.ver')) {
            throw new DomainException('No tenes permiso para consultar el detalle de viajes.');
        }
        if ($tripId <= 0) {
            throw new DomainException('El viaje solicitado no existe o no esta autorizado.');
        }

        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no esta autorizado.');
        }

        $detail = $this->readModel->find($actor->companyId(), $branchIds, $tripId);
        if ($detail === null) {
            throw new DomainException('El viaje solicitado no existe o no esta autorizado.');
        }

        // La facturación al cliente es de la empresa: sin permiso económico no
        // sale del servidor (decisión del cliente, 26/12/2026).
        $canViewInvoice = GetTripCompanyResult::canView($actor);
        if (! $canViewInvoice) {
            $detail['segments'] = array_map(
                static fn (array $segment): array => array_diff_key($segment, array_flip(self::COMPANY_SEGMENT_FIELDS)),
                $detail['segments'] ?? [],
            );
            unset($detail['accountSegments']);
        }

        return $detail + ['canViewInvoiceAmounts' => $canViewInvoice];
    }
}
