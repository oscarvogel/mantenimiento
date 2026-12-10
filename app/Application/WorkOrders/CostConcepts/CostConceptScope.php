<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\CostConcepts;

use App\Application\Identity\ActorContext;
use DomainException;

/**
 * Alcance de empresa y permiso de edición del catálogo de conceptos de costo.
 *
 * El catálogo es por empresa: un superadministrador global sin empresa activa no opera
 * sobre él, igual que en el cierre de órdenes.
 */
final class CostConceptScope
{
    public static function companyId(ActorContext $actor): int
    {
        if ($actor->isSuperAdmin() || $actor->companyId() === null) {
            throw new DomainException('Los conceptos de costo requieren una cuenta perteneciente a una empresa.');
        }

        return (int) $actor->companyId();
    }

    public static function assertCanEdit(ActorContext $actor): int
    {
        $companyId = self::companyId($actor);
        $actor->hasPermission('costos_conceptos.editar')
            || throw new DomainException('No tenés permiso para administrar los conceptos de costo.');

        return $companyId;
    }
}
