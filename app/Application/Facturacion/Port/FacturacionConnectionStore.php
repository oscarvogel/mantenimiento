<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\FacturacionConnection;

/**
 * Resuelve la conexion de facturacion de una empresa.
 *
 * Cada empresa guarda la suya (URL base, ambiente y API key cifrada) en
 * `facturacion_conexiones`: la clave de una empresa nunca sirve para otra.
 * El adaptador devuelve la clave ya descifrada dentro del DTO, y solo hacia
 * el gateway.
 */
interface FacturacionConnectionStore
{
    /**
     * Conexion activa de la empresa, o `null` si no tiene ninguna
     * (inexistente, inactiva o ilegible).
     */
    public function forCompany(int $companyId): ?FacturacionConnection;
}
