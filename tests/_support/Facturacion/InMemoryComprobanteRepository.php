<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Domain\Facturacion\Comprobante;
use Closure;
use DateTimeImmutable;
use RuntimeException;

/**
 * Repositorio en memoria que respeta el límite de persistencia: entrega
 * copias profundas para que el caso de uso no "guarde" por compartir el
 * mismo objeto.
 */
final class InMemoryComprobanteRepository implements ComprobanteRepository
{
    /** @var array<int, Comprobante> */
    private array $items = [];

    /** @var array<int, array<string,mixed>> */
    private array $snapshots = [];

    private int $nextId = 1;

    public int $createDraftCalls = 0;

    public int $saveCalls = 0;

    /** @var (Closure(Comprobante): void)|null */
    public ?Closure $alGuardar = null;

    /** @var (Closure(InMemoryComprobanteRepository): void)|null */
    public ?Closure $alCrearBorrador = null;

    public function findByExternalReference(int $companyId, string $externalReference): ?Comprobante
    {
        foreach ($this->items as $comprobante) {
            if (
                $comprobante->empresaId() === $companyId
                && $comprobante->referenciaExterna()->valor() === $externalReference
            ) {
                return $this->copy($comprobante);
            }
        }

        return null;
    }

    public function findForUpdate(int $companyId, int $comprobanteId): ?Comprobante
    {
        $comprobante = $this->items[$comprobanteId] ?? null;

        return $comprobante !== null && $comprobante->empresaId() === $companyId
            ? $this->copy($comprobante)
            : null;
    }

    public function createDraft(Comprobante $comprobante, array $emisorSnapshot = []): int
    {
        if ($this->alCrearBorrador !== null) {
            $callback = $this->alCrearBorrador;
            $this->alCrearBorrador = null;
            $callback($this);
        }

        $id = $this->nextId++;
        $comprobante->asignarId($id);
        $this->items[$id] = $this->copy($comprobante);
        $this->snapshots[$id] = $emisorSnapshot;
        $this->createDraftCalls++;

        return $id;
    }

    public function save(Comprobante $comprobante): void
    {
        $id = $comprobante->id();
        if ($id === null) {
            throw new RuntimeException('El comprobante no tiene identidad persistida.');
        }

        if ($this->alGuardar !== null) {
            ($this->alGuardar)($comprobante);
        }

        $this->items[$id] = $this->copy($comprobante);
        $this->saveCalls++;
    }

    public function descartarPendiente(int $companyId, int $comprobanteId): bool
    {
        $comprobante = $this->items[$comprobanteId] ?? null;
        if (
            $comprobante === null
            || $comprobante->empresaId() !== $companyId
            || $comprobante->estado() !== Comprobante::PENDIENTE
            || $comprobante->cae() !== null
            || $comprobante->numero() !== null
        ) {
            return false;
        }

        unset($this->items[$comprobanteId], $this->snapshots[$comprobanteId]);

        return true;
    }

    public function pendientesAnterioresA(DateTimeImmutable $corte, ?int $empresaId = null): array
    {
        $candidatos = [];

        foreach ($this->items as $comprobante) {
            $id = $comprobante->id();
            if (
                $id === null
                || $comprobante->estado() !== Comprobante::PENDIENTE
                || ($empresaId !== null && $comprobante->empresaId() !== $empresaId)
            ) {
                continue;
            }

            $ultimaPendiente = null;
            foreach ($comprobante->historial() as $estado) {
                if ($estado->estado() === Comprobante::PENDIENTE) {
                    $ultimaPendiente = $estado;
                }
            }

            if ($ultimaPendiente === null || ! ($ultimaPendiente->fecha() < $corte)) {
                continue;
            }

            $candidatos[] = [
                'empresa_id' => $comprobante->empresaId(),
                'comprobante_id' => $id,
            ];
        }

        usort(
            $candidatos,
            static fn (array $a, array $b): int => [$a['empresa_id'], $a['comprobante_id']] <=> [$b['empresa_id'], $b['comprobante_id']],
        );

        return $candidatos;
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return array<string,mixed> */
    public function snapshotFor(int $comprobanteId): array
    {
        return $this->snapshots[$comprobanteId] ?? [];
    }

    /** @return list<Comprobante> */
    public function all(): array
    {
        return array_values(array_map(fn (Comprobante $item): Comprobante => $this->copy($item), $this->items));
    }

    private function copy(Comprobante $comprobante): Comprobante
    {
        /** @var Comprobante $copia */
        $copia = unserialize(serialize($comprobante));

        return $copia;
    }
}
