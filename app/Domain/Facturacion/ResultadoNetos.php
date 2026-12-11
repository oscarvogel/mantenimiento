<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

/**
 * Resultado del cálculo de netos: neto, IVA total, total y desglose por
 * alícuota. Todos los importes salen ya redondeados a dos decimales.
 */
final readonly class ResultadoNetos
{
    /**
     * @param list<AlicuotaCalculada> $alicuotas
     */
    public function __construct(
        public Importe $impNeto,
        public Importe $impIva,
        public Importe $impTotal,
        public array $alicuotas,
    ) {
    }
}
