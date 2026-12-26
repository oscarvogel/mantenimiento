<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Facturacion\Port\ArcaGateway;
use App\Application\Facturacion\Port\ClienteFiscalReader;
use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\Port\FacturacionClock;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use DomainException;
use Throwable;

/**
 * Da salida a un comprobante PENDIENTE reintentando la emisión con la MISMA
 * referencia externa, en tres pasos simétricos a EmitirComprobante.
 *
 *  Paso 1, transacción corta: relee con bloqueo. Si ya tiene resultado
 *  definitivo devuelve el resumen sin llamar a ARCA. Si sigue PENDIENTE
 *  reconstruye el pedido a ARCA desde el comprobante guardado y el cliente
 *  actual, con la misma referencia, fecha, tipo, punto de venta e importes.
 *  Paso 2, sin transacción abierta: consulta el estado por la referencia.
 *  Se audita el reintento y se envía authorize() una sola vez si el portal
 *  confirma PENDIENTE con código NO_RECIBIDA o EMISION_INCIERTA, o si es
 *  PENDIENTE con otro código (o sin código) distinto de
 *  REFERENCIA_INCONSISTENTE y ya pasaron más de diez minutos desde la
 *  creación. Con cualquier otro resultado se aplica sin reenviar.
 *  Paso 3, transacción corta: relee con bloqueo; si ya es definitivo devuelve
 *  ese resultado; si no, aplica y guarda. RECHAZADO o ERROR liberan los
 *  tramos en la misma transacción.
 *
 * Si el portal no responde o la emisión queda incierta, el comprobante sigue
 * PENDIENTE con una novedad en el historial y los tramos reservados. Una
 * configuración inválida se relanza sin descartar ni liberar nada.
 */
final class ReintentarEmisionComprobante
{
    private const MENSAJE_CONSULTA_CAIDA = 'No se pudo consultar el portal de facturación: el comprobante sigue pendiente y los tramos reservados. Intentá de nuevo en unos minutos.';

    private const MENSAJE_CONSULTA_INCIERTA = 'La consulta del estado no pudo confirmarse: el comprobante sigue pendiente. No reemitas con otra referencia.';

    private const MENSAJE_ENVIO_INCIERTO = 'El reenvío no confirmó el resultado: el estado de la emisión es incierto. No reemitas con otra referencia; consultá el estado.';

    private const MENSAJE_EN_PROCESO_ESPERA = 'La emisión todavía se está procesando en el portal. Esperá unos minutos antes de reintentar; no reemitas con otra referencia.';

    private readonly ArmadorComprobanteParaAutorizar $armador;

    private readonly ReglaDeEsperaComprobante $espera;

    public function __construct(
        private readonly ComprobanteRepository $comprobantes,
        private readonly ClienteFiscalReader $clientes,
        private readonly FacturacionUnitOfWork $unitOfWork,
        private readonly FacturacionClock $clock,
        private readonly ArcaGateway $arca,
        private readonly AplicadorResultadoArca $aplicador,
        private readonly AuditTrail $audit,
        private readonly ?ComprobanteViajeRepository $comprobantesViaje = null,
        ?ArmadorComprobanteParaAutorizar $armador = null,
        ?ReglaDeEsperaComprobante $espera = null,
    ) {
        $this->armador = $armador ?? new ArmadorComprobanteParaAutorizar();
        $this->espera = $espera ?? new ReglaDeEsperaComprobante();
    }

    public function execute(ActorContext $actor, int $comprobanteId): ComprobanteEmitido
    {
        $companyId = FacturacionAccess::emit($actor);

        if ($comprobanteId <= 0) {
            throw new DomainException('El comprobante indicado no es válido.');
        }

        /** @var array{resumen: ?ComprobanteEmitido, paraAutorizar: ?ComprobanteParaAutorizar, referencia: string, codigoPrevio: ?string, esperaTranscurrida: bool} $preparacion */
        $preparacion = $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId): array {
            $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
            if ($comprobante === null) {
                throw new DomainException('El comprobante no existe o no pertenece a la empresa.');
            }

            $referencia = $comprobante->referenciaExterna()->valor();

            if ($comprobante->estado() !== Comprobante::PENDIENTE) {
                return [
                    'resumen' => $this->aplicador->resumen($comprobante),
                    'paraAutorizar' => null,
                    'referencia' => $referencia,
                    'codigoPrevio' => null,
                    'esperaTranscurrida' => false,
                ];
            }

            $cliente = $this->clientes->find($companyId, $comprobante->clienteId());
            if ($cliente === null) {
                throw new DomainException('El cliente del comprobante no existe o no pertenece a la empresa.');
            }

            return [
                'resumen' => null,
                'paraAutorizar' => $this->armador->desde($comprobante, $cliente),
                'referencia' => $referencia,
                'codigoPrevio' => $comprobante->ultimoEstado()?->codigo(),
                'esperaTranscurrida' => $this->espera->transcurrida($comprobante, $this->clock->now()),
            ];
        });

        if ($preparacion['resumen'] !== null) {
            return $preparacion['resumen'];
        }

        $paraAutorizar = $preparacion['paraAutorizar'];
        if (! $paraAutorizar instanceof ComprobanteParaAutorizar) {
            throw new DomainException('El reintento no pudo armar el comprobante para ARCA.');
        }

        $referencia = $preparacion['referencia'];

        try {
            $consulta = $this->arca->statusByReference($companyId, $referencia);
        } catch (ArcaConfigurationException $error) {
            // Configuración inválida: queda PENDIENTE, no se descarta ni se libera.
            throw $error;
        } catch (ArcaUnavailableException $error) {
            log_message(
                'warning',
                'El portal no respondió al consultar el comprobante ' . $comprobanteId . ': ' . get_class($error) . '.',
            );

            return $this->dejarPendiente($companyId, $comprobanteId, self::MENSAJE_CONSULTA_CAIDA);
        } catch (Throwable $error) {
            log_message(
                'error',
                'Falló la consulta del comprobante ' . $comprobanteId . ': ' . get_class($error) . '.',
            );

            return $this->dejarPendiente($companyId, $comprobanteId, self::MENSAJE_CONSULTA_INCIERTA);
        }

        $codigoConsulta = $consulta->codigo === null ? null : trim($consulta->codigo);
        $esPendiente = $consulta->estado === AutorizacionResult::ESTADO_PENDIENTE;
        $esNoRecibidaOIncierta = in_array($codigoConsulta, [
            AutorizacionResult::CODIGO_NO_RECIBIDA,
            AutorizacionResult::CODIGO_EMISION_INCIERTA,
        ], true);
        $esReferenciaInconsistente = $codigoConsulta === AutorizacionResult::CODIGO_REFERENCIA_INCONSISTENTE
            || $codigoConsulta === mb_substr(AutorizacionResult::CODIGO_REFERENCIA_INCONSISTENTE, 0, 20);

        $envioPermitido = $esPendiente && (
            $esNoRecibidaOIncierta
            || (! $esReferenciaInconsistente && $preparacion['esperaTranscurrida'])
        );

        if (! $envioPermitido) {
            // Un pendiente todavía joven (10 minutos o menos) no se reenvía:
            // el portal lo está procesando y hay que esperar. REFERENCIA_INCONSISTENTE
            // tampoco se reenvía nunca.
            $mensajeEspera = $esPendiente && ! $esNoRecibidaOIncierta && ! $esReferenciaInconsistente
                ? self::MENSAJE_EN_PROCESO_ESPERA
                : null;

            return $this->aplicarResultado($companyId, $comprobanteId, $consulta, $mensajeEspera);
        }

        // La auditoría va antes del envío: si falla, el comprobante no se
        // reenvía y la excepción sube al llamador.
        $this->audit->record(new AuditEntry(
            scope: AuditScope::EMPRESA,
            companyId: $companyId,
            branchId: null,
            action: AuditAction::FACTURACION_EMISION_REINTENTADA,
            entity: 'comprobantes_venta',
            entityId: (string) $comprobanteId,
            actorUserId: $actor->userId(),
            actorCompanyId: $actor->companyId(),
            before: null,
            after: [
                'referencia' => $referencia,
                'codigo_previo' => $preparacion['codigoPrevio'] ?? $codigoConsulta,
            ],
        ));

        try {
            $resultado = $this->arca->authorize($paraAutorizar);
        } catch (ArcaConfigurationException $error) {
            throw $error;
        } catch (Throwable $error) {
            log_message(
                'error',
                'El reintento de emisión del comprobante ' . $comprobanteId . ' no confirmó resultado: ' . get_class($error) . '.',
            );

            return $this->dejarPendiente(
                $companyId,
                $comprobanteId,
                self::MENSAJE_ENVIO_INCIERTO,
                AutorizacionResult::CODIGO_EMISION_INCIERTA,
            );
        }

        return $this->aplicarResultado($companyId, $comprobanteId, $resultado);
    }

    private function aplicarResultado(
        int $companyId,
        int $comprobanteId,
        AutorizacionResult $resultado,
        ?string $mensajeSustituto = null,
    ): ComprobanteEmitido {
        return $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId, $resultado, $mensajeSustituto): ComprobanteEmitido {
            $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
            if ($comprobante === null) {
                throw new DomainException('El comprobante no existe o no pertenece a la empresa.');
            }

            if (in_array($comprobante->estado(), [Comprobante::AUTORIZADO, Comprobante::RECHAZADO, Comprobante::ERROR], true)) {
                return $this->aplicador->resumen($comprobante);
            }

            if ($this->aplicador->aplicar($comprobante, $resultado, $this->clock->now())) {
                $this->comprobantes->save($comprobante);
            }

            if (in_array($comprobante->estado(), [Comprobante::RECHAZADO, Comprobante::ERROR], true)) {
                $this->comprobantesViaje?->liberarPorComprobante($companyId, $comprobanteId);
            }

            $resumen = $this->aplicador->resumen($comprobante);
            if ($mensajeSustituto !== null && $comprobante->estado() === Comprobante::PENDIENTE) {
                return new ComprobanteEmitido(
                    comprobanteId: $resumen->comprobanteId,
                    estado: $resumen->estado,
                    referenciaExterna: $resumen->referenciaExterna,
                    numero: $resumen->numero,
                    cae: $resumen->cae,
                    caeVencimiento: $resumen->caeVencimiento,
                    codigo: $resumen->codigo,
                    mensaje: $mensajeSustituto,
                    existente: $resumen->existente,
                );
            }

            return $resumen;
        });
    }

    private function dejarPendiente(
        int $companyId,
        int $comprobanteId,
        string $mensaje,
        ?string $codigo = null,
    ): ComprobanteEmitido {
        return $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId, $mensaje, $codigo): ComprobanteEmitido {
            $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
            if ($comprobante === null) {
                throw new DomainException('El comprobante no existe o no pertenece a la empresa.');
            }

            if (in_array($comprobante->estado(), [Comprobante::AUTORIZADO, Comprobante::RECHAZADO, Comprobante::ERROR], true)) {
                return $this->aplicador->resumen($comprobante);
            }

            if ($comprobante->estado() === Comprobante::PENDIENTE) {
                $codigo ??= $comprobante->ultimoEstado()?->codigo();
                $comprobante->registrarNovedadPendiente($codigo, $mensaje, $this->clock->now());
                $this->comprobantes->save($comprobante);
            }

            return $this->aplicador->resumen($comprobante);
        });
    }
}
