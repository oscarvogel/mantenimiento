<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

/**
 * Renderizador del comprobante autorizado en PDF, con su QR fiscal.
 *
 * El caso de uso le entrega solo datos ya resueltos (emisor congelado o su
 * respaldo actual, cliente, renglones, totales y la URL del QR). El adaptador
 * no consulta base ni conoce ARCA: solo dibuja.
 */
interface ComprobantePdfRenderer
{
    /**
     * @param array{
     *     comprobante:array<string,mixed>,
     *     emisor:array<string,mixed>,
     *     qr_url:string,
     *     homologacion:bool,
     *     faltantes:list<string>
     * } $comprobante
     */
    public function render(array $comprobante): string;
}
