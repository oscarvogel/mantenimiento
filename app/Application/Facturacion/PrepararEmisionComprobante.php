<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\Decimal;
use App\Domain\Facturacion\PrecioUnitario;
use App\Domain\Facturacion\TextoEnriquecido;
use DomainException;

/**
 * Convierte los datos de la pantalla en el comando de emisión.
 *
 * Es el punto donde la alícuota de IVA se resuelve contra
 * `facturacion_referencias_contables` de la empresa: el navegador solo manda
 * el id, nunca el porcentaje. Así un cliente no puede inyectar una alícuota
 * distinta a la configurada. También valida lo que la pantalla podría mandar
 * mal (tipo, renglones vacíos, descripción vacía) con mensajes humanos antes
 * de crear el borrador.
 */
final class PrepararEmisionComprobante
{
    public function __construct(private readonly ComprobanteReadModel $readModel)
    {
    }

    public function execute(ActorContext $actor, ComprobanteEmisionInput $input): EmitirComprobanteCommand
    {
        $companyId = FacturacionAccess::emit($actor);

        if (! in_array($input->tipoComprobante, ComprobanteFilters::TIPOS_EMITIBLES, true)) {
            throw new DomainException('Elegí un tipo de comprobante válido: Factura A, B o C.');
        }

        if ($input->puntoVenta < 1 || $input->puntoVenta > 9999) {
            throw new DomainException('El punto de venta debe estar entre 1 y 9999.');
        }

        if (! in_array($input->concepto, [1, 2, 3], true)) {
            throw new DomainException('Elegí un concepto válido para el comprobante.');
        }

        if (trim($input->referenciaExterna) === '') {
            throw new DomainException('El formulario perdió la referencia de envío. Volvé a abrirlo para emitir.');
        }

        if ($input->renglones === []) {
            throw new DomainException('Agregá al menos un renglón al comprobante.');
        }

        $renglones = [];
        foreach (array_values($input->renglones) as $indice => $linea) {
            $numero = $indice + 1;
            $textoDescripcion = TextoEnriquecido::desde($linea->descripcion);

            if ($textoDescripcion->esVacio()) {
                throw new DomainException('El renglón ' . $numero . ' necesita una descripción.');
            }

            if ($textoDescripcion->longitud() > TextoEnriquecido::MAX_CARACTERES) {
                throw new DomainException('La descripción del renglón ' . $numero . ' admite hasta 5000 caracteres.');
            }

            $descripcion = $textoDescripcion->html();

            if (trim($linea->cantidad) === '') {
                throw new DomainException('El renglón ' . $numero . ' necesita una cantidad.');
            }

            if (trim($linea->precioUnitario) === '') {
                throw new DomainException('El renglón ' . $numero . ' necesita un precio unitario.');
            }

            try {
                $cantidad = NormalizadorDecimal::normalizar($linea->cantidad, 4, 'cantidad');
                $precioUnitario = NormalizadorDecimal::normalizar($linea->precioUnitario, 4, 'precio unitario');
                Cantidad::desdeString($cantidad);
                PrecioUnitario::desdeString($precioUnitario);
            } catch (DomainException $exception) {
                throw new DomainException('Renglón ' . $numero . ': ' . $exception->getMessage());
            }

            if ($linea->alicuotaIvaId <= 0) {
                throw new DomainException('El renglón ' . $numero . ' necesita una alícuota de IVA.');
            }

            $alicuota = $this->readModel->alicuota($companyId, $linea->alicuotaIvaId);
            if ($alicuota === null) {
                throw new DomainException('La alícuota de IVA del renglón ' . $numero . ' no está disponible para la empresa.');
            }

            // Los comprobantes clase C no discriminan IVA: el importe ya está
            // incluido en el precio. ARCA rechaza el objeto Iva (error 10071),
            // por eso la pantalla solo admite la alícuota 0 % en estos tipos.
            if (in_array($input->tipoComprobante, [11, 12, 13], true) && $alicuota['porcentaje'] !== '0.000') {
                throw new DomainException(
                    'Los comprobantes clase C no discriminan IVA: el renglón ' . $numero . ' debe usar la alícuota 0 %.'
                );
            }

            $renglones[] = new DetalleComprobanteInput(
                descripcion: $descripcion,
                cantidad: $cantidad,
                precioUnitario: $precioUnitario,
                alicuotaIvaId: $alicuota['id'],
                alicuotaIvaPorcentaje: $alicuota['porcentaje'],
                alicuotaIvaCodigoArca: $alicuota['codigo_arca'],
            );
        }

        $observaciones = null;
        if ($input->observaciones !== null) {
            $textoObservaciones = TextoEnriquecido::desde($input->observaciones);
            if ($textoObservaciones->longitud() > TextoEnriquecido::MAX_CARACTERES) {
                throw new DomainException('Las observaciones admiten hasta 5000 caracteres.');
            }
            $observaciones = $textoObservaciones->esVacio() ? null : $textoObservaciones->html();
        }

        $moneda = strtoupper(trim($input->moneda));
        if (! in_array($moneda, ['PES', 'DOL', 'EUR'], true)) {
            throw new DomainException('Elegí una moneda válida para el comprobante.');
        }

        $cotizacion = trim($input->cotizacion);
        if ($cotizacion === '') {
            if ($moneda !== 'PES') {
                throw new DomainException('Ingresá el tipo de cambio (cotización) del comprobante.');
            }
            $cotizacion = '1.0000';
        } else {
            $cotizacion = NormalizadorDecimal::normalizar($cotizacion, 4, 'cotización');
            if (Decimal::parse($cotizacion, 4, 'cotización') <= 0) {
                throw new DomainException('La cotización del comprobante debe ser mayor que cero.');
            }
            if ($moneda !== 'PES' && $cotizacion === '1.0000') {
                throw new DomainException(
                    'El tipo de cambio (cotización) no puede quedar en 1,0000 para moneda extranjera: ingresá el valor real.'
                );
            }
        }

        [$fechaServicioDesde, $fechaServicioHasta, $fechaVencimientoPago] = $this->fechasDeServicio($input);

        return new EmitirComprobanteCommand(
            clienteId: $input->clienteId,
            tipoComprobante: $input->tipoComprobante,
            puntoVenta: $input->puntoVenta,
            fecha: $input->fecha,
            referenciaExterna: trim($input->referenciaExterna),
            renglones: $renglones,
            concepto: $input->concepto,
            moneda: $moneda,
            cotizacion: $cotizacion,
            fechaServicioDesde: $fechaServicioDesde,
            fechaServicioHasta: $fechaServicioHasta,
            fechaVencimientoPago: $fechaVencimientoPago,
            observaciones: $observaciones,
        );
    }

    /**
     * ARCA exige el período del servicio y el vencimiento del pago cuando el
     * concepto es 2 o 3 (rechazo 10049). Con concepto 1 no se envían. El
     * servidor vuelve a validar todo: el navegador no es la fuente de verdad.
     *
     * @return array{0:?DateTimeImmutable,1:?DateTimeImmutable,2:?DateTimeImmutable}
     */
    private function fechasDeServicio(ComprobanteEmisionInput $input): array
    {
        if ($input->concepto === 1) {
            return [null, null, null];
        }

        if ($input->fechaServicioDesde === null) {
            throw new DomainException('Indicá desde cuándo se prestó el servicio.');
        }

        if ($input->fechaServicioHasta === null) {
            throw new DomainException('Indicá hasta cuándo se prestó el servicio.');
        }

        if ($input->fechaVencimientoPago === null) {
            throw new DomainException('Indicá la fecha de vencimiento del pago.');
        }

        if ($input->fechaServicioDesde->format('Y-m-d') > $input->fechaServicioHasta->format('Y-m-d')) {
            throw new DomainException('La fecha de inicio del servicio no puede ser posterior a la de fin.');
        }

        if ($input->fechaVencimientoPago->format('Y-m-d') < $input->fecha->format('Y-m-d')) {
            throw new DomainException('El vencimiento del pago no puede ser anterior a la fecha del comprobante.');
        }

        return [$input->fechaServicioDesde, $input->fechaServicioHasta, $input->fechaVencimientoPago];
    }
}
