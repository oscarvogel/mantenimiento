<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\CostConcepts;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\Port\CostConceptCatalog;
use DomainException;

/**
 * Activa o inactiva un concepto de costo.
 *
 * Los conceptos no se borran: un concepto inactivo sigue explicando las órdenes donde ya
 * se aplicó, pero deja de poder elegirse en un cierre nuevo.
 */
final class SetCostConceptActive
{
    public function __construct(private readonly CostConceptCatalog $catalog)
    {
    }

    public function execute(ActorContext $actor, int $conceptId, bool $active): void
    {
        $companyId = CostConceptScope::assertCanEdit($actor);
        if ($conceptId <= 0) {
            throw new DomainException('El concepto de costo indicado no es válido.');
        }

        $this->catalog->setActive($companyId, $conceptId, $actor->userId(), $active);
    }
}
