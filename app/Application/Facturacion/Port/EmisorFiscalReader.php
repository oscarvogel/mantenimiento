<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\EmisorFiscal;

/**
 * Lectura de los datos fiscales del emisor para congelarlos al emitir y para
 * reimprimir un comprobante.
 *
 * Filtra siempre por `empresa_id` y por `activo = 1`: el emisor de otra empresa
 * se comporta como inexistente. Un CUIT que no tiene 11 dígitos también se
 * responde como inexistente: nunca se arma un QR fiscal con un dato inválido.
 */
interface EmisorFiscalReader
{
    public function find(int $companyId): ?EmisorFiscal;
}
