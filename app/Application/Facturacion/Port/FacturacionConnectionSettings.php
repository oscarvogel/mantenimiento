<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\ConexionFacturacionInput;
use App\Application\Facturacion\ConexionFacturacionVista;

/**
 * Configuración de la conexión de facturación de una empresa.
 *
 * Separado de `FacturacionConnectionStore` (el que usa el gateway para leer y
 * descifrar la clave hacia ARCA): este puerto es el de la pantalla de
 * configuración. Su lectura es enmascarada y su escritura cifra la clave.
 */
interface FacturacionConnectionSettings
{
    /**
     * Vista enmascarada de la conexión de la empresa, o `null` si no hay una
     * fila guardada. Nunca devuelve la API key ni el valor cifrado.
     */
    public function vista(int $companyId): ?ConexionFacturacionVista;

    /**
     * Upsert por `empresa_id`: crea con `activo = 1` y al actualizar vuelve a
     * activarla. Si `apiKey` viene `null` conserva la clave cifrada existente;
     * sin fila previa y sin clave nueva no guarda nada.
     */
    public function guardar(int $companyId, ConexionFacturacionInput $input): void;
}
