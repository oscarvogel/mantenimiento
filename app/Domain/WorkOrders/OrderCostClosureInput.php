<?php

declare(strict_types=1);

namespace App\Domain\WorkOrders;

use DomainException;

/**
 * Reglas de entrada del costo en el cierre de una orden.
 *
 * Vive en el dominio porque es una regla de negocio, no un detalle del formulario: el
 * cierre no puede quedar con un cero que no se sepa si es "salió gratis" o "nadie lo
 * informó". Las usan tanto el cierre preventivo como el correctivo.
 */
final class OrderCostClosureInput
{
    public const MAX_ROWS = 200;
    public const MIN_REASON_LENGTH = 5;
    public const MAX_REASON_LENGTH = 255;

    /**
     * Filas de conceptos informadas en el cierre.
     *
     * Una fila sin concepto y sin nombre se descarta: es la fila vacía que queda cuando
     * el operador quita un concepto precargado. Enviar filas exige permiso.
     *
     * @return list<array{concepto_id:string,nombre:string,categoria:string,cantidad:string,importe_unitario:string}>
     */
    public static function normalizeRows(mixed $value, bool $canUseConcepts): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (! is_array($value)) {
            throw new DomainException('El detalle de conceptos de costo no es válido.');
        }
        if (! $canUseConcepts) {
            throw new DomainException('No tenés permiso para cargar conceptos de costo en el cierre.');
        }
        if (count($value) > self::MAX_ROWS) {
            throw new DomainException('La orden no puede superar los ' . self::MAX_ROWS . ' conceptos de costo.');
        }

        $rows = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                throw new DomainException('El detalle de un concepto de costo no es válido.');
            }

            $conceptId = trim((string) ($row['concepto_id'] ?? ''));
            $name = trim((string) ($row['nombre'] ?? ''));
            if ($conceptId === '' && $name === '') {
                continue;
            }

            $rows[] = [
                'concepto_id' => $conceptId,
                'nombre' => $name,
                'categoria' => trim((string) ($row['categoria'] ?? '')),
                'cantidad' => trim((string) ($row['cantidad'] ?? '1')),
                'importe_unitario' => trim((string) ($row['importe_unitario'] ?? '0')),
            ];
        }

        return $rows;
    }

    public static function withoutAmountReason(mixed $value): ?string
    {
        $reason = trim((string) ($value ?? ''));
        if ($reason === '') {
            return null;
        }
        if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
            throw new DomainException('El motivo por el que la orden se cierra sin costo debe tener al menos ' . self::MIN_REASON_LENGTH . ' caracteres.');
        }
        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new DomainException('El motivo por el que la orden se cierra sin costo no puede superar los ' . self::MAX_REASON_LENGTH . ' caracteres.');
        }

        return $reason;
    }

    /**
     * Con el catálogo habilitado, cerrar sin conceptos, sin importes y sin motivo es un
     * cero mudo: se rechaza. Sin el catálogo, el cierre se comporta como siempre.
     */
    public static function assertNotSilentlyZero(bool $usesConcepts, bool $hasRows, bool $hasAmounts, ?string $reason): void
    {
        if ($usesConcepts && ! $hasRows && ! $hasAmounts && $reason === null) {
            throw new DomainException('Informá los conceptos del servicio o indicá por qué esta orden se cierra sin costo.');
        }
    }
}
