<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\DocumentoFiscal;
use App\Domain\Facturacion\TextoEnriquecido;
use DomainException;

/**
 * Arma el DTO que viaja a ARCA a partir del agregado Comprobante y los datos
 * fiscales del receptor.
 *
 * Es la única traducción de Comprobante a ComprobanteParaAutorizar: la usan la
 * emisión original y el reintento para que el pedido reenviado conserve la
 * misma referencia, fecha, tipo, punto de venta e importes que el original.
 */
final class ArmadorComprobanteParaAutorizar
{
    /**
     * Valida y resuelve el receptor del comprobante dentro de la empresa.
     *
     * @return array{0:string,1:int,2:DocumentoFiscal}
     */
    public function resolverReceptor(ClienteFiscal $cliente, int $tipoComprobante): array
    {
        $esExportacion = $tipoComprobante === 19;

        if ($esExportacion) {
            $condicionIva = $cliente->condicionIvaReceptorId;
            if ($condicionIva === null || $condicionIva <= 0) {
                throw new DomainException(
                    'El cliente no tiene condición de IVA. Completá sus datos fiscales antes de facturar.'
                );
            }

            if ($condicionIva !== 9) {
                throw new DomainException(
                    'La Factura E solo se emite a clientes del exterior (condición de IVA "Cliente del Exterior").'
                );
            }

            try {
                $documento = DocumentoFiscal::desde(
                    $cliente->identificacionFiscalTipo,
                    $cliente->identificacionFiscal,
                );
            } catch (DomainException) {
                $documento = DocumentoFiscal::desde(99, '0');
            }
        } else {
            $documento = DocumentoFiscal::desde(
                $cliente->identificacionFiscalTipo,
                $cliente->identificacionFiscal,
            );

            $condicionIva = $cliente->condicionIvaReceptorId;
            if ($condicionIva === null || $condicionIva <= 0) {
                throw new DomainException(
                    'El cliente no tiene condición de IVA. Completá sus datos fiscales antes de facturar.'
                );
            }
        }

        return [$cliente->nombre, $condicionIva, $documento];
    }

    /** Arma el pedido a ARCA resolviendo primero el receptor del cliente. */
    public function desde(Comprobante $comprobante, ClienteFiscal $cliente): ComprobanteParaAutorizar
    {
        [$clienteNombre, $condicionIva, $documento] = $this->resolverReceptor(
            $cliente,
            $comprobante->tipoComprobante(),
        );

        return $this->armar($comprobante, $clienteNombre, $condicionIva, $documento);
    }

    public function armar(
        Comprobante $comprobante,
        string $clienteNombre,
        int $condicionIvaReceptorId,
        DocumentoFiscal $documento,
    ): ComprobanteParaAutorizar {
        $alicuotas = [];
        $exportacion = null;

        if ($comprobante->tipoComprobante() === 19) {
            $datosExportacion = $comprobante->exportacion();
            if ($datosExportacion === null) {
                throw new DomainException('La Factura E necesita los datos de exportación.');
            }

            $items = [];
            foreach ($comprobante->renglones() as $renglon) {
                $umed = $renglon->umed();
                if ($umed === null || $umed <= 0) {
                    throw new DomainException(
                        'El renglón ' . $renglon->secuencia() . ' necesita la unidad de medida de exportación.'
                    );
                }

                $items[] = [
                    'descripcion' => TextoEnriquecido::desde($renglon->descripcion())->textoPlano(),
                    'cantidad' => $renglon->cantidad()->valor(),
                    'precioUnitario' => $renglon->precioUnitario()->valor(),
                    'umed' => $umed,
                    'codigo' => $renglon->codigoExportacion(),
                    'bonificacion' => $renglon->bonificacion()->valor(),
                ];
            }

            $exportacion = new ExportacionParaAutorizar(
                tipoExpo: $datosExportacion->tipoExpo(),
                dstCmp: $datosExportacion->dstCmp(),
                domicilioCliente: $datosExportacion->domicilioCliente(),
                cuitPaisCliente: $datosExportacion->cuitPaisCliente(),
                idImpositivo: $datosExportacion->idImpositivo(),
                formaPago: $datosExportacion->formaPago(),
                incoterms: $datosExportacion->incoterms(),
                incotermsDs: $datosExportacion->incotermsDs(),
                idiomaCbte: $datosExportacion->idiomaCbte(),
                fechaPago: $datosExportacion->fechaPago()?->format('Ymd'),
                permisoExistente: $datosExportacion->permisoExistente() ?? '',
                items: $items,
                dstCmpNombre: $datosExportacion->dstCmpNombre(),
            );
        } else {
            foreach ($comprobante->calculoNetos()->alicuotas as $alicuota) {
                if ($alicuota->alicuotaIvaId === null) {
                    throw new DomainException('La alícuota de IVA del renglón no tiene un identificador de catálogo.');
                }

                if ($alicuota->codigoArca === null || $alicuota->codigoArca <= 0) {
                    throw new DomainException(
                        'La alícuota de IVA del comprobante no tiene código de ARCA configurado. '
                        . 'Cargá las alícuotas estándar de ARCA en Configuración de facturación.'
                    );
                }

                $alicuotas[] = [
                    // ARCA (WSFEv1) recibe el código del catálogo de alícuotas
                    // (3 = 0 %, 5 = 21 %, ...), nunca el id interno de la empresa.
                    'id' => $alicuota->codigoArca,
                    'baseImponible' => $alicuota->baseImponible->valor(),
                    'importe' => $alicuota->importe->valor(),
                ];
            }
        }

        return new ComprobanteParaAutorizar(
            companyId: $comprobante->empresaId(),
            tipoComprobante: $comprobante->tipoComprobante(),
            puntoVenta: $comprobante->puntoVenta(),
            fecha: $comprobante->fecha(),
            externalReference: $comprobante->referenciaExterna()->valor(),
            clienteNombre: $clienteNombre,
            condicionIvaReceptorId: $condicionIvaReceptorId,
            impTotal: $comprobante->impTotal()->valor(),
            impNeto: $comprobante->impNeto()->valor(),
            concepto: $comprobante->concepto(),
            docTipo: $documento->tipo(),
            docNro: $documento->numero(),
            moneda: $comprobante->moneda(),
            cotizacion: $comprobante->cotizacion(),
            impTotConc: $comprobante->impTotConc()->valor(),
            impOpEx: $comprobante->impOpEx()->valor(),
            impIva: $comprobante->impIva()->valor(),
            impTrib: $comprobante->impTrib()->valor(),
            alicuotasIva: $alicuotas,
            fechaServicioDesde: $comprobante->fechaServicioDesde(),
            fechaServicioHasta: $comprobante->fechaServicioHasta(),
            fechaVencimientoPago: $comprobante->fechaVencimientoPago(),
            exportacion: $exportacion,
        );
    }
}
