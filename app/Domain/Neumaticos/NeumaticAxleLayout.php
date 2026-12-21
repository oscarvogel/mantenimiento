<?php

declare(strict_types=1);

namespace App\Domain\Neumaticos;

use DomainException;

/**
 * Configuración de ejes de una unidad para el armado de neumáticos por
 * posición: cuántos ejes tiene y si cada uno es simple o doble.
 *
 * Los ejes son contiguos desde 1. Un eje simple admite solo la rueda única
 * (`S`) de cada lado; uno doble, la exterior (`E`) y la interior (`I`). El
 * botón es opcional en la posición y no cambia lo que la configuración admite.
 */
final readonly class NeumaticAxleLayout
{
    public const SIMPLE = 'SIMPLE';
    public const DOBLE = 'DOBLE';
    public const MAX_AXLES = NeumaticPosition::MAX_AXLE;

    /**
     * @param array<int, string> $axles mapa eje (1..N) => SIMPLE|DOBLE, ordenado
     */
    private function __construct(private array $axles)
    {
    }

    /**
     * @param array<array-key, mixed> $axles mapa eje => tipo
     */
    public static function fromAxles(array $axles): self
    {
        $normalized = [];
        foreach ($axles as $rawAxis => $rawType) {
            $axisKey = is_string($rawAxis) ? trim($rawAxis) : $rawAxis;
            if (is_string($axisKey) && ctype_digit($axisKey)) {
                $axis = (int) $axisKey;
            } elseif (is_int($axisKey) && $axisKey > 0) {
                $axis = $axisKey;
            } else {
                throw new DomainException('Los ejes tienen que numerarse del 1 al N sin huecos ni repetidos.');
            }
            if (isset($normalized[$axis])) {
                throw new DomainException('Los ejes tienen que numerarse del 1 al N sin huecos ni repetidos.');
            }

            $type = is_string($rawType) ? mb_strtoupper(trim($rawType)) : '';
            if ($type === '') {
                throw new DomainException(sprintf('Falta indicar si el eje %d es simple o doble.', $axis));
            }
            if (! in_array($type, [self::SIMPLE, self::DOBLE], true)) {
                throw new DomainException(sprintf('El tipo del eje %d no es válido: usá SIMPLE o DOBLE.', $axis));
            }
            $normalized[$axis] = $type;
        }

        if ($normalized === []) {
            throw new DomainException('La configuración de ejes necesita al menos un eje.');
        }
        if (count($normalized) > self::MAX_AXLES) {
            throw new DomainException(sprintf('Un equipo no puede tener más de %d ejes.', self::MAX_AXLES));
        }

        ksort($normalized);
        if (array_keys($normalized) !== range(1, count($normalized))) {
            throw new DomainException('Los ejes tienen que numerarse del 1 al N sin huecos ni repetidos.');
        }

        return new self($normalized);
    }

    /**
     * @param array<int, mixed> $typesByAxle tipos indexados por número de eje
     */
    public static function fromCount(int $count, array $typesByAxle): self
    {
        if ($count < 1) {
            throw new DomainException('La configuración de ejes necesita al menos un eje.');
        }
        if ($count > self::MAX_AXLES) {
            throw new DomainException(sprintf('Un equipo no puede tener más de %d ejes.', self::MAX_AXLES));
        }

        $axles = [];
        for ($axle = 1; $axle <= $count; $axle++) {
            $axles[$axle] = $typesByAxle[$axle] ?? null;
        }

        return self::fromAxles($axles);
    }

    /**
     * Configuración sugerida cuando el equipo todavía no tiene una guardada:
     * tractor 3 ejes (1 simple, 2 dobles); semi 3 ejes dobles.
     */
    public static function suggested(bool $isTrailer): self
    {
        return $isTrailer
            ? self::fromAxles([1 => self::DOBLE, 2 => self::DOBLE, 3 => self::DOBLE])
            : self::fromAxles([1 => self::SIMPLE, 2 => self::DOBLE, 3 => self::DOBLE]);
    }

    /**
     * @return array<int, string> mapa eje => SIMPLE|DOBLE
     */
    public function axles(): array
    {
        return $this->axles;
    }

    public function axleCount(): int
    {
        return count($this->axles);
    }

    public function allows(NeumaticPosition $position): bool
    {
        $type = $this->axles[$position->axle] ?? null;
        if ($type === null) {
            return false;
        }

        return $type === self::SIMPLE
            ? $position->slot === NeumaticPosition::SINGLE
            : in_array($position->slot, [NeumaticPosition::OUTER, NeumaticPosition::INNER], true);
    }

    /**
     * Posiciones libres/ocupables que genera la configuración: por cada eje y
     * cada lado, la rueda única del simple o las dos de un doble.
     *
     * @return list<NeumaticPosition>
     */
    public function positions(): array
    {
        $positions = [];
        foreach ($this->axles as $axle => $type) {
            foreach ([NeumaticPosition::LEFT, NeumaticPosition::RIGHT] as $side) {
                $slots = $type === self::SIMPLE
                    ? [NeumaticPosition::SINGLE]
                    : [NeumaticPosition::OUTER, NeumaticPosition::INNER];
                foreach ($slots as $slot) {
                    $positions[] = new NeumaticPosition($axle, $side, $slot);
                }
            }
        }

        return $positions;
    }
}
