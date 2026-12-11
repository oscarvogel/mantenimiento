<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ArcaGateway;
use App\Application\Facturacion\Port\ComprobanteRepository;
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
 */
final class ConsultarEstadoComprobante
{
    public function __construct(
        private readonly ComprobanteRepository $comprobantes,
        private readonly FacturacionUnitOfWork $unitOfWork,
        private readonly FacturacionClock $clock,
        private readonly ArcaGateway $arca,
        private readonly AplicadorResultadoArca $aplicador,
    ) {
    }

    public function execute(ActorContext $actor, int $comprobanteId): ComprobanteEmitido
    {
        $companyId = $this->companyId($actor);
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

            return $this->aplicador->resumen($comprobante);
        });
    }

    private function companyId(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($companyId === null || $companyId <= 0) {
            throw new DomainException(
                'La facturación requiere un usuario de una empresa; un superadministrador global no consulta comprobantes.'
            );
        }

        return $companyId;
    }
}
