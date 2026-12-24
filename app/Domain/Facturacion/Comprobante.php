<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DateTimeImmutable;
use DomainException;

/**
 * Comprobante de venta: raíz del agregado de Facturación.
 *
 * Nace en BORRADOR, sin número y sin CAE. ARCA asigna el número al autorizar;
 * el comprobante no lo conoce antes. Las transiciones válidas son:
 *
 *     BORRADOR  -> AUTORIZADO | RECHAZADO | PENDIENTE | ERROR
 *     PENDIENTE -> AUTORIZADO | RECHAZADO | ERROR
 *
 * AUTORIZADO, RECHAZADO y ERROR son definitivos: una reemisión con otra
 * referencia crea otro comprobante, nunca cambia el estado de este. Cada
 * transición deja una fila en el historial append-only. Un comprobante
 * PENDIENTE puede sumar novedades al historial sin cambiar de estado.
 *
 * Las invariantes se validan acá y no en el caso de uso: al menos un renglón,
 * secuencia única, importes no negativos, total igual a neto + IVA + tributos,
 * número solo después de autorizar y coherencia entre estado, número y CAE.
 */
final class Comprobante
{
    public const BORRADOR = 'BORRADOR';
    public const AUTORIZADO = 'AUTORIZADO';
    public const RECHAZADO = 'RECHAZADO';
    public const PENDIENTE = 'PENDIENTE';
    public const ERROR = 'ERROR';

    public const ESTADOS = [
        self::BORRADOR,
        self::AUTORIZADO,
        self::RECHAZADO,
        self::PENDIENTE,
        self::ERROR,
    ];

    private ?int $id;

    private string $moneda;

    private string $cotizacion;

    private ?int $numero;

    private string $estado;

    private ?string $cae;

    private ?DateTimeImmutable $caeVencimiento;

    private ?DateTimeImmutable $fechaServicioDesde;

    private ?DateTimeImmutable $fechaServicioHasta;

    private ?DateTimeImmutable $fechaVencimientoPago;

    private ?TextoEnriquecido $observaciones;

    private readonly ?Exportacion $exportacion;

    /** @var list<DetalleComprobante> */
    private readonly array $renglones;

    /** @var list<EstadoComprobante> */
    private array $historial;

    /**
     * @param list<DetalleComprobante> $renglones
     * @param list<EstadoComprobante> $historial
     */
    private function __construct(
        private readonly int $empresaId,
        private readonly int $clienteId,
        private readonly int $tipoComprobante,
        private readonly int $puntoVenta,
        private readonly ReferenciaExterna $referenciaExterna,
        private readonly DateTimeImmutable $fecha,
        private readonly int $concepto,
        private readonly Importe $impNeto,
        private readonly Importe $impIva,
        private readonly Importe $impTotal,
        private readonly Importe $impTrib,
        private readonly Importe $impTotConc,
        private readonly Importe $impOpEx,
        array $renglones,
        ?int $id,
        ?int $numero,
        string $moneda,
        string $cotizacion,
        string $estado,
        ?string $cae,
        ?DateTimeImmutable $caeVencimiento,
        ?DateTimeImmutable $fechaServicioDesde,
        ?DateTimeImmutable $fechaServicioHasta,
        ?DateTimeImmutable $fechaVencimientoPago,
        ?string $observaciones,
        array $historial,
        ?Exportacion $exportacion = null,
    ) {
        if ($empresaId <= 0 || $clienteId <= 0) {
            throw new DomainException('El comprobante necesita empresa y cliente.');
        }

        if ($tipoComprobante <= 0) {
            throw new DomainException('El tipo de comprobante debe ser válido.');
        }

        if ($puntoVenta < 1 || $puntoVenta > 9999) {
            throw new DomainException('El punto de venta debe estar entre 1 y 9999.');
        }

        if (! in_array($concepto, [1, 2, 3], true)) {
            throw new DomainException('El concepto debe ser 1 (productos), 2 (servicios) o 3 (productos y servicios).');
        }

        $moneda = strtoupper(trim($moneda));
        if (preg_match('/^[A-Z0-9]{3}$/', $moneda) !== 1) {
            throw new DomainException('La moneda del comprobante debe ser un código de tres caracteres.');
        }

        $cotizacionEscalada = Decimal::parse($cotizacion, 4, 'cotización');
        if ($cotizacionEscalada <= 0) {
            throw new DomainException('La cotización del comprobante debe ser mayor que cero.');
        }

        if ($renglones === []) {
            throw new DomainException('El comprobante necesita al menos un renglón.');
        }

        $secuencias = [];
        foreach ($renglones as $renglon) {
            if (! $renglon instanceof DetalleComprobante) {
                throw new DomainException('El comprobante solo admite renglones de detalle válidos.');
            }

            if (isset($secuencias[$renglon->secuencia()])) {
                throw new DomainException('La secuencia ' . $renglon->secuencia() . ' está repetida en el comprobante.');
            }

            $secuencias[$renglon->secuencia()] = true;
        }

        if ($tipoComprobante === 19) {
            if ($exportacion === null) {
                throw new DomainException('La Factura E necesita los datos de exportación.');
            }

            if ($moneda !== 'DOL') {
                throw new DomainException('La Factura E solo se emite en dólares (DOL).');
            }

            foreach ($renglones as $renglon) {
                if ($renglon->alicuota()->escalaTres() !== 0) {
                    throw new DomainException('La Factura E no discrimina IVA: todos los renglones deben tener alícuota 0 %.');
                }

                if ($renglon->umed() === null || $renglon->umed() <= 0) {
                    throw new DomainException(
                        'El renglón ' . $renglon->secuencia() . ' necesita la unidad de medida de exportación.'
                    );
                }
            }

            if (! $impIva->esCero()) {
                throw new DomainException('La Factura E no discrimina IVA: el IVA debe ser cero.');
            }

            if (! $impNeto->igualA($impTotal)) {
                throw new DomainException('La Factura E no discrimina IVA: el neto debe ser igual al total.');
            }
        } else {
            if ($exportacion !== null) {
                throw new DomainException('Los datos de exportación solo aplican a una Factura E.');
            }

            foreach ($renglones as $renglon) {
                if (
                    $renglon->umed() !== null
                    || $renglon->codigoExportacion() !== null
                    || ! $renglon->bonificacion()->esCero()
                ) {
                    throw new DomainException(
                        'Los datos de exportación de los renglones solo se admiten en una Factura E.'
                    );
                }
            }
        }

        if (! in_array($estado, self::ESTADOS, true)) {
            throw new DomainException('El estado del comprobante no es válido.');
        }

        if ($id !== null && $id <= 0) {
            throw new DomainException('El comprobante no tiene una identidad válida.');
        }

        if ($estado === self::AUTORIZADO) {
            if ($numero === null || $numero <= 0) {
                throw new DomainException('Un comprobante autorizado debe tener un número asignado por ARCA.');
            }

            $cae = $cae === null ? null : trim($cae);
            if ($cae === null || $cae === '') {
                throw new DomainException('Un comprobante autorizado debe tener CAE.');
            }

            if (mb_strlen($cae) > 20) {
                throw new DomainException('El CAE del comprobante admite hasta 20 caracteres.');
            }
        } else {
            if ($numero !== null) {
                throw new DomainException('El número del comprobante solo existe después de autorizado.');
            }

            if ($cae !== null || $caeVencimiento !== null) {
                throw new DomainException('El CAE y su vencimiento solo existen en un comprobante autorizado.');
            }
        }

        $totalEsperado = $impNeto
            ->sumar($impIva)
            ->sumar($impTrib)
            ->sumar($impTotConc)
            ->sumar($impOpEx);

        if (! $impTotal->igualA($totalEsperado)) {
            throw new DomainException('El total del comprobante debe ser igual a neto + IVA + tributos.');
        }

        $historial = array_values($historial);
        foreach ($historial as $estadoPersistido) {
            if (! $estadoPersistido instanceof EstadoComprobante) {
                throw new DomainException('El historial del comprobante solo admite estados válidos.');
            }
        }

        if ($historial === []) {
            if ($estado !== self::BORRADOR) {
                throw new DomainException('Un comprobante fuera de borrador debe tener historial.');
            }
        } else {
            $ultimo = $historial[array_key_last($historial)];
            if ($ultimo->estado() !== $estado) {
                throw new DomainException('El último estado del historial no coincide con el estado del comprobante.');
            }
        }

        $this->id = $id;
        $this->moneda = $moneda;
        $this->cotizacion = Decimal::format($cotizacionEscalada, 4);
        $this->numero = $numero;
        $this->estado = $estado;
        $this->cae = $estado === self::AUTORIZADO ? trim((string) $cae) : null;
        $this->caeVencimiento = $estado === self::AUTORIZADO ? $caeVencimiento : null;
        $this->fechaServicioDesde = $fechaServicioDesde;
        $this->fechaServicioHasta = $fechaServicioHasta;
        $this->fechaVencimientoPago = $fechaVencimientoPago;
        $this->observaciones = self::textoObservaciones($observaciones);
        $this->exportacion = $exportacion;
        $this->renglones = array_values($renglones);
        $this->historial = $historial;
    }

    /**
     * Crea el borrador y calcula sus totales con el servicio de dominio. Es la
     * única puerta de creación: no se puede construir un comprobante nuevo con
     * totales que no surjan de sus renglones.
     *
     * @param list<DetalleComprobante> $renglones
     */
    public static function crearBorrador(
        int $empresaId,
        int $clienteId,
        int $tipoComprobante,
        int $puntoVenta,
        ReferenciaExterna $referenciaExterna,
        DateTimeImmutable $fecha,
        int $concepto,
        array $renglones,
        string $moneda = 'PES',
        string $cotizacion = '1.0000',
        ?DateTimeImmutable $fechaServicioDesde = null,
        ?DateTimeImmutable $fechaServicioHasta = null,
        ?DateTimeImmutable $fechaVencimientoPago = null,
        ?string $observaciones = null,
        ?Exportacion $exportacion = null,
    ): self {
        if ($observaciones !== null) {
            $texto = TextoEnriquecido::desde($observaciones);
            if ($texto->longitud() > TextoEnriquecido::MAX_CARACTERES) {
                throw new DomainException('Las observaciones admiten hasta 5000 caracteres.');
            }
        }

        $calculo = (new CalculoDeNetos())->calcular($renglones);
        if ($tipoComprobante === 19) {
            [$fechaServicioDesde, $fechaServicioHasta, $fechaVencimientoPago] = [null, null, null];
        } else {
            [$fechaServicioDesde, $fechaServicioHasta, $fechaVencimientoPago] = self::fechasDeServicio(
                $concepto,
                $fecha,
                $fechaServicioDesde,
                $fechaServicioHasta,
                $fechaVencimientoPago,
            );
        }

        return new self(
            empresaId: $empresaId,
            clienteId: $clienteId,
            tipoComprobante: $tipoComprobante,
            puntoVenta: $puntoVenta,
            referenciaExterna: $referenciaExterna,
            fecha: $fecha,
            concepto: $concepto,
            impNeto: $calculo->impNeto,
            impIva: $calculo->impIva,
            impTotal: $calculo->impTotal,
            impTrib: Importe::cero(),
            impTotConc: Importe::cero(),
            impOpEx: Importe::cero(),
            renglones: $renglones,
            id: null,
            numero: null,
            moneda: $moneda,
            cotizacion: $cotizacion,
            estado: self::BORRADOR,
            cae: null,
            caeVencimiento: null,
            fechaServicioDesde: $fechaServicioDesde,
            fechaServicioHasta: $fechaServicioHasta,
            fechaVencimientoPago: $fechaVencimientoPago,
            observaciones: $observaciones,
            historial: [],
            exportacion: $exportacion,
        );
    }

    /**
     * Reconstruye el agregado desde persistencia. No recalcula los totales
     * contra el catálogo de IVA actual: si una alícuota cambió después de
     * emitir, los importes persistidos siguen siendo la verdad.
     *
     * @param list<DetalleComprobante> $renglones
     * @param list<EstadoComprobante> $historial
     */
    public static function reconstituir(
        int $id,
        int $empresaId,
        int $clienteId,
        int $tipoComprobante,
        int $puntoVenta,
        ?int $numero,
        ReferenciaExterna $referenciaExterna,
        DateTimeImmutable $fecha,
        int $concepto,
        string $moneda,
        string $cotizacion,
        Importe $impNeto,
        Importe $impIva,
        Importe $impTotal,
        Importe $impTrib,
        Importe $impTotConc,
        Importe $impOpEx,
        string $estado,
        ?string $cae,
        ?DateTimeImmutable $caeVencimiento,
        ?string $observaciones,
        array $renglones,
        array $historial,
        ?DateTimeImmutable $fechaServicioDesde = null,
        ?DateTimeImmutable $fechaServicioHasta = null,
        ?DateTimeImmutable $fechaVencimientoPago = null,
        ?Exportacion $exportacion = null,
    ): self {
        return new self(
            empresaId: $empresaId,
            clienteId: $clienteId,
            tipoComprobante: $tipoComprobante,
            puntoVenta: $puntoVenta,
            referenciaExterna: $referenciaExterna,
            fecha: $fecha,
            concepto: $concepto,
            impNeto: $impNeto,
            impIva: $impIva,
            impTotal: $impTotal,
            impTrib: $impTrib,
            impTotConc: $impTotConc,
            impOpEx: $impOpEx,
            renglones: $renglones,
            id: $id,
            numero: $numero,
            moneda: $moneda,
            cotizacion: $cotizacion,
            estado: $estado,
            cae: $cae,
            caeVencimiento: $caeVencimiento,
            fechaServicioDesde: $fechaServicioDesde,
            fechaServicioHasta: $fechaServicioHasta,
            fechaVencimientoPago: $fechaVencimientoPago,
            observaciones: $observaciones,
            historial: $historial,
            exportacion: $exportacion,
        );
    }

    public function autorizar(
        int $numero,
        string $cae,
        ?DateTimeImmutable $caeVencimiento,
        DateTimeImmutable $ahora,
        ?string $codigo = null,
        ?string $detalle = null,
    ): void {
        $this->assertPuedeTransicionarA(self::AUTORIZADO);

        if ($numero <= 0) {
            throw new DomainException('No se puede autorizar un comprobante sin un número válido de ARCA.');
        }

        $cae = trim($cae);
        if ($cae === '') {
            throw new DomainException('No se puede autorizar un comprobante sin CAE.');
        }

        if (mb_strlen($cae) > 20) {
            throw new DomainException('El CAE del comprobante admite hasta 20 caracteres.');
        }

        $this->numero = $numero;
        $this->cae = $cae;
        $this->caeVencimiento = $caeVencimiento;
        $this->estado = self::AUTORIZADO;
        // El detalle de ARCA vive solo en el historial: las observaciones del
        // usuario nunca se pisan con el resultado de la autorización.
        $this->historial[] = new EstadoComprobante(self::AUTORIZADO, $ahora, $codigo, $detalle);
    }

    public function rechazar(?string $codigo, ?string $detalle, DateTimeImmutable $ahora): void
    {
        $this->assertPuedeTransicionarA(self::RECHAZADO);
        $this->limpiarResultadoSinCae($detalle, $codigo, self::RECHAZADO, $ahora);
    }

    public function marcarPendiente(?string $codigo, ?string $detalle, DateTimeImmutable $ahora): void
    {
        $this->assertPuedeTransicionarA(self::PENDIENTE);
        $this->limpiarResultadoSinCae($detalle, $codigo, self::PENDIENTE, $ahora);
    }

    /**
     * Suma una novedad al historial de un comprobante que ya está PENDIENTE,
     * sin cambiar de estado. La usa la emisión cuando el portal no respondió:
     * el estado sigue siendo incierto, pero el historial debe dejarlo dicho.
     */
    public function registrarNovedadPendiente(?string $codigo, ?string $detalle, DateTimeImmutable $ahora): void
    {
        if ($this->estado !== self::PENDIENTE) {
            throw new DomainException('Solo un comprobante pendiente admite novedades en su historial.');
        }

        $this->historial[] = new EstadoComprobante(self::PENDIENTE, $ahora, $codigo, $detalle);
    }

    public function marcarError(?string $codigo, ?string $detalle, DateTimeImmutable $ahora): void
    {
        $this->assertPuedeTransicionarA(self::ERROR);
        $this->limpiarResultadoSinCae($detalle, $codigo, self::ERROR, $ahora);
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function empresaId(): int
    {
        return $this->empresaId;
    }

    public function clienteId(): int
    {
        return $this->clienteId;
    }

    public function tipoComprobante(): int
    {
        return $this->tipoComprobante;
    }

    public function puntoVenta(): int
    {
        return $this->puntoVenta;
    }

    public function numero(): ?int
    {
        return $this->numero;
    }

    public function referenciaExterna(): ReferenciaExterna
    {
        return $this->referenciaExterna;
    }

    public function fecha(): DateTimeImmutable
    {
        return $this->fecha;
    }

    public function concepto(): int
    {
        return $this->concepto;
    }

    public function moneda(): string
    {
        return $this->moneda;
    }

    public function cotizacion(): string
    {
        return $this->cotizacion;
    }

    public function impNeto(): Importe
    {
        return $this->impNeto;
    }

    public function impIva(): Importe
    {
        return $this->impIva;
    }

    public function impTotal(): Importe
    {
        return $this->impTotal;
    }

    public function impTrib(): Importe
    {
        return $this->impTrib;
    }

    public function impTotConc(): Importe
    {
        return $this->impTotConc;
    }

    public function impOpEx(): Importe
    {
        return $this->impOpEx;
    }

    public function estado(): string
    {
        return $this->estado;
    }

    public function cae(): ?string
    {
        return $this->cae;
    }

    public function caeVencimiento(): ?DateTimeImmutable
    {
        return $this->caeVencimiento;
    }

    public function fechaServicioDesde(): ?DateTimeImmutable
    {
        return $this->fechaServicioDesde;
    }

    public function fechaServicioHasta(): ?DateTimeImmutable
    {
        return $this->fechaServicioHasta;
    }

    public function fechaVencimientoPago(): ?DateTimeImmutable
    {
        return $this->fechaVencimientoPago;
    }

    /** HTML canónico de las observaciones del usuario, o null si no hay. */
    public function observaciones(): ?string
    {
        return $this->observaciones?->html();
    }

    public function exportacion(): ?Exportacion
    {
        return $this->exportacion;
    }

    /** @return list<DetalleComprobante> */
    public function renglones(): array
    {
        return $this->renglones;
    }

    /** @return list<EstadoComprobante> */
    public function historial(): array
    {
        return $this->historial;
    }

    public function ultimoEstado(): ?EstadoComprobante
    {
        return $this->historial === [] ? null : $this->historial[array_key_last($this->historial)];
    }

    public function calculoNetos(): ResultadoNetos
    {
        return (new CalculoDeNetos())->calcular($this->renglones);
    }

    /** El repositorio asigna la identidad luego de insertar la cabecera. */
    public function asignarId(int $id): void
    {
        if ($id <= 0 || $this->id !== null) {
            throw new DomainException('El comprobante no puede recibir esa identidad.');
        }

        $this->id = $id;
    }

    private function assertPuedeTransicionarA(string $nuevo): void
    {
        if ($this->estado === self::AUTORIZADO) {
            throw new DomainException('Un comprobante autorizado no cambia de estado.');
        }

        if ($this->estado === self::RECHAZADO || $this->estado === self::ERROR) {
            throw new DomainException('El comprobante ya tiene un resultado definitivo y no cambia de estado.');
        }

        if (! in_array($nuevo, self::ESTADOS, true) || $nuevo === self::BORRADOR) {
            throw new DomainException('El estado de destino del comprobante no es válido.');
        }

        if ($this->estado === self::PENDIENTE && $nuevo === self::PENDIENTE) {
            throw new DomainException('El comprobante ya está pendiente.');
        }
    }

    private function limpiarResultadoSinCae(
        ?string $detalle,
        ?string $codigo,
        string $estado,
        DateTimeImmutable $ahora,
    ): void {
        $this->numero = null;
        $this->cae = null;
        $this->caeVencimiento = null;
        $this->estado = $estado;
        // Igual que en `autorizar()`: el detalle de ARCA queda solo en el
        // historial y no reemplaza las observaciones del usuario.
        $this->historial[] = new EstadoComprobante($estado, $ahora, $codigo, $detalle);
    }

    /**
     * Observaciones al construir/reconstituir: se sanean sin validar la
     * longitud, para que un texto legado largo no rompa la lectura de un
     * comprobante existente. La validación de los 5000 caracteres vive en
     * `crearBorrador()`.
     */
    private static function textoObservaciones(?string $observaciones): ?TextoEnriquecido
    {
        if ($observaciones === null) {
            return null;
        }

        $texto = TextoEnriquecido::desde($observaciones);

        return $texto->esVacio() ? null : $texto;
    }

    /**
     * Fechas de servicio de ARCA (campos 10049): con concepto 2 o 3 son
     * obligatorias y deben ser coherentes; con concepto 1 se descartan. La
     * regla vive en el dominio porque un comprobante de servicios sin período
     * no es un comprobante válido, venga de la pantalla que venga.
     *
     * @return array{0:?DateTimeImmutable,1:?DateTimeImmutable,2:?DateTimeImmutable}
     */
    private static function fechasDeServicio(
        int $concepto,
        DateTimeImmutable $fecha,
        ?DateTimeImmutable $desde,
        ?DateTimeImmutable $hasta,
        ?DateTimeImmutable $vencimientoPago,
    ): array {
        if ($concepto === 1) {
            return [null, null, null];
        }

        if ($desde === null) {
            throw new DomainException('Indicá desde cuándo se prestó el servicio.');
        }

        if ($hasta === null) {
            throw new DomainException('Indicá hasta cuándo se prestó el servicio.');
        }

        if ($vencimientoPago === null) {
            throw new DomainException('Indicá la fecha de vencimiento del pago.');
        }

        if ($desde->format('Y-m-d') > $hasta->format('Y-m-d')) {
            throw new DomainException('La fecha de inicio del servicio no puede ser posterior a la de fin.');
        }

        if ($vencimientoPago->format('Y-m-d') < $fecha->format('Y-m-d')) {
            throw new DomainException('El vencimiento del pago no puede ser anterior a la fecha del comprobante.');
        }

        return [$desde, $hasta, $vencimientoPago];
    }
}
