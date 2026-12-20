<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Identity\ActorContext;
use DomainException;

/**
 * Autorización de Facturación.
 *
 * Cada acción exige su permiso y una empresa concreta: un
 * Superadministrador global no opera facturación porque no tiene empresa y la
 * conexión de ARCA es por empresa. El filtro de ruta ya valida el permiso; esta
 * clase vuelve a hacerlo dentro del caso de uso para que la invariante no
 * dependa de la composición de filtros.
 */
final class FacturacionAccess
{
    public const VIEW = 'facturacion.ver';
    public const EMIT = 'facturacion.emitir';
    public const PRINT = 'facturacion.imprimir';
    public const CONFIGURE = 'facturacion.configurar';

    public static function view(ActorContext $actor): int
    {
        return self::company($actor, self::VIEW, 'No tenés permiso para consultar los comprobantes de venta.');
    }

    public static function emit(ActorContext $actor): int
    {
        return self::company($actor, self::EMIT, 'No tenés permiso para emitir comprobantes de venta.');
    }

    public static function print(ActorContext $actor): int
    {
        return self::company($actor, self::PRINT, 'No tenés permiso para imprimir comprobantes de venta.');
    }

    public static function configure(ActorContext $actor): int
    {
        return self::company($actor, self::CONFIGURE, 'No tenés permiso para configurar la facturación de la empresa.');
    }

    private static function company(ActorContext $actor, string $permission, string $message): int
    {
        $companyId = $actor->companyId();

        if ($actor->isSuperAdmin() || $companyId === null || $companyId <= 0 || ! $actor->hasPermission($permission)) {
            throw new DomainException($message);
        }

        return $companyId;
    }
}
