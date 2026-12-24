<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\Decimal;
use App\Domain\Facturacion\Importe;
use DomainException;

/**
 * Reserva de los tramos de un viaje para una emisión de factura.
 *
 * `validar` relee los tramos dentro de la transacción del paso 1, exige que
 * existan, que se puedan facturar (salvo el reintento de la misma referencia),
 * que sean del mismo cliente y del cliente del comprobante, valida la moneda
 * del comprobante y compara el neto facturado con la suma de los fletes de los
 * tramos con una tolerancia de un centavo por tramo. Si la diferencia fue
 * confirmada, `reservar` la deja registrada en la auditoría dentro de la misma
 * transacción.
 *
 * Después vincula los tramos en `comprobantes_venta_viajes`. Si el tramo ya
 * pertenece a otro comprobante, la validación o el índice único lo rechazan
 * antes de llamar a ARCA.
 */
final class ReservaDeTramosDeViaje implements ReservaDeEmision
{
    /** @var list<TramoFacturable>|null */
    private ?array $elegidos = null;

    /** @var array{neto:Importe, suma:Importe}|null */
    private ?array $diferencia = null;

    /**
     * @param list<int> $tramoIds
     * @param list<int>|null $branchIds
     */
    public function __construct(
        private readonly TramoFacturableReader $tramos,
        private readonly ComprobanteViajeRepository $vinculos,
        private readonly int $viajeId,
        private readonly array $tramoIds,
        private readonly ?array $branchIds,
        private readonly string $referencia,
        private readonly string $moneda,
        private readonly bool $confirmaDiferencia,
        private readonly AuditTrail $audit,
        private readonly ActorContext $actor,
    ) {
    }

    public function bloquear(int $companyId): void
    {
        $this->elegidos = null;
        $this->diferencia = null;

        if (! $this->tramos->bloquearViaje($companyId, $this->viajeId, $this->branchIds)) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }
    }

    public function validar(int $companyId, Comprobante $comprobante): void
    {
        $this->diferencia = null;
        $elegidos = $this->leerTramosValidados($companyId);
        $this->elegidos = $elegidos;

        foreach ($elegidos as $tramo) {
            if ((int) $tramo->clienteId !== $comprobante->clienteId()) {
                throw new DomainException(
                    'El tramo ' . $tramo->orden . ' es de otro cliente. Corregí el cliente del tramo en el viaje o emití la factura al cliente del tramo.'
                );
            }
        }

        $netoCentavos = $comprobante->impTotal()->centavos()
            - $comprobante->impIva()->centavos()
            - $comprobante->impTrib()->centavos();
        $neto = Importe::desdeCentavos($netoCentavos);

        $suma = Importe::cero();
        foreach ($elegidos as $tramo) {
            $suma = $suma->sumar(Importe::desdeString($tramo->importeNeto($comprobante->moneda())));
        }

        $diferencia = abs($neto->centavos() - $suma->centavos());
        if ($diferencia <= count($elegidos)) {
            return;
        }

        if (! $this->confirmaDiferencia) {
            throw new DomainException(
                'El neto facturado (' . $neto->valor() . ' ' . $comprobante->moneda()
                . ') difiere de la suma de los fletes de los tramos (' . $suma->valor() . ' ' . $comprobante->moneda()
                . '). Corregí el importe o confirmá la diferencia.'
            );
        }

        $this->diferencia = [
            'neto' => $neto,
            'suma' => $suma,
        ];
    }

    public function reservar(int $companyId, int $comprobanteId): void
    {
        if ($comprobanteId <= 0) {
            throw new DomainException('El comprobante indicado no es válido para reservar los tramos.');
        }

        if ($this->elegidos === null) {
            $this->elegidos = $this->leerTramosValidados($companyId);
        }

        $this->vinculos->vincular($companyId, $comprobanteId, $this->elegidos, $this->moneda);

        if ($this->diferencia === null) {
            return;
        }

        $tramos = array_map(
            static fn (TramoFacturable $tramo): int => $tramo->tramoId,
            $this->elegidos,
        );

        $this->audit->record(new AuditEntry(
            scope: AuditScope::EMPRESA,
            companyId: $companyId,
            branchId: null,
            action: AuditAction::FACTURACION_DIFERENCIA_IMPORTE_CONFIRMADA,
            entity: 'comprobantes_venta',
            entityId: (string) $comprobanteId,
            actorUserId: $this->actor->userId(),
            actorCompanyId: $this->actor->companyId(),
            before: [
                'suma_fletes' => $this->diferencia['suma']->valor(),
            ],
            after: [
                'neto_facturado' => $this->diferencia['neto']->valor(),
                'moneda' => $this->moneda,
                'viaje_id' => $this->viajeId,
                'tramos' => $tramos,
            ],
        ));
    }

    public function liberar(int $companyId, int $comprobanteId): void
    {
        if ($comprobanteId <= 0) {
            return;
        }

        $this->vinculos->liberarPorComprobante($companyId, $comprobanteId);
    }

    public function tieneVinculos(int $companyId, int $comprobanteId): bool
    {
        if ($companyId <= 0 || $comprobanteId <= 0) {
            return false;
        }

        return $this->vinculos->porComprobante($companyId, $comprobanteId) !== [];
    }

    /** @return list<TramoFacturable> */
    private function leerTramosValidados(int $companyId): array
    {
        $todos = $this->tramos->tramosDeViaje($companyId, $this->viajeId, $this->branchIds);
        $elegidos = $this->seleccionarTramos($todos, $this->tramoIds, $this->referencia);
        $this->validarMoneda($this->moneda, $elegidos);

        return $elegidos;
    }

    /**
     * El formulario es editable: aunque la pantalla haya prellenado una
     * moneda, el servidor exige que todos los tramos estén cargados en la
     * moneda extranjera del comprobante y tengan flete positivo en ella.
     *
     * @param list<TramoFacturable> $elegidos
     */
    private function validarMoneda(string $moneda, array $elegidos): void
    {
        if ($moneda !== 'DOL' && $moneda !== 'EUR') {
            return;
        }

        $nombre = $moneda === 'DOL' ? 'dólares' : 'euros';

        foreach ($elegidos as $tramo) {
            if ($tramo->monedaArca() !== $moneda) {
                throw new DomainException(
                    'Para facturar en ' . $nombre . ', todos los tramos elegidos tienen que estar cargados en ' . $nombre . '.'
                );
            }
        }

        foreach ($elegidos as $tramo) {
            try {
                $monto = Decimal::parse($tramo->montoFacturable($moneda), 4, 'flete de facturación del tramo');
            } catch (DomainException) {
                $monto = 0;
            }

            if ($monto <= 0) {
                throw new DomainException('El tramo ' . $tramo->orden . ' no tiene flete de facturación en ' . $nombre . '.');
            }
        }
    }

    /**
     * @param array<int, TramoFacturable> $todos
     * @param list<int> $ids
     * @return list<TramoFacturable>
     */
    private function seleccionarTramos(array $todos, array $ids, string $referencia): array
    {
        $elegidos = [];
        $clientes = [];
        foreach ($ids as $id) {
            $tramo = $todos[$id] ?? null;
            if ($tramo === null) {
                throw new DomainException('Uno de los tramos elegidos no existe, no pertenece al viaje o fue anulado.');
            }

            // Reintento de la misma emisión: el tramo ya está vinculado al
            // comprobante de esa referencia. Se permite completar el vínculo
            // sin volver a llamar a ARCA.
            $reintento = $referencia !== ''
                && $tramo->comprobanteReferencia !== null
                && $tramo->comprobanteReferencia === $referencia;

            if (! $tramo->puedeFacturar && ! $reintento) {
                $enOtroComprobante = $tramo->comprobanteId !== null
                    && in_array($tramo->comprobanteEstado, [Comprobante::AUTORIZADO, Comprobante::PENDIENTE], true);

                if ($enOtroComprobante) {
                    throw new DomainException(
                        'El tramo ' . $tramo->orden . ' ya se está facturando en otro comprobante. '
                        . ($tramo->motivoBloqueo ?? 'No se factura dos veces.')
                    );
                }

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
}
