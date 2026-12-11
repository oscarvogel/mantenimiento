<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\PrecioUnitario;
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
            $descripcion = trim($linea->descripcion);

            if ($descripcion === '') {
                throw new DomainException('El renglón ' . $numero . ' necesita una descripción.');
            }

            if (trim($linea->cantidad) === '') {
                throw new DomainException('El renglón ' . $numero . ' necesita una cantidad.');
            }

            if (trim($linea->precioUnitario) === '') {
                throw new DomainException('El renglón ' . $numero . ' necesita un precio unitario.');
            }

            try {
                Cantidad::desdeString($linea->cantidad);
                PrecioUnitario::desdeString($linea->precioUnitario);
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
                cantidad: $linea->cantidad,
                precioUnitario: $linea->precioUnitario,
                alicuotaIvaId: $alicuota['id'],
                alicuotaIvaPorcentaje: $alicuota['porcentaje'],
            );
        }

        $moneda = strtoupper(trim($input->moneda));
        if (! in_array($moneda, ['PES', 'DOL', 'EUR'], true)) {
            throw new DomainException('Elegí una moneda válida para el comprobante.');
        }

        $cotizacion = trim($input->cotizacion);
        if ($moneda === 'PES' || $cotizacion === '') {
            $cotizacion = '1.0000';
        }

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
        );
    }
}
