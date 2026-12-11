<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Domain\Facturacion\Comprobante;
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

        $this->items[$id] = $this->copy($comprobante);
        $this->saveCalls++;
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
