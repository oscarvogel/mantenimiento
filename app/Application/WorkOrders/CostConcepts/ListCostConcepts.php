<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\CostConcepts;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\Port\CostConceptCatalog;
use DomainException;

/**
 * Lista los conceptos de costo de la empresa del actor.
 *
 * Sin `costos_conceptos.ver` no hay catálogo: la pantalla de cierre sigue mostrando los
 * tres importes de siempre.
 */
final class ListCostConcepts
{
    public function __construct(private readonly CostConceptCatalog $catalog)
    {
    }

    /** @return list<array<string,mixed>> */
    public function execute(ActorContext $actor, bool $onlyActive = true): array
    {
        $companyId = CostConceptScope::companyId($actor);
        $actor->hasPermission('costos_conceptos.ver')
            || throw new DomainException('No tenés permiso para consultar los conceptos de costo.');

        return $this->catalog->list($companyId, $onlyActive);
    }

    /** @return list<array<string,mixed>> */
    public function template(ActorContext $actor, int $serviceTypeId): array
    {
        $companyId = CostConceptScope::companyId($actor);
        $actor->hasPermission('costos_conceptos.ver')
            || throw new DomainException('No tenés permiso para consultar los conceptos de costo.');
        if ($serviceTypeId <= 0) {
            return [];
        }

        return $this->catalog->template($companyId, $serviceTypeId);
    }
}
