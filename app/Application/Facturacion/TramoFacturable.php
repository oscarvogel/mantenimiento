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
 * consulta sus tablas. Los importes viajan como string decimal: `moneda` es el
 * código de Viajes (`ARS`, `USD`, `EUR`, etc.), `cotizacion` tiene escala 6 y
 * `fleteFacturacion` y `fleteFacturacionArs` tienen escala 4. El importe del
 * vínculo y el neto del comprobante se derivan del monto facturable en la
 * moneda del comprobante (`importeNeto`), nunca del precio que el operador
 * edite en la pantalla.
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
        public string $moneda,
        public string $cotizacion,
        public string $fleteFacturacion,
        public bool $puedeFacturar,
        public ?string $motivoBloqueo,
        public ?int $comprobanteId = null,
        public ?string $comprobanteEstado = null,
        public ?string $comprobanteReferencia = null,
    ) {
    }

    /** Código de moneda de ARCA para la moneda del tramo; null si no está soportada. */
    public function monedaArca(): ?string
    {
        return match ($this->moneda) {
            'ARS' => 'PES',
            'USD' => 'DOL',
            'EUR' => 'EUR',
            default => null,
        };
    }

    /**
     * Monto facturable del tramo a escala 4 en la moneda del comprobante.
     *
     * En pesos es el equivalente ya guardado (`fleteFacturacionArs`). En
     * dólares o euros es el flete del tramo en su propia moneda. Cualquier otro
     * par es un error de programación: la aplicación valida la coherencia de la
     * moneda antes de llegar acá.
     */
    public function montoFacturable(string $monedaComprobante): string
    {
        if ($monedaComprobante === 'PES') {
            return $this->fleteFacturacionArs;
        }

        $monedaTramo = $this->monedaArca();
        if ($monedaTramo !== null && $monedaComprobante === $monedaTramo) {
            return $this->fleteFacturacion;
        }

        throw new DomainException(
            'El tramo ' . $this->orden . ' no tiene flete de facturación en la moneda del comprobante.'
        );
    }

    /**
     * Neto del tramo a escala 2, que es la columna `importe_facturado`.
     * Se calcula desde el monto facturable en la moneda del comprobante a
     * escala 4 y se redondea una sola vez, half-up.
     */
    public function importeNeto(string $monedaComprobante): string
    {
        $monto = $this->montoFacturable($monedaComprobante);

        try {
            $escalado = Decimal::parse($monto, 4, 'flete de facturación del tramo');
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
