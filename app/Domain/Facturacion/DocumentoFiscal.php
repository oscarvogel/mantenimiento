<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DomainException;

/**
 * Documento fiscal del receptor.
 *
 * El número se normaliza a dígitos: `20-12345678-9` es el mismo documento que
 * `20123456789`. La validez depende del tipo declarado:
 *
 * - CUIT (80): exactamente 11 dígitos.
 * - DNI (96): 7 u 8 dígitos.
 * - Otro tipo: entre 1 y 20 dígitos (ARCA manda `0` para consumidor final).
 *
 * Un cliente sin tipo o sin número no puede ser receptor: es el bloqueante
 * D4, no un dato opcional que se complete al emitir.
 */
final readonly class DocumentoFiscal
{
    public const CUIT = 80;
    public const DNI = 96;

    private function __construct(private int $tipo, private string $numero)
    {
    }

    public static function desde(?int $tipo, ?string $numero): self
    {
        if ($tipo === null || $tipo <= 0) {
            throw new DomainException('El cliente no tiene tipo de documento fiscal. Completá sus datos fiscales antes de facturar.');
        }

        $numero = trim((string) $numero);
        if ($numero === '') {
            throw new DomainException('El cliente no tiene número de documento fiscal. Completá sus datos fiscales antes de facturar.');
        }

        if (preg_match('/^[\d\s.\-]+$/', $numero) !== 1) {
            throw new DomainException('El documento fiscal del cliente solo puede contener dígitos, espacios, puntos y guiones.');
        }

        $digitos = (string) preg_replace('/\D+/', '', $numero);
        if ($digitos === '') {
            throw new DomainException('El documento fiscal del cliente no tiene dígitos.');
        }

        $longitud = strlen($digitos);

        if ($tipo === self::CUIT && $longitud !== 11) {
            throw new DomainException('El CUIT del cliente debe tener 11 dígitos.');
        }

        if ($tipo === self::DNI && ! in_array($longitud, [7, 8], true)) {
            throw new DomainException('El DNI del cliente debe tener 7 u 8 dígitos.');
        }

        if ($tipo !== self::CUIT && $tipo !== self::DNI && ($longitud < 1 || $longitud > 20)) {
            throw new DomainException('El número de documento del cliente debe tener entre 1 y 20 dígitos.');
        }

        return new self($tipo, $digitos);
    }

    public function tipo(): int
    {
        return $this->tipo;
    }

    public function numero(): string
    {
        return $this->numero;
    }
}
