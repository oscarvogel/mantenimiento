<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Facturacion\Port\ArcaGateway;
use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\Port\FacturacionClock;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use DomainException;
use Throwable;

/**
 * Descarta un comprobante PENDIENTE que nunca llegó a ARCA.
 *
 * Solo se descarta cuando el portal confirma que no recibió la referencia
 * (PENDIENTE con código NO_RECIBIDA), el comprobante tiene más de diez
 * minutos desde su creación y el operador deja un motivo. Con el estado
 * incierto, el portal procesando, caído o mal configurado no se descarta
 * nada: se explica por qué.
 *
 * El descarte no borra el comprobante: lo pasa a ERROR con código DESCARTADO,
 * conserva el motivo en el historial y en la auditoría, y libera los tramos
 * en la misma transacción.
 */
final class DescartarComprobantePendiente
{
    private readonly ReglaDeEsperaComprobante $espera;

    public function __construct(
        private readonly ComprobanteRepository $comprobantes,
        private readonly FacturacionUnitOfWork $unitOfWork,
        private readonly FacturacionClock $clock,
        private readonly ArcaGateway $arca,
        private readonly AplicadorResultadoArca $aplicador,
        private readonly AuditTrail $audit,
        private readonly ?ComprobanteViajeRepository $comprobantesViaje = null,
        ?ReglaDeEsperaComprobante $espera = null,
    ) {
        $this->espera = $espera ?? new ReglaDeEsperaComprobante();
    }

    public function execute(ActorContext $actor, int $comprobanteId, string $motivo): ComprobanteEmitido
    {
        $companyId = FacturacionAccess::emit($actor);

        if ($comprobanteId <= 0) {
            throw new DomainException('El comprobante indicado no es válido.');
        }

        $motivo = trim($motivo);
        $largo = mb_strlen($motivo);
        if ($largo < 5) {
            throw new DomainException('Indicá un motivo de al menos 5 caracteres para descartar el comprobante.');
        }
        if ($largo > 255) {
            throw new DomainException('El motivo del descarte admite hasta 255 caracteres.');
        }

        $referencia = $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId): string {
            $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
            if ($comprobante === null) {
                throw new DomainException('El comprobante no existe o no pertenece a la empresa.');
            }

            if ($comprobante->estado() !== Comprobante::PENDIENTE) {
                throw new DomainException('Solo se puede descartar un comprobante pendiente.');
            }

            if (! $this->espera->transcurrida($comprobante, $this->clock->now())) {
                throw new DomainException(
                    'El comprobante se creó hace menos de 10 minutos: esperá antes de descartarlo o reintentá la emisión.'
                );
            }

            return $comprobante->referenciaExterna()->valor();
        });

        $consulta = $this->consultarPortal($companyId, $referencia);

        if ($consulta->estado !== AutorizacionResult::ESTADO_PENDIENTE) {
            // El portal ya tiene un resultado definitivo: se aplica ese
            // resultado (libera tramos si rechazó o falló) en vez de descartar.
            return $this->aplicarResultado($companyId, $comprobanteId, $consulta);
        }

        $codigoConsulta = $consulta->codigo === null ? null : trim($consulta->codigo);
        if ($codigoConsulta !== AutorizacionResult::CODIGO_NO_RECIBIDA) {
            throw new DomainException($this->mensajeNoDescartable($codigoConsulta));
        }

        return $this->unitOfWork->transactional(function () use ($actor, $companyId, $comprobanteId, $motivo): ComprobanteEmitido {
            $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
            if ($comprobante === null) {
                throw new DomainException('El comprobante no existe o no pertenece a la empresa.');
            }

            if ($comprobante->estado() !== Comprobante::PENDIENTE) {
                return $this->aplicador->resumen($comprobante);
            }

            $referencia = $comprobante->referenciaExterna()->valor();
            $antes = [
                'estado' => $comprobante->estado(),
                'codigo' => $comprobante->ultimoEstado()?->codigo(),
            ];
            $despues = [
                'estado' => Comprobante::ERROR,
                'codigo' => AutorizacionResult::CODIGO_DESCARTADO,
                'referencia' => $referencia,
            ];

            // La auditoría va primero: si falla, la transacción hace rollback
            // y el comprobante sigue PENDIENTE.
            $this->audit->record(new AuditEntry(
                scope: AuditScope::EMPRESA,
                companyId: $companyId,
                branchId: null,
                action: AuditAction::FACTURACION_COMPROBANTE_DESCARTADO,
                entity: 'comprobantes_venta',
                entityId: (string) $comprobanteId,
                actorUserId: $actor->userId(),
                actorCompanyId: $actor->companyId(),
                before: $antes,
                after: $despues,
                reason: $motivo,
            ));

            $comprobante->marcarError(AutorizacionResult::CODIGO_DESCARTADO, $motivo, $this->clock->now());
            $this->comprobantes->save($comprobante);
            $this->comprobantesViaje?->liberarPorComprobante($companyId, $comprobanteId);

            return $this->aplicador->resumen($comprobante);
        });
    }

    private function consultarPortal(int $companyId, string $referencia): AutorizacionResult
    {
        try {
            return $this->arca->statusByReference($companyId, $referencia);
        } catch (ArcaConfigurationException $error) {
            throw new DomainException(
                'No se puede descartar el comprobante: la configuración de facturación de la empresa no es válida '
                . 'o el portal no coincide con el ambiente configurado. ' . $error->getMessage(),
                0,
                $error,
            );
        } catch (ArcaUnavailableException $error) {
            throw new DomainException(
                'No se puede descartar el comprobante: el portal de facturación no respondió. '
                . 'Intentá de nuevo en unos minutos.',
                0,
                $error,
            );
        } catch (Throwable $error) {
            throw new DomainException(
                'No se puede descartar el comprobante: no se pudo confirmar con el portal que ARCA no la haya recibido.',
                0,
                $error,
            );
        }
    }

    private function mensajeNoDescartable(?string $codigo): string
    {
        return match ($codigo) {
            AutorizacionResult::CODIGO_EMISION_INCIERTA => 'No se puede descartar: ARCA pudo haber autorizado el comprobante. Reintentá la emisión para que el sistema compruebe su estado en ARCA.',
            AutorizacionResult::CODIGO_EMISION_EN_PROCESO => 'No se puede descartar: el portal todavía está procesando esta emisión. Consultá el estado en unos minutos.',
            default => 'No se puede descartar: el portal no confirmó que la factura no haya llegado a ARCA. Consultá el estado antes de decidir.',
        };
    }

    private function aplicarResultado(
        int $companyId,
        int $comprobanteId,
        AutorizacionResult $resultado,
    ): ComprobanteEmitido {
        return $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId, $resultado): ComprobanteEmitido {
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

            return $this->aplicador->resumen($comprobante);
        });
    }
}
