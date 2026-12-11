<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DomainException;

/**
 * Clave de idempotencia de la emisión.
 *
 * Se genera antes de llamar a ARCA y se guarda en
 * `comprobantes_venta.external_reference`, con un índice único por empresa.
 * Ante un timeout se consulta el estado con esta misma referencia: nunca se
 * emite una segunda vez con otra clave mientras el estado sea incierto.
 */
final readonly class ReferenciaExterna
{
    private const MAXIMO = 64;

    private function __construct(private string $valor)
    {
    }

    public static function desde(string $valor): self
    {
        $valor = trim($valor);

        if ($valor === '') {
            throw new DomainException('La referencia externa del comprobante es obligatoria.');
        }

        if (strlen($valor) > self::MAXIMO) {
            throw new DomainException('La referencia externa del comprobante admite hasta ' . self::MAXIMO . ' caracteres.');
        }

        if (preg_match('/^[A-Za-z0-9._:\-]+$/', $valor) !== 1) {
            throw new DomainException('La referencia externa del comprobante solo puede contener letras, números, punto, guión, guión bajo y dos puntos.');
        }

        return new self($valor);
    }

    public function valor(): string
    {
        return $this->valor;
    }
}
