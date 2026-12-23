<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Comprobante que se presenta para su autorizacion.
 *
 * ARCA es la fuente de verdad de la numeracion: este DTO no lleva numero. El
 * numero se recibe en la respuesta de la autorizacion (`AutorizacionResult`)
 * y el comprobante lo guarda al persistirse, donde un indice unico por
 * empresa, tipo y punto de venta garantiza la unicidad.
 *
 * Todos los importes viajan como string decimal con dos decimales
 * (`"1210.00"`), nunca como `float`: en facturacion el redondeo es parte de la
 * regla y el punto flotante la rompe en silencio. El constructor valida el
 * formato y rechaza negativos o valores con mas de dos decimales.
 *
 * Los importes llegan ya calculados: el calculo de netos es del contexto y
 * ARCA no recalcula. Las alicuotas de IVA y los tributos son el desglose que
 * respalda `impIva` e `impTrib`.
 */
final readonly class ComprobanteParaAutorizar
{
    /**
     * `alicuotasIva[].id` es el código de alícuota de ARCA (WSFEv1): 3 = 0 %,
     * 4 = 10,5 %, 5 = 21 %, 6 = 27 %, 8 = 5 %, 9 = 2,5 %. No es el id interno
     * de `facturacion_referencias_contables`.
     *
     * @param list<array{id:int, baseImponible:string, importe:string}> $alicuotasIva
     * @param list<array{id:int, descripcion:string, baseImponible:string, alicuota:string, importe:string}> $tributos
     * @param list<ComprobanteAsociado> $comprobantesAsociados
     */
    public function __construct(
        public int $companyId,
        public int $tipoComprobante,
        public int $puntoVenta,
        public DateTimeImmutable $fecha,
        public string $externalReference,
        public string $clienteNombre,
        public int $condicionIvaReceptorId,
        public string $impTotal,
        public string $impNeto,
        public int $concepto = 1,
        public int $docTipo = 99,
        public string $docNro = '0',
        public string $moneda = 'PES',
        public string $cotizacion = '1.00',
        public string $impTotConc = '0.00',
        public string $impOpEx = '0.00',
        public string $impIva = '0.00',
        public string $impTrib = '0.00',
        public array $alicuotasIva = [],
        public array $tributos = [],
        public array $comprobantesAsociados = [],
        public ?DateTimeImmutable $fechaServicioDesde = null,
        public ?DateTimeImmutable $fechaServicioHasta = null,
        public ?DateTimeImmutable $fechaVencimientoPago = null,
        public ?ExportacionParaAutorizar $exportacion = null,
    ) {
        if ($companyId <= 0) {
            throw new InvalidArgumentException('La empresa del comprobante debe ser valida.');
        }

        if ($tipoComprobante <= 0) {
            throw new InvalidArgumentException('El tipo de comprobante debe ser valido.');
        }

        if ($puntoVenta < 1 || $puntoVenta > 9999) {
            throw new InvalidArgumentException('El punto de venta debe estar entre 1 y 9999.');
        }

        if (trim($externalReference) === '') {
            throw new InvalidArgumentException('La referencia externa del comprobante es obligatoria.');
        }

        if (! in_array($concepto, [1, 2, 3], true)) {
            throw new InvalidArgumentException('El concepto debe ser 1 (productos), 2 (servicios) o 3 (productos y servicios).');
        }

        if ($concepto !== 1 && $tipoComprobante !== 19) {
            if ($fechaServicioDesde === null || $fechaServicioHasta === null || $fechaVencimientoPago === null) {
                throw new InvalidArgumentException(
                    'Un comprobante de servicios necesita fecha de servicio desde, hasta y vencimiento de pago.'
                );
            }

            if ($fechaServicioDesde->format('Y-m-d') > $fechaServicioHasta->format('Y-m-d')) {
                throw new InvalidArgumentException('La fecha de inicio del servicio no puede ser posterior a la de fin.');
            }
        }

        if ($docTipo <= 0) {
            throw new InvalidArgumentException('El tipo de documento del cliente debe ser valido.');
        }

        if (trim($docNro) === '' || preg_match('/^\d{1,20}$/', $docNro) !== 1) {
            throw new InvalidArgumentException('El numero de documento del cliente debe tener solo digitos.');
        }

        if (trim($clienteNombre) === '') {
            throw new InvalidArgumentException('El nombre del cliente es obligatorio.');
        }

        if ($condicionIvaReceptorId <= 0) {
            throw new InvalidArgumentException('La condicion de IVA del receptor es obligatoria y debe ser valida.');
        }

        if (preg_match('/^[A-Za-z0-9]{1,10}$/', $moneda) !== 1) {
            throw new InvalidArgumentException('La moneda debe ser un codigo valido (por ejemplo PES o DOL).');
        }

        self::assertImporte('impTotal', $impTotal);
        self::assertImporte('impNeto', $impNeto);
        self::assertImporte('impTotConc', $impTotConc);
        self::assertImporte('impOpEx', $impOpEx);
        self::assertImporte('impIva', $impIva);
        self::assertImporte('impTrib', $impTrib);
        self::assertCotizacion($cotizacion);

        if ($tipoComprobante === 19) {
            if ($exportacion === null) {
                throw new InvalidArgumentException('La Factura E necesita los datos de exportacion.');
            }

            if ($moneda !== 'DOL') {
                throw new InvalidArgumentException('La Factura E solo se emite en dolares (DOL).');
            }

            if (
                ! self::esCero($impIva)
                || ! self::esCero($impTrib)
                || ! self::esCero($impTotConc)
                || ! self::esCero($impOpEx)
            ) {
                throw new InvalidArgumentException('La Factura E no discrimina IVA ni tributos: esos importes deben ser cero.');
            }

            if (! self::importesIguales($impNeto, $impTotal)) {
                throw new InvalidArgumentException('La Factura E no discrimina IVA: el neto debe ser igual al total.');
            }

            if ($alicuotasIva !== [] || $tributos !== []) {
                throw new InvalidArgumentException('La Factura E no envia alicuotas de IVA ni tributos.');
            }
        } elseif ($exportacion !== null) {
            throw new InvalidArgumentException('Los datos de exportacion solo aplican a una Factura E.');
        }

        foreach ($alicuotasIva as $alicuota) {
            if (! isset($alicuota['id'], $alicuota['baseImponible'], $alicuota['importe'])) {
                throw new InvalidArgumentException('Cada alicuota de IVA debe traer id, baseImponible e importe.');
            }

            self::assertImporte('baseImponible de la alicuota de IVA', (string) $alicuota['baseImponible']);
            self::assertImporte('importe de la alicuota de IVA', (string) $alicuota['importe']);
        }

        foreach ($tributos as $tributo) {
            if (! isset($tributo['id'], $tributo['descripcion'], $tributo['baseImponible'], $tributo['alicuota'], $tributo['importe'])) {
                throw new InvalidArgumentException('Cada tributo debe traer id, descripcion, baseImponible, alicuota e importe.');
            }

            self::assertImporte('baseImponible del tributo', (string) $tributo['baseImponible']);
            self::assertImporte('importe del tributo', (string) $tributo['importe']);
            self::assertCotizacion((string) $tributo['alicuota']);
        }
    }

    /**
     * Importe monetario: string decimal con exactamente dos decimales, sin
     * signo. `"12.3"`, `"12.345"`, `"abc"` y `"-1.00"` son invalidos.
     */
    private static function assertImporte(string $campo, string $valor): void
    {
        if (preg_match('/^\d+\.\d{2}$/', $valor) !== 1) {
            throw new InvalidArgumentException(
                'El importe ' . $campo . ' debe ser un string decimal con dos decimales y sin signo.'
            );
        }
    }

    /** Cotizacion o alicuota: string decimal positivo, sin exigir dos decimales. */
    private static function assertCotizacion(string $valor): void
    {
        if (preg_match('/^\d+(\.\d{1,6})?$/', $valor) !== 1 || preg_match('/^0+(\.0+)?$/', $valor) === 1) {
            throw new InvalidArgumentException('La cotizacion debe ser un string decimal positivo.');
        }
    }

    private static function esCero(string $valor): bool
    {
        return preg_match('/^0+\.0{2}$/', $valor) === 1;
    }

    private static function importesIguales(string $a, string $b): bool
    {
        [$enteroA, $decimalesA] = explode('.', $a, 2);
        [$enteroB, $decimalesB] = explode('.', $b, 2);
        $enteroA = ltrim($enteroA, '0');
        $enteroB = ltrim($enteroB, '0');

        return ($enteroA === '' ? '0' : $enteroA) === ($enteroB === '' ? '0' : $enteroB)
            && $decimalesA === $decimalesB;
    }
}
