<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Decimal;
use DomainException;

/**
 * Arma el prellenado del formulario de emisión a partir de tramos de un viaje.
 *
 * La acción del viaje abre el formulario de H3a con todo cargado: cliente,
 * tipo, renglones (uno por tramo), moneda y cotización del comprobante. Si
 * todos los tramos elegidos están cargados en USD o EUR, comparten la misma
 * cotización (normalizada half-up a 4 decimales) y tienen flete en esa moneda,
 * el comprobante se prellena en dólares (`DOL`) o euros (`EUR`) con esos
 * importes. En cualquier otro caso se factura en pesos (`PES`, cotización
 * `1.0000`) con el equivalente en pesos de cada tramo. El operador puede
 * modificar todo; la validación se repite en `EmitirFacturaDeViaje`, porque el
 * formulario es editable y el navegador no es una fuente de verdad.
 *
 * Reglas:
 * - Todos los tramos deben ser de la empresa y del viaje del actor.
 * - Deben estar cerrados, no anulados, sin vínculo vigente, con flete en pesos
 *   y con datos fiscales del cliente.
 * - Todos deben compartir el mismo cliente: se factura uno por cliente.
 * - La alícuota sugerida es 0 % para Factura C y 21 % para A/B; el operador la
 *   puede cambiar en el formulario.
 */
final class PrepararFacturaDeViajeForm
{
    /** Código de ARCA de la alícuota 0 %. */
    private const ARCA_IVA_CERO = 3;

    /** Código de ARCA de la alícuota 21 %. */
    private const ARCA_IVA_VEINTIUNO = 5;

    public function __construct(
        private readonly TramoFacturableReader $tramos,
        private readonly ComprobanteReadModel $readModel,
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, int $viajeId, array $tramoIds): array
    {
        $companyId = FacturacionAccess::emit($actor);
        $this->requireTripPermission($actor);

        if ($viajeId <= 0) {
            throw new DomainException('El viaje indicado no es válido.');
        }

        $ids = $this->normalizarIds($tramoIds);
        if ($ids === []) {
            throw new DomainException('Elegí al menos un tramo para facturar.');
        }

        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $todos = $this->tramos->tramosDeViaje($companyId, $viajeId, $branchIds);
        $elegidos = $this->seleccionar($todos, $ids);
        $this->validarConjunto($elegidos);

        $primero = $elegidos[0];
        $tipo = 11;
        $alicuotaId = $this->alicuotaSugerida($companyId, $tipo);
        $fecha = date('Y-m-d');
        [$servicioDesde, $servicioHasta] = $this->periodoDeServicio($elegidos, $fecha);

        [$moneda, $cotizacion] = $this->monedaYCotizacion($elegidos);

        $renglones = [];
        foreach ($elegidos as $tramo) {
            $renglones[] = [
                'descripcion' => $tramo->descripcion($tramo->viajeNumero, $tramo->orden),
                'cantidad' => '1.0000',
                'precio_unitario' => $tramo->montoFacturable($moneda),
                'alicuota_iva_id' => $alicuotaId,
                'tramo_id' => $tramo->tramoId,
            ];
        }

        return [
            'viaje_id' => $viajeId,
            'viaje_numero' => $primero->viajeNumero,
            'tramos' => array_map(static fn (TramoFacturable $tramo): int => $tramo->tramoId, $elegidos),
            'cliente_id' => $primero->clienteId,
            'cliente_nombre' => $primero->clienteNombre,
            'cliente_documento' => $primero->documento,
            'tipo_comprobante' => $tipo,
            'punto_venta' => 1,
            'concepto' => 2,
            'fecha' => $fecha,
            'fecha_servicio_desde' => $servicioDesde,
            'fecha_servicio_hasta' => $servicioHasta,
            'fecha_vencimiento_pago' => $fecha,
            'moneda' => $moneda,
            'cotizacion' => $cotizacion,
            'renglones' => $renglones,
            'total_neto' => $this->sumarNeto($elegidos, $moneda),
            'netos_por_moneda' => $this->netosPorMoneda($elegidos),
        ];
    }

    private function requireTripPermission(ActorContext $actor): void
    {
        if (! $actor->hasPermission('viajes.ver')) {
            throw new DomainException('No tenés permiso para consultar el viaje del que querés facturar.');
        }
    }

    /**
     * @param array<int, TramoFacturable> $todos
     * @param list<int> $ids
     * @return list<TramoFacturable>
     */
    private function seleccionar(array $todos, array $ids): array
    {
        $elegidos = [];
        foreach ($ids as $id) {
            if (! isset($todos[$id])) {
                throw new DomainException('Uno de los tramos elegidos no existe, no pertenece al viaje o fue anulado.');
            }
            $elegidos[] = $todos[$id];
        }

        usort($elegidos, static fn (TramoFacturable $a, TramoFacturable $b): int => $a->orden <=> $b->orden);

        return $elegidos;
    }

    /** @param list<TramoFacturable> $elegidos */
    private function validarConjunto(array $elegidos): void
    {
        $clientes = [];
        foreach ($elegidos as $tramo) {
            if (! $tramo->puedeFacturar) {
                throw new DomainException(
                    'El tramo ' . $tramo->orden . ' no se puede facturar: ' . ($tramo->motivoBloqueo ?? 'revisá sus datos.')
                );
            }
            $clientes[(int) $tramo->clienteId] = true;
        }

        if (count($clientes) > 1) {
            throw new DomainException('Los tramos elegidos son de clientes distintos: facturá un cliente por comprobante.');
        }
    }

    private function alicuotaSugerida(int $companyId, int $tipo): int
    {
        $codigo = in_array($tipo, [11, 12, 13], true) ? self::ARCA_IVA_CERO : self::ARCA_IVA_VEINTIUNO;
        $alicuotas = $this->readModel->alicuotas($companyId);
        foreach ($alicuotas as $alicuota) {
            if ((int) $alicuota['codigo_arca'] === $codigo) {
                return (int) $alicuota['id'];
            }
        }

        return $alicuotas === [] ? 0 : (int) $alicuotas[0]['id'];
    }

    /**
     * Moneda y cotización del comprobante a partir de los tramos elegidos.
     *
     * Solo se factura en dólares o euros si todos los tramos comparten la misma
     * moneda soportada (`USD` → `DOL`, `EUR` → `EUR`), tienen flete en esa
     * moneda y la misma cotización (normalizada half-up a 4 decimales). En
     * cualquier otro caso, el comprobante va en pesos con su equivalente.
     *
     * @param list<TramoFacturable> $tramos
     * @return array{0:string,1:string}
     */
    private function monedaYCotizacion(array $tramos): array
    {
        $moneda = null;
        $monedaArca = null;
        $cotizacionNormalizada = null;

        foreach ($tramos as $tramo) {
            if ($moneda === null) {
                $moneda = $tramo->moneda;
                $monedaArca = $tramo->monedaArca();
            } elseif ($moneda !== $tramo->moneda) {
                return ['PES', '1.0000'];
            }

            if (! in_array($monedaArca, ['DOL', 'EUR'], true)) {
                return ['PES', '1.0000'];
            }

            try {
                $flete = Decimal::parse($tramo->fleteFacturacion, 4, 'flete de facturación del tramo');
                $cotizacion = Decimal::parse($tramo->cotizacion, 6, 'cotización');
                $normalizada = Decimal::rescale($cotizacion, 6, 4);
            } catch (DomainException) {
                return ['PES', '1.0000'];
            }

            if ($flete <= 0 || $normalizada <= 0) {
                return ['PES', '1.0000'];
            }

            if ($cotizacionNormalizada === null) {
                $cotizacionNormalizada = $normalizada;
            } elseif ($cotizacionNormalizada !== $normalizada) {
                return ['PES', '1.0000'];
            }
        }

        if ($monedaArca === null || $cotizacionNormalizada === null) {
            return ['PES', '1.0000'];
        }

        return [$monedaArca, Decimal::format($cotizacionNormalizada, 4)];
    }

    /** @param list<TramoFacturable> $tramos */
    private function sumarNeto(array $tramos, string $monedaComprobante): string
    {
        $total = 0;
        foreach ($tramos as $tramo) {
            $total += Decimal::parse($tramo->importeNeto($monedaComprobante), 2, 'neto del tramo');
        }

        return Decimal::format($total, 2);
    }

    /**
     * Neto de los tramos por moneda del comprobante: siempre en pesos y, si
     * todos los tramos están en la misma moneda extranjera soportada con
     * flete positivo, también en esa moneda.
     *
     * @param list<TramoFacturable> $tramos
     * @return array<string,string>
     */
    private function netosPorMoneda(array $tramos): array
    {
        $netos = ['PES' => $this->sumarNeto($tramos, 'PES')];

        $moneda = null;
        foreach ($tramos as $tramo) {
            $monedaTramo = $tramo->monedaArca();
            if (! in_array($monedaTramo, ['DOL', 'EUR'], true)) {
                return $netos;
            }

            if ($moneda === null) {
                $moneda = $monedaTramo;
            } elseif ($moneda !== $monedaTramo) {
                return $netos;
            }

            try {
                $flete = Decimal::parse($tramo->fleteFacturacion, 4, 'flete de facturación del tramo');
            } catch (DomainException) {
                return $netos;
            }

            if ($flete <= 0) {
                return $netos;
            }
        }

        if ($moneda !== null) {
            $netos[$moneda] = $this->sumarNeto($tramos, $moneda);
        }

        return $netos;
    }

    /**
     * Período del servicio a facturar: desde la fecha de fin más temprana de
     * los tramos elegidos hasta la más tardía. Solo se facturan tramos
     * cerrados; si alguno no tuviera fecha de fin se usa la fecha del
     * comprobante, que es el respaldo del formulario.
     *
     * @param list<TramoFacturable> $tramos
     * @return array{0:string,1:string}
     */
    private function periodoDeServicio(array $tramos, string $fechaComprobante): array
    {
        $fechas = [];
        foreach ($tramos as $tramo) {
            $fecha = $this->fechaValida($tramo->fechaFin);
            if ($fecha !== null) {
                $fechas[] = $fecha;
            }
        }

        if ($fechas === []) {
            return [$fechaComprobante, $fechaComprobante];
        }

        sort($fechas);

        return [$fechas[0], $fechas[array_key_last($fechas)]];
    }

    private function fechaValida(?string $fecha): ?string
    {
        $fecha = $fecha === null ? '' : substr(trim($fecha), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) !== 1) {
            return null;
        }

        return $fecha;
    }

    /** @return list<int> */
    private function normalizarIds(array $tramoIds): array
    {
        $ids = [];
        foreach ($tramoIds as $id) {
            $valor = (int) $id;
            if ($valor > 0) {
                $ids[$valor] = true;
            }
        }

        return array_keys($ids);
    }
}
