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
use RuntimeException;
use Throwable;

/**
 * Emite un comprobante de venta de punta a punta contra el puerto
 * `ArcaGateway`, en tres pasos.
 *
 * Circuito:
 *  Paso 1, transacción corta:
 *   1. Si la factura viene de un viaje, la primera sentencia bloquea la fila
 *      del viaje (`ReservaDeEmision::bloquear`). Ninguna lectura va antes.
 *   2. Si la referencia externa ya existe en la empresa, devuelve el
 *      comprobante existente con su estado. Es la idempotencia y se comprueba
 *      antes de crear nada. Si hay reserva, completa el vínculo faltante solo
 *      cuando el comprobante está AUTORIZADO o PENDIENTE, sin llamar a ARCA.
 *   3. Resuelve el cliente dentro de la empresa y valida sus datos fiscales,
 *      arma los renglones y `ComprobanteParaAutorizar`: ningún error local
 *      puede aparecer después del commit.
 *   4. Crea el comprobante, reserva los tramos, lo deja PENDIENTE con el
 *      detalle de envío y guarda.
 *  Paso 2, sin transacción abierta: llama a `ArcaGateway::authorize()`. Si
 *  lanza `ArcaUnavailableException`, consulta `statusByReference()` una vez.
 *  `ArcaConfigurationException` en `authorize()` significa que no se emitió
 *  nada: se descarta el comprobante recién creado con su reserva y se
 *  relanza; el reintento con la misma referencia sigue siendo posible.
 *  Paso 3, otra transacción corta: relee con `findForUpdate`; si el barrido ya
 *  resolvió el comprobante devuelve ese resultado; si no, aplica el resultado
 *  y guarda. Si queda RECHAZADO o ERROR libera los tramos en la misma
 *  transacción.
 *
 * Cualquier otra excepción en los pasos 2 o 3 no borra nada: se registra en el
 * log sin datos sensibles y se devuelve el comprobante PENDIENTE con un mensaje
 * que pide consultar el estado y no reemitir.
 */
final class EmitirComprobante
{
    private const MENSAJE_ENVIO = 'Enviado a ARCA: esperando la respuesta.';

    private const MENSAJE_CONSULTAR = 'No se pudo confirmar el resultado de la emisión en el portal. El comprobante quedó pendiente: consultá su estado antes de reintentar y no reemitas con otra referencia.';

    private const MENSAJE_PORTAL_SIN_RESPUESTA = 'El portal de facturación no respondió: el estado de la emisión es incierto. Consultá el estado del comprobante antes de reintentar y no reemitas.';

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

    public function execute(
        ActorContext $actor,
        EmitirComprobanteCommand $command,
        ?ReservaDeEmision $reserva = null,
    ): ComprobanteEmitido {
        $companyId = $this->companyId($actor);
        $referencia = ReferenciaExterna::desde($command->referenciaExterna);

        /** @var array{existente: ?ComprobanteEmitido, comprobanteId: ?int, paraAutorizar: ?ComprobanteParaAutorizar} $preparacion */
        try {
            $preparacion = $this->unitOfWork->transactional(function () use ($companyId, $command, $referencia, $reserva): array {
                if ($reserva !== null) {
                    $reserva->bloquear($companyId);
                }

                $existente = $this->comprobantes->findByExternalReference($companyId, $referencia->valor());
                if ($existente !== null) {
                    return [
                        'existente' => $this->retornarExistente($companyId, $existente, $reserva),
                        'comprobanteId' => null,
                        'paraAutorizar' => null,
                    ];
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

                if ($reserva !== null) {
                    $reserva->validar($companyId, $comprobante);
                }

                $paraAutorizar = $this->paraAutorizar($comprobante, $cliente->nombre, $condicionIva, $documento);

                $this->comprobantes->createDraft($comprobante, $this->emisorSnapshot($companyId));

                $comprobanteId = $comprobante->id();
                if ($comprobanteId === null) {
                    throw new RuntimeException('El comprobante recién creado no tiene identidad persistida.');
                }

                if ($reserva !== null) {
                    $reserva->reservar($companyId, $comprobanteId);
                }

                $comprobante->marcarPendiente(null, self::MENSAJE_ENVIO, $this->clock->now());
                $this->comprobantes->save($comprobante);

                return [
                    'existente' => null,
                    'comprobanteId' => $comprobanteId,
                    'paraAutorizar' => $paraAutorizar,
                ];
            });
        } catch (DomainException $error) {
            throw $error;
        } catch (Throwable $error) {
            // Carrera de idempotencia: otra emisión con la misma referencia
            // ganó el índice único. La transacción anterior ya hizo rollback;
            // se busca en una transacción nueva, que ve la fila confirmada.
            $existente = $this->unitOfWork->transactional(
                function () use ($companyId, $referencia, $reserva): ?ComprobanteEmitido {
                    if ($reserva !== null) {
                        $reserva->bloquear($companyId);
                    }

                    $comprobante = $this->comprobantes->findByExternalReference($companyId, $referencia->valor());

                    return $comprobante === null
                        ? null
                        : $this->retornarExistente($companyId, $comprobante, $reserva);
                },
            );

            if ($existente !== null) {
                return $existente;
            }

            throw $error;
        }

        if ($preparacion['existente'] !== null) {
            return $preparacion['existente'];
        }

        $comprobanteId = (int) $preparacion['comprobanteId'];
        $paraAutorizar = $preparacion['paraAutorizar'];
        if (! $paraAutorizar instanceof ComprobanteParaAutorizar) {
            throw new RuntimeException('La emisión no pudo preparar el comprobante para ARCA.');
        }

        $portalNoRespondio = false;

        try {
            $resultado = $this->arca->authorize($paraAutorizar);
        } catch (ArcaConfigurationException $error) {
            $this->descartarEnvioFallido($companyId, $comprobanteId, $reserva);
            throw $error;
        } catch (ArcaUnavailableException $error) {
            log_message(
                'warning',
                'ARCA no respondió al autorizar el comprobante ' . $comprobanteId . ': ' . get_class($error) . '.',
            );
            $portalNoRespondio = true;

            try {
                $resultado = $this->arca->statusByReference($companyId, $paraAutorizar->externalReference);
            } catch (ArcaConfigurationException|ArcaUnavailableException $errorConsulta) {
                return $this->dejarPendienteParaConsultar(
                    $companyId,
                    $comprobanteId,
                    $paraAutorizar->externalReference,
                    self::MENSAJE_PORTAL_SIN_RESPUESTA,
                    $errorConsulta,
                );
            } catch (Throwable $errorConsulta) {
                return $this->dejarPendienteParaConsultar(
                    $companyId,
                    $comprobanteId,
                    $paraAutorizar->externalReference,
                    self::MENSAJE_CONSULTAR,
                    $errorConsulta,
                );
            }
        } catch (Throwable $error) {
            return $this->dejarPendienteParaConsultar(
                $companyId,
                $comprobanteId,
                $paraAutorizar->externalReference,
                self::MENSAJE_CONSULTAR,
                $error,
            );
        }

        try {
            return $this->aplicarResultadoFinal($companyId, $comprobanteId, $resultado, $reserva, $portalNoRespondio);
        } catch (Throwable $error) {
            return $this->dejarPendienteParaConsultar(
                $companyId,
                $comprobanteId,
                $paraAutorizar->externalReference,
                self::MENSAJE_CONSULTAR,
                $error,
            );
        }
    }

    private function retornarExistente(int $companyId, Comprobante $existente, ?ReservaDeEmision $reserva): ComprobanteEmitido
    {
        if (
            $reserva !== null
            && $existente->id() !== null
            && in_array($existente->estado(), [Comprobante::AUTORIZADO, Comprobante::PENDIENTE], true)
            && ! $reserva->tieneVinculos($companyId, $existente->id())
        ) {
            $reserva->reservar($companyId, $existente->id());
        }

        return $this->aplicador->resumen($existente, true);
    }

    private function aplicarResultadoFinal(
        int $companyId,
        int $comprobanteId,
        AutorizacionResult $resultado,
        ?ReservaDeEmision $reserva,
        bool $portalNoRespondio = false,
    ): ComprobanteEmitido {
        return $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId, $resultado, $reserva, $portalNoRespondio): ComprobanteEmitido {
            $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
            if ($comprobante === null) {
                throw new DomainException('El comprobante emitido no existe o no pertenece a la empresa.');
            }

            if (in_array($comprobante->estado(), [Comprobante::AUTORIZADO, Comprobante::RECHAZADO, Comprobante::ERROR], true)) {
                return $this->aplicador->resumen($comprobante);
            }

            $novedad = false;
            if ($portalNoRespondio && $comprobante->estado() === Comprobante::PENDIENTE) {
                $comprobante->registrarNovedadPendiente(null, self::MENSAJE_PORTAL_SIN_RESPUESTA, $this->clock->now());
                $novedad = true;
            }

            if ($this->aplicador->aplicar($comprobante, $resultado, $this->clock->now()) || $novedad) {
                $this->comprobantes->save($comprobante);
            }

            if (in_array($comprobante->estado(), [Comprobante::RECHAZADO, Comprobante::ERROR], true)) {
                if ($reserva !== null) {
                    $reserva->liberar($companyId, $comprobanteId);
                }
            }

            return $this->aplicador->resumen($comprobante);
        });
    }

    private function descartarEnvioFallido(int $companyId, int $comprobanteId, ?ReservaDeEmision $reserva): void
    {
        try {
            $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId, $reserva): void {
                $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
                if (
                    $comprobante === null
                    || $comprobante->estado() !== Comprobante::PENDIENTE
                    || $comprobante->cae() !== null
                    || $comprobante->numero() !== null
                ) {
                    return;
                }

                if ($reserva !== null) {
                    $reserva->liberar($companyId, $comprobanteId);
                }

                $this->comprobantes->descartarPendiente($companyId, $comprobanteId);
            });
        } catch (Throwable $error) {
            log_message(
                'error',
                'No se pudo descartar el comprobante ' . $comprobanteId . ' de una emisión rechazada por configuración: ' . get_class($error) . '.',
            );
        }
    }

    private function dejarPendienteParaConsultar(
        int $companyId,
        int $comprobanteId,
        string $referenciaExterna,
        string $mensaje,
        Throwable $error,
    ): ComprobanteEmitido {
        log_message(
            'error',
            'Emisión del comprobante ' . $comprobanteId . ' sin confirmación: ' . get_class($error) . '.',
        );

        try {
            return $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId, $mensaje): ComprobanteEmitido {
                $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
                if ($comprobante === null) {
                    throw new DomainException('El comprobante pendiente no existe o no pertenece a la empresa.');
                }

                if ($comprobante->estado() === Comprobante::PENDIENTE) {
                    $comprobante->registrarNovedadPendiente(null, $mensaje, $this->clock->now());
                    $this->comprobantes->save($comprobante);
                }

                return $this->aplicador->resumen($comprobante);
            });
        } catch (Throwable $errorAlGuardar) {
            log_message(
                'error',
                'No se pudo registrar la novedad del comprobante pendiente ' . $comprobanteId . ': ' . get_class($errorAlGuardar) . '.',
            );

            return new ComprobanteEmitido(
                comprobanteId: $comprobanteId,
                estado: Comprobante::PENDIENTE,
                referenciaExterna: $referenciaExterna,
                mensaje: $mensaje,
            );
        }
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
