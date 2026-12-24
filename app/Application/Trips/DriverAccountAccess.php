<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use DomainException;

/**
 * Autorización de la cuenta corriente del chofer.
 *
 * Es una cuenta de la empresa y usa el mismo permiso que la liquidación del
 * chofer. El Superadministrador global y los usuarios sin empresa quedan
 * rechazados. El alcance de sucursal se aplica en todas las consultas y, si no
 * hay sucursales asignadas, no se ve ningún viaje.
 */
final class DriverAccountAccess
{
    public const PERMISSION = GetDriverSettlement::PERMISSION;

    public static function company(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission(self::PERMISSION)) {
            throw new DomainException('No tenés permiso para consultar las cuentas de choferes.');
        }

        return $companyId;
    }

    /** @return list<int>|null `null` = todas las sucursales de la empresa. */
    public static function branches(ActorContext $actor): ?array
    {
        return $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
    }
}
