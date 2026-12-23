<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ArcaGateway;
use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\Port\FacturacionClock;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use DomainException;

/**
 * Consulta el estado de un comprobante en el portal por su referencia externa
 * y actualiza el agregado si el estado cambió.
 *
 * Es la salida para un comprobante pendiente o incierto. Un comprobante ya
 * autorizado, rechazado o con error confirmado no vuelve a consultarse: su
 * estado es definitivo. La consulta no reemite: si el portal sigue pendiente,
 * el comprobante sigue pendiente.
 *
 * Cuando la consulta deja el comprobante en `RECHAZADO` o `ERROR` definitivo,
 * dentro de la misma transacción se liberan los tramos de viaje que había
 * vinculado: un pendiente que ARCA rechaza después vuelve a ser facturable.
 * Si sigue `PENDIENTE`, el vínculo se conserva y no se puede reemitir.
 */
final class ConsultarEstadoComprobante
{
    public function __construct(
        private readonly ComprobanteRepository $comprobantes,
        private readonly FacturacionUnitOfWork $unitOfWork,
        private readonly FacturacionClock $clock,
        private readonly ArcaGateway $arca,
        private readonly AplicadorResultadoArca $aplicador,
        private readonly ?ComprobanteViajeRepository $comprobantesViaje = null,
    ) {
    }

    public function execute(ActorContext $actor, int $comprobanteId): ComprobanteEmitido
    {
        $companyId = FacturacionAccess::emit($actor);

        return $this->executeParaEmpresa($companyId, $comprobanteId);
    }

    /**
     * Consulta el estado de un comprobante para procesos internos confiables
     * (comando CLI y cron), ya con la empresa resuelta por el llamador.
     *
     * La entrada autorizada HTTP/agente sigue siendo `execute(ActorContext, int)`:
     * este método no evalúa permisos de usuario.
     */
    public function executeParaEmpresa(int $companyId, int $comprobanteId): ComprobanteEmitido
    {
        if ($companyId <= 0) {
            throw new DomainException('La empresa indicada no es válida.');
        }

        if ($comprobanteId <= 0) {
            throw new DomainException('El comprobante indicado no es válido.');
        }

        return $this->unitOfWork->transactional(function () use ($companyId, $comprobanteId): ComprobanteEmitido {
            $comprobante = $this->comprobantes->findForUpdate($companyId, $comprobanteId);
            if ($comprobante === null) {
                throw new DomainException('El comprobante no existe o no pertenece a la empresa.');
            }

            if (in_array($comprobante->estado(), [Comprobante::AUTORIZADO, Comprobante::RECHAZADO, Comprobante::ERROR], true)) {
                return $this->aplicador->resumen($comprobante);
            }

            $resultado = $this->arca->statusByReference(
                $companyId,
                $comprobante->referenciaExterna()->valor(),
            );

            if ($this->aplicador->aplicar($comprobante, $resultado, $this->clock->now())) {
                $this->comprobantes->save($comprobante);
            }

            // Un rechazo o un error definitivo libera los tramos del viaje: la
            // factura no existe para el tramo y se puede volver a facturar.
            if (in_array($comprobante->estado(), [Comprobante::RECHAZADO, Comprobante::ERROR], true)) {
                $this->comprobantesViaje?->liberarPorComprobante($companyId, $comprobanteId);
            }

            return $this->aplicador->resumen($comprobante);
        });
    }
}
