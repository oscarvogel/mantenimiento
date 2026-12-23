<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ArcaGateway;
use App\Application\Facturacion\Port\ClienteFiscalReader;
use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Application\Facturacion\Port\EmisorFiscalReader;
use App\Application\Facturacion\Port\FacturacionClock;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\AlicuotaIva;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\DetalleComprobante;
use App\Domain\Facturacion\DocumentoFiscal;
use App\Domain\Facturacion\Exportacion;
use App\Domain\Facturacion\Importe;
use App\Domain\Facturacion\PrecioUnitario;
use App\Domain\Facturacion\ReferenciaExterna;
use App\Domain\Facturacion\TextoEnriquecido;
use DomainException;
use Throwable;

/**
 * Emite un comprobante de venta de punta a punta contra el puerto
 * `ArcaGateway`, en una sola unidad de trabajo.
 *
 * Circuito:
 *  1. Si la referencia externa ya existe en la empresa, devuelve el
 *     comprobante existente con su estado. Es la idempotencia y se comprueba
 *     antes que nada para que un reintento no dependa de datos que pudieron
 *     cambiar después de la primera emisión.
 *  2. Resuelve el cliente dentro de la empresa y valida sus datos fiscales.
 *     Sin CUIT/DNI válido y sin condición de IVA no hay receptor (D4).
 *  3. Crea el borrador y lo persiste con sus renglones.
 *  4. Llama a ARCA. Autorizado guarda número, CAE y vencimiento; rechazado,
 *     pendiente y error se guardan como resultado, sin excepción.
 *  5. Ante `ArcaUnavailableException` el estado es incierto: se guarda como
 *     pendiente y se consulta por la misma referencia. Nunca se reemite con
 *     otra referencia mientras el estado sea incierto.
 */
final class EmitirComprobante
{
    public function __construct(
        private readonly ComprobanteRepository $comprobantes,
        private readonly ClienteFiscalReader $clientes,
        private readonly FacturacionUnitOfWork $unitOfWork,
        private readonly FacturacionClock $clock,
        private readonly ArcaGateway $arca,
        private readonly AplicadorResultadoArca $aplicador,
        private readonly ?EmisorFiscalReader $emisoresFiscales = null,
        private readonly ?FacturacionConnectionStore $conexiones = null,
    ) {
    }

    public function execute(ActorContext $actor, EmitirComprobanteCommand $command): ComprobanteEmitido
    {
        $companyId = $this->companyId($actor);

        return $this->unitOfWork->transactional(function () use ($companyId, $command): ComprobanteEmitido {
            $referencia = ReferenciaExterna::desde($command->referenciaExterna);

            $existente = $this->comprobantes->findByExternalReference($companyId, $referencia->valor());
            if ($existente !== null) {
                return $this->aplicador->resumen($existente, true);
            }

            $cliente = $this->clientes->find($companyId, $command->clienteId);
            if ($cliente === null) {
                throw new DomainException('El cliente no existe o no pertenece a la empresa.');
            }

            $esExportacion = $command->tipoComprobante === 19;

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

            $exportacion = $esExportacion
                ? $this->exportacionDesde($command, $cliente)
                : null;

            if (! $esExportacion && $command->exportacion !== null) {
                throw new DomainException('Los datos de exportación solo aplican a una Factura E.');
            }

            $renglones = [];
            $secuencia = 0;
            foreach ($command->renglones as $linea) {
                $secuencia++;
                try {
                    $cantidad = NormalizadorDecimal::normalizar($linea->cantidad, 4, 'cantidad');
                    $precioUnitario = NormalizadorDecimal::normalizar($linea->precioUnitario, 4, 'precio unitario');
                } catch (DomainException $exception) {
                    throw new DomainException('Renglón ' . $secuencia . ': ' . $exception->getMessage());
                }

                $bonificacionRaw = trim((string) ($linea->bonificacion ?? ''));
                if ($bonificacionRaw === '') {
                    $bonificacion = Importe::cero();
                } else {
                    try {
                        $bonificacion = Importe::desdeString(
                            NormalizadorDecimal::normalizar($bonificacionRaw, 2, 'bonificación')
                        );
                    } catch (DomainException $exception) {
                        throw new DomainException('Renglón ' . $secuencia . ': ' . $exception->getMessage());
                    }
                }

                $alicuota = $esExportacion
                    ? new AlicuotaIva(
                        null,
                        $linea->alicuotaIvaPorcentaje !== '' ? $linea->alicuotaIvaPorcentaje : '0.000',
                        3,
                    )
                    : new AlicuotaIva(
                        $linea->alicuotaIvaId,
                        $linea->alicuotaIvaPorcentaje,
                        $linea->alicuotaIvaCodigoArca,
                    );

                $renglones[] = new DetalleComprobante(
                    $secuencia,
                    $linea->descripcion,
                    Cantidad::desdeString($cantidad),
                    PrecioUnitario::desdeString($precioUnitario),
                    $alicuota,
                    $linea->equipoId,
                    umed: $linea->umed,
                    codigoExportacion: $linea->codigoExportacion,
                    bonificacion: $bonificacion,
                );
            }

            $comprobante = Comprobante::crearBorrador(
                $companyId,
                $command->clienteId,
                $command->tipoComprobante,
                $command->puntoVenta,
                $referencia,
                $command->fecha,
                $command->concepto,
                $renglones,
                $command->moneda,
                NormalizadorDecimal::normalizar($command->cotizacion, 4, 'cotización'),
                $command->fechaServicioDesde,
                $command->fechaServicioHasta,
                $command->fechaVencimientoPago,
                $command->observaciones,
                $exportacion,
            );

            try {
                $this->comprobantes->createDraft($comprobante, $this->emisorSnapshot($companyId));
            } catch (Throwable $error) {
                // Carrera de idempotencia: otra emisión con la misma
                // referencia ganó el índice único. Se devuelve la que quedó.
                $existente = $this->comprobantes->findByExternalReference($companyId, $referencia->valor());
                if ($existente !== null) {
                    return $this->aplicador->resumen($existente, true);
                }

                throw $error;
            }

            try {
                $resultado = $this->arca->authorize(
                    $this->paraAutorizar($comprobante, $cliente->nombre, $condicionIva, $documento)
                );
            } catch (ArcaUnavailableException) {
                $comprobante->marcarPendiente(
                    null,
                    'El portal de facturación no respondió: el estado de la emisión es incierto. Consultá el estado por la referencia antes de reintentar.',
                    $this->clock->now(),
                );
                $this->comprobantes->save($comprobante);

                return $this->resolverIncertidumbre($companyId, $comprobante);
            }

            $this->aplicador->aplicar($comprobante, $resultado, $this->clock->now());
            $this->comprobantes->save($comprobante);

            return $this->aplicador->resumen($comprobante);
        });
    }

    /**
     * Congela el emisor al crear el borrador.
     *
     * Si la empresa no tiene datos fiscales cargados, devuelve un snapshot
     * vacío: la emisión no se bloquea. El PDF de reimpresión explica qué datos
     * faltan. El CUIT del certificado sale de la conexión de facturación y es
     * el que usa el QR, distinto del CUIT legal que muestra el encabezado.
     *
     * @return array<string,string|int|null>
     */
    private function emisorSnapshot(int $companyId): array
    {
        if ($this->emisoresFiscales === null) {
            return [];
        }

        $emisor = $this->emisoresFiscales->find($companyId);
        if ($emisor === null) {
            return [];
        }

        $cuitCertificado = $this->conexiones?->forCompany($companyId)?->cuitEmisor;

        return $emisor->snapshot($cuitCertificado);
    }

    private function resolverIncertidumbre(int $companyId, Comprobante $comprobante): ComprobanteEmitido
    {
        try {
            $resultado = $this->arca->statusByReference($companyId, $comprobante->referenciaExterna()->valor());
        } catch (ArcaUnavailableException|ArcaConfigurationException) {
            // El comprobante queda pendiente: la emisión pudo haber llegado y
            // perderla sería peor que mostrarla como incierta.
            return $this->aplicador->resumen($comprobante);
        }

        if ($this->aplicador->aplicar($comprobante, $resultado, $this->clock->now())) {
            $this->comprobantes->save($comprobante);
        }

        return $this->aplicador->resumen($comprobante);
    }

    private function exportacionDesde(EmitirComprobanteCommand $command, ClienteFiscal $cliente): Exportacion
    {
        $exportacion = $command->exportacion;
        if ($exportacion === null) {
            throw new DomainException('La Factura E necesita los datos de exportación.');
        }

        $paisCodigo = trim((string) ($cliente->paisExportacionCodigo ?? ''));
        if ($paisCodigo === '' || preg_match('/^\d+$/', $paisCodigo) !== 1 || (int) $paisCodigo <= 0) {
            throw new DomainException(
                'El cliente del exterior no tiene país destino configurado. Completá sus datos de exportación en el padrón de clientes.'
            );
        }

        $domicilio = trim((string) ($cliente->domicilioExportacion ?? ''));
        if ($domicilio === '') {
            $domicilio = trim((string) ($cliente->direccion ?? ''));
        }
        if ($domicilio === '') {
            throw new DomainException(
                'El cliente del exterior no tiene domicilio configurado. Completá sus datos de exportación en el padrón de clientes.'
            );
        }

        $paisNombre = trim((string) ($cliente->paisExportacionNombre ?? ''));
        $cuitPais = trim((string) ($cliente->cuitPaisCliente ?? ''));
        $idImpositivo = trim((string) ($cliente->idImpositivoExtranjero ?? ''));
        if ($idImpositivo === '') {
            $idImpositivo = trim((string) ($cliente->identificacionFiscal ?? ''));
        }

        return Exportacion::desde(
            tipoExpo: $exportacion->tipoExpo,
            dstCmp: (int) $paisCodigo,
            dstCmpNombre: $paisNombre === '' ? null : $paisNombre,
            domicilioCliente: $domicilio,
            cuitPaisCliente: $cuitPais === '' ? null : $cuitPais,
            idImpositivo: $idImpositivo === '' ? null : $idImpositivo,
            formaPago: $exportacion->formaPago,
            incoterms: $exportacion->incoterms,
            incotermsDs: $exportacion->incotermsDs,
            idiomaCbte: $exportacion->idiomaCbte,
            fechaPago: $exportacion->fechaPago,
            permisoExistente: $exportacion->permisoExistente,
            fechaComprobante: $command->fecha,
        );
    }

    private function paraAutorizar(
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

    private function companyId(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($companyId === null || $companyId <= 0) {
            throw new DomainException(
                'La facturación requiere un usuario de una empresa; un superadministrador global no emite comprobantes.'
            );
        }

        return $companyId;
    }
}
