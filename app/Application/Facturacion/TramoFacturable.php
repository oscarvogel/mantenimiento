<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Domain\Facturacion\Decimal;
use DomainException;

/**
 * Tramo de viaje con todo lo que Facturación necesita para decidir si se
 * puede facturar y para prellenar el comprobante.
 *
 * Es un DTO de lectura: lo arma el adaptador de Viajes y Facturación no
 * consulta sus tablas. `fleteFacturacionArs` es el neto en pesos del tramo,
 * como string decimal de cuatro posiciones; el importe del vínculo se deriva
 * de acá, nunca del precio que el operador edite en la pantalla.
 *
 * `motivoBloqueo` explica en lenguaje humano por qué un tramo no se puede
 * facturar; `null` cuando sí se puede.
 */
final readonly class TramoFacturable
{
    public function __construct(
        public int $tramoId,
        public int $viajeId,
        public int $viajeNumero,
        public string $viajeEstado,
        public int $orden,
        public string $origen,
        public string $destino,
        public ?string $fechaFin,
        public ?int $clienteId,
        public ?string $clienteNombre,
        public ?string $documento,
        public ?int $documentoTipo,
        public ?int $condicionIvaId,
        public string $fleteFacturacionArs,
        public bool $puedeFacturar,
        public ?string $motivoBloqueo,
        public ?int $comprobanteId = null,
        public ?string $comprobanteEstado = null,
        public ?string $comprobanteReferencia = null,
    ) {
    }

    /**
     * Neto del tramo a escala 2, que es la columna `importe_facturado`.
     * El flete real está a escala 4: se redondea una sola vez, half-up.
     */
    public function importeNeto(): string
    {
        try {
            $escalado = Decimal::parse($this->fleteFacturacionArs, 4, 'flete de facturación del tramo');
        } catch (DomainException) {
            return '0.00';
        }

        return Decimal::format(Decimal::rescale($escalado, 4, 2), 2);
    }

    public function descripcion(int $viajeNumero, int $orden): string
    {
        return sprintf(
            'Flete viaje #%d tramo %d: %s → %s',
            $viajeNumero,
            $orden,
            $this->origen,
            $this->destino,
        );
    }
}
