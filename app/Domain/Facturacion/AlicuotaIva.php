<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DomainException;

/**
 * Alícuota de IVA aplicada a un renglón.
 *
 * `id` es la fila de `facturacion_referencias_contables` que se persiste en
 * `alicuota_iva_id`; el porcentaje es el valor con el que se calcula el IVA.
 * En la emisión el porcentaje llega desde el comando (la pantalla lo toma del
 * catálogo de la empresa) y el repositorio lo recupera del catálogo al leer.
 *
 * `codigoArca` es el código del catálogo de alícuotas de WSFEv1 (3 = 0 %,
 * 5 = 21 %, ...). No es el id interno: es el valor que viaja en el objeto
 * `Iva` de la autorización. Se conserva separado para no confundir la
 * referencia de persistencia con el código del organismo.
 */
final readonly class AlicuotaIva
{
    public string $porcentaje;

    public function __construct(
        public ?int $id,
        string $porcentaje,
        public ?int $codigoArca = null,
    ) {
        if ($id !== null && $id <= 0) {
            throw new DomainException('La alícuota de IVA debe referenciar un registro válido del catálogo.');
        }

        if ($codigoArca !== null && $codigoArca <= 0) {
            throw new DomainException('El código de ARCA de la alícuota de IVA debe ser válido.');
        }

        $escalada = Decimal::parse($porcentaje, 3, 'alícuota de IVA');
        if ($escalada > 100_000) {
            throw new DomainException('La alícuota de IVA no puede superar el 100 %.');
        }

        $this->porcentaje = Decimal::format($escalada, 3);
    }

    public function escalaTres(): int
    {
        return Decimal::parse($this->porcentaje, 3, 'alícuota de IVA');
    }

    public function clave(): string
    {
        return ($this->id === null ? 'sin-id' : (string) $this->id) . ':' . $this->porcentaje;
    }
}
