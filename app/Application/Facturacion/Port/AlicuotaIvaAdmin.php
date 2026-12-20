<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

/**
 * Administración del catálogo de alícuotas de IVA de una empresa.
 */
interface AlicuotaIvaAdmin
{
    /**
     * Inserta solo los `codigo_arca` que faltan para la empresa en
     * `facturacion_referencias_contables` y devuelve cuántas filas insertó.
     * Idempotente: nunca pisa una fila existente, para no reescribir un
     * porcentaje o un nombre que el administrador haya personalizado.
     *
     * @param array<int, array{nombre:string, porcentaje:string}> $estandares
     */
    public function cargarEstandares(int $companyId, array $estandares): int;
}
