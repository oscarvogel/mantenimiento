<?php

declare(strict_types=1);

namespace App\Domain\Measurement;

/**
 * Reconstruye una lectura de odómetro tomada de un tablero de 6 dígitos.
 *
 * Algunos tableros (por ejemplo tacógrafos) muestran solo los seis dígitos
 * enteros sin la cifra de millones: un camión con 1.018.188,9 km muestra
 * `018188.9`. La IA o el chofer leen 18.188, que parece menor al kilometraje
 * actual. Si el equipo ya pasó el millón y la diferencia entre el valor
 * reconstruido y el actual es chica, el valor completo es inequívoco y se
 * propone para que el chofer lo confirme; nunca se acepta en silencio.
 *
 * También cubre el cruce de un millón a otro: con 1.999.000 km y una lectura
 * visible de 2.100, el candidato es 2.002.100 (Km actual + 3.100).
 */
final readonly class OdometroSinMillon
{
    public const MODULO = 1_000_000;
    public const TOLERANCIA_KM = 5000;

    public function __construct(
        private ?int $kmLeido,
        private ?int $kmActual,
    ) {
    }

    /**
     * Devuelve el kilometraje completo propuesto o null si la lectura no
     * corresponde a un tablero de 6 dígitos o si la reconstrucción no es
     * confiable.
     */
    public function reconstruido(): ?int
    {
        if ($this->kmLeido === null || $this->kmActual === null) {
            return null;
        }
        if ($this->kmActual < self::MODULO) {
            return null;
        }
        if ($this->kmLeido < 0 || $this->kmLeido >= self::MODULO) {
            return null;
        }
        if ($this->kmLeido >= $this->kmActual) {
            return null;
        }

        $candidato = intdiv($this->kmActual, self::MODULO) * self::MODULO + $this->kmLeido;
        if ($candidato < $this->kmActual) {
            $candidato += self::MODULO;
        }

        // Si el valor visible coincide con los seis dígitos actuales el
        // candidato es igual al actual, no un avance: no hay nada que
        // reconstruir y se mantiene el rechazo por km_lower.
        if ($candidato <= $this->kmActual) {
            return null;
        }

        return ($candidato - $this->kmActual) <= self::TOLERANCIA_KM
            ? $candidato
            : null;
    }
}
