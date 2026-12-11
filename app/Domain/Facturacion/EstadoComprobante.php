<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DateTimeImmutable;
use DomainException;

/**
 * Una fila del historial append-only `comprobantes_venta_estados`.
 *
 * Cada transición real del comprobante agrega una instancia. `id` es null
 * hasta que el repositorio la inserta: así un `save()` posterior no duplica
 * la traza.
 */
final class EstadoComprobante
{
    public function __construct(
        private readonly string $estado,
        private readonly DateTimeImmutable $fecha,
        private readonly ?string $codigo = null,
        private readonly ?string $detalle = null,
        private ?int $id = null,
    ) {
        if (! in_array($estado, Comprobante::ESTADOS, true)) {
            throw new DomainException('El estado del comprobante no es válido.');
        }

        if ($this->codigo !== null && mb_strlen($this->codigo) > 20) {
            throw new DomainException('El código del estado del comprobante admite hasta 20 caracteres.');
        }

        if ($id !== null && $id <= 0) {
            throw new DomainException('El registro del historial del comprobante no tiene una identidad válida.');
        }
    }

    public function estado(): string
    {
        return $this->estado;
    }

    public function fecha(): DateTimeImmutable
    {
        return $this->fecha;
    }

    public function codigo(): ?string
    {
        return $this->codigo;
    }

    public function detalle(): ?string
    {
        return $this->detalle;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    /** Marca la fila como persistida para no volver a insertarla. */
    public function marcarPersistido(int $id): void
    {
        if ($this->id !== null) {
            throw new DomainException('El registro del historial del comprobante ya está persistido.');
        }

        if ($id <= 0) {
            throw new DomainException('El registro del historial del comprobante no tiene una identidad válida.');
        }

        $this->id = $id;
    }
}
