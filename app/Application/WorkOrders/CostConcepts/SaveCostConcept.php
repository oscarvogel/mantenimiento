<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\CostConcepts;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\Port\CostConceptCatalog;
use App\Domain\WorkOrders\OrderCostLine;
use DomainException;

/**
 * Alta y edición de un concepto de costo.
 *
 * El nombre es único dentro de la empresa. Los importes se guardan con cuatro decimales
 * y la categoría define a qué parte del costo de la orden aporta el concepto.
 */
final class SaveCostConcept
{
    public function __construct(private readonly CostConceptCatalog $catalog)
    {
    }

    /** @param array<string,mixed> $input */
    public function execute(ActorContext $actor, ?int $conceptId, array $input): int
    {
        $companyId = CostConceptScope::assertCanEdit($actor);
        $data = $this->normalize($input);

        if ($conceptId === null || $conceptId <= 0) {
            return $this->catalog->create($companyId, $actor->userId(), $data);
        }

        $this->catalog->update($companyId, $conceptId, $actor->userId(), $data);

        return $conceptId;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    private function normalize(array $input): array
    {
        $name = trim((string) ($input['nombre'] ?? ''));
        if ($name === '') {
            throw new DomainException('El nombre del concepto es obligatorio.');
        }
        if (mb_strlen($name) > 120) {
            throw new DomainException('El nombre del concepto no puede superar los 120 caracteres.');
        }

        $category = strtoupper(trim((string) ($input['categoria'] ?? '')));
        if (! in_array($category, OrderCostLine::CATEGORIAS, true)) {
            throw new DomainException('La categoría del concepto no es válida.');
        }

        $unit = strtoupper(trim((string) ($input['unidad'] ?? '')));
        $unit = $unit === '' ? 'UNIDAD' : $unit;
        if (mb_strlen($unit) > 20) {
            throw new DomainException('La unidad del concepto no puede superar los 20 caracteres.');
        }

        $price = str_replace(',', '.', trim((string) ($input['importe_unitario'] ?? '0')));
        if (! preg_match('/^\d+(?:\.\d{1,4})?$/', $price)) {
            throw new DomainException('El importe unitario debe ser un valor no negativo con hasta cuatro decimales.');
        }
        [$integer, $fraction] = array_pad(explode('.', $price, 2), 2, '');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        if (strlen($integer) > 12) {
            throw new DomainException('El importe unitario supera el máximo permitido.');
        }

        return [
            'nombre' => $name,
            'categoria' => $category,
            'unidad' => $unit,
            'importe_unitario' => $integer . '.' . str_pad($fraction, 4, '0'),
            'permite_editar_importe' => filter_var($input['permite_editar_importe'] ?? true, FILTER_VALIDATE_BOOL),
        ];
    }
}
