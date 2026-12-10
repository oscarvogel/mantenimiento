<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\CostConcepts;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\Port\CostConceptCatalog;
use DomainException;

/**
 * Define qué conceptos de costo trae precargados un tipo de servicio.
 *
 * La plantilla se reemplaza completa: lo que se guarda es exactamente lo que se envió.
 * Un concepto de otra empresa o inactivo no puede formar parte de una plantilla nueva.
 */
final class SaveServiceTypeCostTemplate
{
    public function __construct(private readonly CostConceptCatalog $catalog)
    {
    }

    /** @param list<array<string,mixed>> $rows */
    public function execute(ActorContext $actor, int $serviceTypeId, array $rows): void
    {
        $companyId = CostConceptScope::assertCanEdit($actor);
        if ($serviceTypeId <= 0) {
            throw new DomainException('El tipo de servicio indicado no es válido.');
        }

        $lines = [];
        foreach ($rows as $row) {
            $conceptId = $this->positiveInt($row['concepto_id'] ?? null, 'El concepto de la plantilla no es válido.');
            if (isset($lines[$conceptId])) {
                throw new DomainException('Un concepto no puede repetirse dentro de la misma plantilla.');
            }

            $quantity = str_replace(',', '.', trim((string) ($row['cantidad'] ?? '1')));
            if (! preg_match('/^\d+(?:\.\d{1,3})?$/', $quantity) || (float) $quantity <= 0) {
                throw new DomainException('La cantidad de un concepto de la plantilla no es válida.');
            }
            [$integer, $fraction] = array_pad(explode('.', $quantity, 2), 2, '');
            $integer = ltrim($integer, '0');
            $integer = $integer === '' ? '0' : $integer;

            $lines[$conceptId] = [
                'concepto_id' => $conceptId,
                'cantidad' => $integer . '.' . str_pad($fraction, 3, '0'),
            ];
        }

        $concepts = $this->catalog->findMany($companyId, array_keys($lines));
        foreach ($lines as $conceptId => $line) {
            $concept = $concepts[$conceptId] ?? null;
            if ($concept === null) {
                throw new DomainException('Uno de los conceptos de la plantilla no existe en la empresa.');
            }
            if (! $concept['activo']) {
                throw new DomainException('El concepto «' . $concept['nombre'] . '» está inactivo y no puede integrar una plantilla.');
            }
        }

        $this->catalog->replaceTemplate($companyId, $serviceTypeId, array_values($lines));
    }

    private function positiveInt(mixed $value, string $message): int
    {
        $number = filter_var(trim((string) ($value ?? '')), FILTER_VALIDATE_INT);
        if ($number === false || (int) $number <= 0) {
            throw new DomainException($message);
        }

        return (int) $number;
    }
}
