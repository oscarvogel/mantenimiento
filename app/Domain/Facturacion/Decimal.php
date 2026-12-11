<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DomainException;

/**
 * Aritmética decimal determinista para Facturación.
 *
 * Los importes se manipulan como enteros escalados (por ejemplo, "1210.00" a
 * escala 2 es 121000) para que el redondeo no dependa del error binario del
 * punto flotante. El valor decimal solo se materializa al persistir o al
 * exponerlo a ARCA.
 *
 * Todas las cantidades de este contexto son no negativas. Los métodos que
 * multiplican comprueban el desbordamiento antes de operar: un `int` de PHP
 * convertido en silencio a `float` rompería la regla de negocio más cara de
 * facturación.
 */
final class Decimal
{
    private const DIGITOS_MAXIMOS = 18;

    /** Convierte un decimal no negativo a entero escalado. */
    public static function parse(string $valor, int $escala, string $campo): int
    {
        if ($escala < 0 || $escala > 9) {
            throw new DomainException('La escala decimal de ' . $campo . ' no es válida.');
        }

        $valor = trim($valor);
        $patron = $escala === 0
            ? '/^\d+$/'
            : '/^\d+(?:\.\d{1,' . $escala . '})?$/';

        if (preg_match($patron, $valor) !== 1) {
            throw new DomainException(
                'El valor de ' . $campo . ' debe ser un decimal no negativo con hasta ' . $escala . ' decimales.'
            );
        }

        $partes = explode('.', $valor, 2);
        $entero = ltrim($partes[0], '0');
        $entero = $entero === '' ? '0' : $entero;
        $decimales = str_pad($partes[1] ?? '', $escala, '0');
        $digitos = $entero . $decimales;

        if (strlen($digitos) > self::DIGITOS_MAXIMOS) {
            throw new DomainException('El valor de ' . $campo . ' es demasiado grande.');
        }

        return (int) $digitos;
    }

    /** Representación con punto decimal y la escala indicada. */
    public static function format(int $escalado, int $escala): string
    {
        if ($escalado < 0) {
            throw new DomainException('No se formatea un valor decimal negativo en Facturación.');
        }

        if ($escala === 0) {
            return (string) $escalado;
        }

        $divisor = 10 ** $escala;
        $entero = intdiv($escalado, $divisor);
        $fraccion = $escalado % $divisor;

        return $entero . '.' . str_pad((string) $fraccion, $escala, '0', STR_PAD_LEFT);
    }

    /** Re-escala con redondeo half-up. Solo se usa hacia menos decimales. */
    public static function rescale(int $valor, int $desdeEscala, int $hastaEscala): int
    {
        if ($desdeEscala === $hastaEscala) {
            return $valor;
        }

        if ($hastaEscala > $desdeEscala) {
            $factor = 10 ** ($hastaEscala - $desdeEscala);
            if ($valor !== 0 && $factor > intdiv(PHP_INT_MAX, $valor)) {
                throw new DomainException('El importe es demasiado grande para calcularlo.');
            }

            return $valor * $factor;
        }

        $divisor = 10 ** ($desdeEscala - $hastaEscala);

        return intdiv($valor + intdiv($divisor, 2), $divisor);
    }

    /** Multiplica dos enteros escalados y devuelve el resultado en otra escala. */
    public static function multiply(int $a, int $aEscala, int $b, int $bEscala, int $resultadoEscala): int
    {
        if ($a !== 0 && $b > intdiv(PHP_INT_MAX, $a)) {
            throw new DomainException('El importe es demasiado grande para calcularlo.');
        }

        return self::rescale($a * $b, $aEscala + $bEscala, $resultadoEscala);
    }

    /** Aplica un porcentaje (escala 3) a una base escalada. */
    public static function percentage(int $base, int $baseEscala, string $porcentaje, int $resultadoEscala): int
    {
        $porcentajeEscalado = self::parse($porcentaje, 3, 'alícuota de IVA');

        if ($base !== 0 && $porcentajeEscalado > intdiv(PHP_INT_MAX, $base)) {
            throw new DomainException('El importe del IVA es demasiado grande para calcularlo.');
        }

        $producto = $base * $porcentajeEscalado;

        // El producto está a escala baseEscala + 3 y hay que dividirlo por 100.
        return self::rescale($producto, $baseEscala + 5, $resultadoEscala);
    }

    public static function sum(int ...$valores): int
    {
        $total = 0;
        foreach ($valores as $valor) {
            if ($valor > 0 && $total > PHP_INT_MAX - $valor) {
                throw new DomainException('La suma de importes es demasiado grande.');
            }
            $total += $valor;
        }

        return $total;
    }
}
