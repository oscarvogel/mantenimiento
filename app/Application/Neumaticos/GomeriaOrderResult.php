<?php

declare(strict_types=1);

namespace App\Application\Neumaticos;

/**
 * Resultado de pedir una orden de gomería a WorkOrders.
 *
 * Devuelve identidad y número juntos: la pantalla necesita el número para el
 * mensaje de éxito y el id para enlazar la orden, sin otra consulta.
 */
final readonly class GomeriaOrderResult
{
    public function __construct(
        public int $id,
        public string $number,
    ) {
    }
}
