<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DomainException;

/**
 * Renglón del comprobante.
 *
 * El importe no se recibe: se deriva de cantidad × precio y se redondea a los
 * dos decimales que persiste la columna `importe`. Para el cálculo de netos
 * se conserva además el valor a cuatro decimales, porque el total se redondea
 * una sola vez al resultado y no renglón por renglón.
 */
final class DetalleComprobante
{
    private readonly TextoEnriquecido $descripcion;

    private readonly Importe $importe;

    public function __construct(
        private readonly int $secuencia,
        string $descripcion,
        private readonly Cantidad $cantidad,
        private readonly PrecioUnitario $precioUnitario,
        private readonly AlicuotaIva $alicuota,
        private readonly ?int $equipoId = null,
        private ?int $id = null,
    ) {
        if ($secuencia <= 0) {
            throw new DomainException('La secuencia del renglón debe ser mayor que cero.');
        }

        $texto = TextoEnriquecido::desde($descripcion);
        if ($texto->esVacio()) {
            throw new DomainException('La descripción del renglón es obligatoria.');
        }

        if ($texto->longitud() > TextoEnriquecido::MAX_CARACTERES) {
            throw new DomainException('La descripción del renglón admite hasta 5000 caracteres.');
        }

        if ($equipoId !== null && $equipoId <= 0) {
            throw new DomainException('El equipo asociado al renglón no es válido.');
        }

        if ($id !== null && $id <= 0) {
            throw new DomainException('El renglón no tiene una identidad válida.');
        }

        $this->descripcion = $texto;
        $this->importe = Importe::desdeCentavos(Decimal::rescale($this->importeCuatroDecimales(), 4, 2));
    }

    /** Reconstruye el renglón desde persistencia sin recalcular nada histórico. */
    public static function reconstituir(
        int $id,
        int $secuencia,
        string $descripcion,
        Cantidad $cantidad,
        PrecioUnitario $precioUnitario,
        AlicuotaIva $alicuota,
        ?int $equipoId,
    ): self {
        return new self($secuencia, $descripcion, $cantidad, $precioUnitario, $alicuota, $equipoId, $id);
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function secuencia(): int
    {
        return $this->secuencia;
    }

    /** HTML canónico saneado del texto enriquecido. */
    public function descripcion(): string
    {
        return $this->descripcion->html();
    }

    public function cantidad(): Cantidad
    {
        return $this->cantidad;
    }

    public function precioUnitario(): PrecioUnitario
    {
        return $this->precioUnitario;
    }

    public function importe(): Importe
    {
        return $this->importe;
    }

    /** Importe exacto (cuatro decimales) que usa el cálculo de netos. */
    public function importeCuatroDecimales(): int
    {
        return Decimal::multiply(
            $this->cantidad->escalaCuatro(),
            4,
            $this->precioUnitario->escalaCuatro(),
            4,
            4,
        );
    }

    public function alicuota(): AlicuotaIva
    {
        return $this->alicuota;
    }

    public function alicuotaIvaId(): ?int
    {
        return $this->alicuota->id;
    }

    public function alicuotaPorcentaje(): string
    {
        return $this->alicuota->porcentaje;
    }

    public function alicuotaCodigoArca(): ?int
    {
        return $this->alicuota->codigoArca;
    }

    public function alicuotaClave(): string
    {
        return $this->alicuota->clave();
    }

    public function equipoId(): ?int
    {
        return $this->equipoId;
    }

    /** El repositorio asigna la identidad luego de insertar el renglón. */
    public function asignarId(int $id): void
    {
        if ($id <= 0 || $this->id !== null) {
            throw new DomainException('El renglón no puede recibir esa identidad.');
        }

        $this->id = $id;
    }
}
