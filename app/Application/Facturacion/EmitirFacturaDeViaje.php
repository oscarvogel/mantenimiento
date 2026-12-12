<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use DomainException;

/**
 * Emite una factura desde tramos de un viaje y deja el vínculo tramo ↔
 * comprobante.
 *
 * Reutiliza el circuito de H2: `PrepararEmisionComprobante` resuelve la
 * alícuota contra el catálogo y valida el formulario, y `EmitirComprobante`
 * crea el borrador y autoriza contra ARCA. Antes de emitir se revalidan los
 * tramos porque el formulario es editable: mismos de la empresa y del viaje,
 * cerrados, sin vínculo vigente, con flete en pesos y del mismo cliente entre
 * sí.
 *
 * El vínculo se inserta después de que la emisión confirma su propia
 * transacción, en una transacción corta:
 * - `AUTORIZADO` o `PENDIENTE`: vincula. Un pendiente no permite reemitir
 *   hasta consultar el estado.
 * - `RECHAZADO` o `ERROR`: no vincula. El tramo sigue disponible para
 *   reintentar con otra referencia.
 *
 * La emisión y el vínculo no comparten la misma transacción a propósito: si el
 * vínculo fallara después de que ARCA autorizó, un rollback borraría el
 * comprobante local aunque el CAE ya exista. El reintento con la misma
 * referencia es idempotente: reutiliza el comprobante emitido y completa el
 * vínculo que faltó, sin facturar dos veces.
 */
final class EmitirFacturaDeViaje
{
    public function __construct(
        private readonly PrepararEmisionComprobante $preparar,
        private readonly EmitirComprobante $emitir,
        private readonly TramoFacturableReader $tramos,
        private readonly ComprobanteViajeRepository $vinculos,
        private readonly FacturacionUnitOfWork $unitOfWork,
    ) {
    }

    public function execute(
        ActorContext $actor,
        ComprobanteEmisionInput $input,
        int $viajeId,
        array $tramoIds,
    ): ComprobanteEmitido {
        $companyId = FacturacionAccess::emit($actor);
        if (! $actor->hasPermission('viajes.ver')) {
            throw new DomainException('No tenés permiso para consultar el viaje del que querés facturar.');
        }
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

        $referencia = trim($input->referenciaExterna);

        $todos = $this->tramos->tramosDeViaje($companyId, $viajeId, $branchIds);
        $elegidos = $this->validar($todos, $ids, $referencia);

        $command = $this->preparar->execute($actor, $input);
        $resultado = $this->emitir->execute($actor, $command);

        if (in_array($resultado->estado, [Comprobante::AUTORIZADO, Comprobante::PENDIENTE], true)) {
            $this->unitOfWork->transactional(function () use ($companyId, $resultado, $elegidos): void {
                $this->vinculos->vincular($companyId, $resultado->comprobanteId, $elegidos);
            });
        }

        return $resultado;
    }

    /**
     * @param array<int, TramoFacturable> $todos
     * @param list<int> $ids
     * @return list<TramoFacturable>
     */
    private function validar(array $todos, array $ids, string $referencia): array
    {
        $elegidos = [];
        $clientes = [];
        foreach ($ids as $id) {
            $tramo = $todos[$id] ?? null;
            if ($tramo === null) {
                throw new DomainException('Uno de los tramos elegidos no existe, no pertenece al viaje o fue anulado.');
            }

            // Reintento de la misma emisión: el tramo ya está vinculado a este
            // comprobante porque la primera vez quedó pendiente.
            $reintento = $referencia !== ''
                && $tramo->comprobanteReferencia !== null
                && $tramo->comprobanteReferencia === $referencia;

            if (! $tramo->puedeFacturar && ! $reintento) {
                throw new DomainException(
                    'El tramo ' . $tramo->orden . ' no se puede facturar: ' . ($tramo->motivoBloqueo ?? 'revisá sus datos.')
                );
            }

            $clientes[(int) $tramo->clienteId] = true;
            $elegidos[] = $tramo;
        }

        if (count($clientes) > 1) {
            throw new DomainException('Los tramos elegidos son de clientes distintos: facturá un cliente por comprobante.');
        }

        usort($elegidos, static fn (TramoFacturable $a, TramoFacturable $b): int => $a->orden <=> $b->orden);

        return $elegidos;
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
