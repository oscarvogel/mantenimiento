<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Facturacion;

use App\Domain\Facturacion\AlicuotaIva;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\DetalleComprobante;
use App\Domain\Facturacion\EstadoComprobante;
use App\Domain\Facturacion\Exportacion;
use App\Domain\Facturacion\Importe;
use App\Domain\Facturacion\PrecioUnitario;
use App\Domain\Facturacion\ReferenciaExterna;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ComprobanteTest extends TestCase
{
    private const AHORA = '2026-12-11 10:00:00';

    public function testUnBorradorCalculaLosTotalesYNoTieneNumero(): void
    {
        $comprobante = $this->borrador();

        self::assertSame(Comprobante::BORRADOR, $comprobante->estado());
        self::assertNull($comprobante->numero());
        self::assertNull($comprobante->cae());
        self::assertSame('100.00', $comprobante->impNeto()->valor());
        self::assertSame('21.00', $comprobante->impIva()->valor());
        self::assertSame('121.00', $comprobante->impTotal()->valor());
        self::assertCount(1, $comprobante->renglones());
        self::assertSame([], $comprobante->historial());
    }

    public function testRechazaUnComprobanteSinRenglones(): void
    {
        $this->expectException(DomainException::class);

        Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('ref-1'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [],
        );
    }

    public function testRechazaUnaSecuenciaRepetidaDentroDelComprobante(): void
    {
        $this->expectException(DomainException::class);

        Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('ref-1'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [$this->renglon(1), $this->renglon(1)],
        );
    }

    public function testRechazaCantidadOPrecioNegativos(): void
    {
        $this->expectException(DomainException::class);

        $this->renglon(1, '-1.0000');
    }

    public function testElImporteDelRenglonEsCantidadPorPrecio(): void
    {
        $renglon = new DetalleComprobante(
            1,
            'Servicio',
            Cantidad::desdeString('1.5000'),
            PrecioUnitario::desdeString('10.0000'),
            new AlicuotaIva(5, '21.000'),
        );

        self::assertSame('15.00', $renglon->importe()->valor());
        self::assertSame('1.5000', $renglon->cantidad()->valor());
        self::assertSame('10.0000', $renglon->precioUnitario()->valor());
    }

    public function testElNumeroSoloExisteDespuesDeAutorizar(): void
    {
        $this->expectException(DomainException::class);

        $this->reconstituir(Comprobante::BORRADOR, 42);
    }

    public function testElCaeSoloExisteEnUnComprobanteAutorizado(): void
    {
        $this->expectException(DomainException::class);

        $this->reconstituir(Comprobante::RECHAZADO, null, 'CAE-INEXISTENTE');
    }

    public function testElTotalDebeSerNetoMasIva(): void
    {
        $this->expectException(DomainException::class);

        $this->reconstituir(
            Comprobante::AUTORIZADO,
            42,
            '74123456789012',
            new DateTimeImmutable('2027-01-01'),
            [$this->historial(Comprobante::AUTORIZADO)],
            Importe::desdeString('122.00'),
        );
    }

    public function testAutorizarAsignaNumeroCaeYDejaSuFilaEnElHistorial(): void
    {
        $comprobante = $this->borrador();
        $vencimiento = new DateTimeImmutable('2027-01-01');

        $comprobante->autorizar(
            42,
            '74123456789012',
            $vencimiento,
            new DateTimeImmutable(self::AHORA),
            null,
            'Comprobante autorizado por ARCA',
        );

        self::assertSame(Comprobante::AUTORIZADO, $comprobante->estado());
        self::assertSame(42, $comprobante->numero());
        self::assertSame('74123456789012', $comprobante->cae());
        self::assertEquals($vencimiento, $comprobante->caeVencimiento());
        self::assertCount(1, $comprobante->historial());
        self::assertSame(Comprobante::AUTORIZADO, $comprobante->ultimoEstado()?->estado());
        self::assertSame('Comprobante autorizado por ARCA', $comprobante->ultimoEstado()?->detalle());
        self::assertNull($comprobante->observaciones(), 'El detalle de ARCA no pisa las observaciones del usuario.');
    }

    public function testUnComprobanteAutorizadoNoCambiaDeEstado(): void
    {
        $comprobante = $this->autorizado();

        $this->expectException(DomainException::class);
        $comprobante->rechazar('100', 'No debería cambiar', new DateTimeImmutable(self::AHORA));
    }

    public function testUnPendientePuedePasarAAutorizadoYDejaDosFilas(): void
    {
        $comprobante = $this->borrador();
        $ahora = new DateTimeImmutable(self::AHORA);

        $comprobante->marcarPendiente(null, 'El portal no respondió.', $ahora);
        $comprobante->autorizar(42, '74123456789012', null, $ahora);

        self::assertSame(Comprobante::AUTORIZADO, $comprobante->estado());
        self::assertCount(2, $comprobante->historial());
        self::assertSame(Comprobante::PENDIENTE, $comprobante->historial()[0]->estado());
        self::assertSame(Comprobante::AUTORIZADO, $comprobante->historial()[1]->estado());
    }

    public function testRechazarUnBorradorDejaSuEstadoYSuHistorial(): void
    {
        $comprobante = $this->borrador();

        $comprobante->rechazar('100', 'Importe inválido', new DateTimeImmutable(self::AHORA));

        self::assertSame(Comprobante::RECHAZADO, $comprobante->estado());
        self::assertNull($comprobante->numero());
        self::assertNull($comprobante->cae());
        self::assertCount(1, $comprobante->historial());
        self::assertSame('100', $comprobante->ultimoEstado()?->codigo());
        self::assertSame('Importe inválido', $comprobante->ultimoEstado()?->detalle());
        self::assertNull($comprobante->observaciones(), 'El detalle de ARCA no pisa las observaciones del usuario.');
    }

    public function testUnComprobanteDeServiciosExigeLasTresFechas(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('desde cuándo');

        Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('ref-servicio'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 2,
            renglones: [$this->renglon()],
        );
    }

    public function testElPeriodoDelServicioNoPuedeTerminarAntesDeEmpezar(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no puede ser posterior');

        Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('ref-servicio'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 2,
            renglones: [$this->renglon()],
            fechaServicioDesde: new DateTimeImmutable('2026-12-31'),
            fechaServicioHasta: new DateTimeImmutable('2026-12-01'),
            fechaVencimientoPago: new DateTimeImmutable('2026-12-11'),
        );
    }

    public function testElVencimientoDelPagoNoPuedeSerAnteriorAlComprobante(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('anterior a la fecha del comprobante');

        Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('ref-servicio'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 2,
            renglones: [$this->renglon()],
            fechaServicioDesde: new DateTimeImmutable('2026-11-01'),
            fechaServicioHasta: new DateTimeImmutable('2026-11-30'),
            fechaVencimientoPago: new DateTimeImmutable('2026-12-01'),
        );
    }

    public function testUnComprobanteDeServiciosConservaSusFechas(): void
    {
        $comprobante = Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('ref-servicio'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 2,
            renglones: [$this->renglon()],
            fechaServicioDesde: new DateTimeImmutable('2026-11-01'),
            fechaServicioHasta: new DateTimeImmutable('2026-11-30'),
            fechaVencimientoPago: new DateTimeImmutable('2026-12-11'),
        );

        self::assertSame('2026-11-01', $comprobante->fechaServicioDesde()?->format('Y-m-d'));
        self::assertSame('2026-11-30', $comprobante->fechaServicioHasta()?->format('Y-m-d'));
        self::assertSame('2026-12-11', $comprobante->fechaVencimientoPago()?->format('Y-m-d'));
    }

    public function testUnConceptoProductosDescartaLasFechasDeServicio(): void
    {
        $comprobante = Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('ref-producto'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [$this->renglon()],
            fechaServicioDesde: new DateTimeImmutable('2026-11-01'),
            fechaServicioHasta: new DateTimeImmutable('2026-11-30'),
            fechaVencimientoPago: new DateTimeImmutable('2026-12-11'),
        );

        self::assertNull($comprobante->fechaServicioDesde());
        self::assertNull($comprobante->fechaServicioHasta());
        self::assertNull($comprobante->fechaVencimientoPago());
    }

    public function testUnComprobanteViejoDeServiciosSinFechasSeReconstituyeSinFallar(): void
    {
        $comprobante = Comprobante::reconstituir(
            id: 1,
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            numero: null,
            referenciaExterna: ReferenciaExterna::desde('ref-vieja'),
            fecha: new DateTimeImmutable('2026-11-01'),
            concepto: 2,
            moneda: 'PES',
            cotizacion: '1.0000',
            impNeto: Importe::cero(),
            impIva: Importe::cero(),
            impTotal: Importe::cero(),
            impTrib: Importe::cero(),
            impTotConc: Importe::cero(),
            impOpEx: Importe::cero(),
            estado: Comprobante::RECHAZADO,
            cae: null,
            caeVencimiento: null,
            observaciones: 'Rechazado por ARCA',
            renglones: [$this->renglon()],
            historial: [$this->historial(Comprobante::RECHAZADO)],
        );

        self::assertNull($comprobante->fechaServicioDesde());
        self::assertSame(2, $comprobante->concepto());
    }

    public function testCreacionConObservacionesHtmlSeSanean(): void
    {
        $comprobante = $this->borrador('<script>alert(1)</script><u>Conforme</u>');

        self::assertSame('<u>Conforme</u>', $comprobante->observaciones());
    }

    public function testObservacionesVaciasQuedanNull(): void
    {
        self::assertNull($this->borrador('<br><strong> </strong>')->observaciones());
        self::assertNull($this->borrador()->observaciones());
    }

    public function testObservacionesDeMasDe5000CaracteresEnCreacionLanzan(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Las observaciones admiten hasta 5000 caracteres.');

        $this->borrador(str_repeat('a', 5001));
    }

    public function testLaObservacionDelUsuarioSobreviveAAutorizarRechazarPendienteYError(): void
    {
        $ahora = new DateTimeImmutable(self::AHORA);
        $observacion = '<strong>Nota del usuario</strong>';

        $autorizado = $this->borrador($observacion);
        $autorizado->autorizar(42, '74123456789012', null, $ahora, null, 'Autorizado por ARCA');
        self::assertSame($observacion, $autorizado->observaciones());
        self::assertSame('Autorizado por ARCA', $autorizado->ultimoEstado()?->detalle());

        $rechazado = $this->borrador($observacion);
        $rechazado->rechazar('100', 'Rechazado por ARCA', $ahora);
        self::assertSame($observacion, $rechazado->observaciones());
        self::assertSame('Rechazado por ARCA', $rechazado->ultimoEstado()?->detalle());

        $pendiente = $this->borrador($observacion);
        $pendiente->marcarPendiente(null, 'Pendiente en ARCA', $ahora);
        self::assertSame($observacion, $pendiente->observaciones());
        self::assertSame('Pendiente en ARCA', $pendiente->ultimoEstado()?->detalle());

        $conError = $this->borrador($observacion);
        $conError->marcarError(null, 'Error de ARCA', $ahora);
        self::assertSame($observacion, $conError->observaciones());
        self::assertSame('Error de ARCA', $conError->ultimoEstado()?->detalle());
    }

    public function testDescripcionDeRenglonConHtmlSeSaneaYSeLimitaA5000(): void
    {
        $renglon = new DetalleComprobante(
            1,
            '<b>Servicio</b><br><script>alert(1)</script><em>detalle</em>',
            Cantidad::desdeString('1.0000'),
            PrecioUnitario::desdeString('100.0000'),
            new AlicuotaIva(5, '21.000'),
        );

        self::assertSame('<strong>Servicio</strong><br><em>detalle</em>', $renglon->descripcion());
    }

    public function testFacturaEValidaDolIvaCeroYUnidadDeMedida(): void
    {
        $exportacion = $this->exportacion();
        $comprobante = Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 19,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('fact-e-1'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [$this->renglonExportacion()],
            moneda: 'DOL',
            cotizacion: '1191.7390',
            exportacion: $exportacion,
        );

        self::assertSame(19, $comprobante->tipoComprobante());
        self::assertSame($exportacion, $comprobante->exportacion());
        self::assertSame('0.00', $comprobante->impIva()->valor());
        self::assertSame('90.00', $comprobante->impNeto()->valor());
        self::assertSame('90.00', $comprobante->impTotal()->valor());
        self::assertSame('90.00', $comprobante->renglones()[0]->importe()->valor());
        self::assertSame(1, $comprobante->renglones()[0]->umed());
        self::assertSame('COD-1', $comprobante->renglones()[0]->codigoExportacion());
        self::assertSame('10.00', $comprobante->renglones()[0]->bonificacion()->valor());
    }

    public function testFacturaEExigeDatosDeExportacionYMonedaDol(): void
    {
        try {
            Comprobante::crearBorrador(
                empresaId: 7,
                clienteId: 5,
                tipoComprobante: 19,
                puntoVenta: 1,
                referenciaExterna: ReferenciaExterna::desde('fact-e-sin-exp'),
                fecha: new DateTimeImmutable('2026-12-11'),
                concepto: 1,
                renglones: [$this->renglonExportacion()],
                moneda: 'DOL',
                cotizacion: '1191.7390',
            );
            self::fail('La Factura E sin datos de exportación no se crea.');
        } catch (DomainException $exception) {
            self::assertSame('La Factura E necesita los datos de exportación.', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('solo se emite en dólares (DOL)');

        Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 19,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('fact-e-pes'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [$this->renglonExportacion()],
            moneda: 'PES',
            cotizacion: '1.0000',
            exportacion: $this->exportacion(),
        );
    }

    public function testFacturaERechazaIvaNoCeroYSinUnidadDeMedida(): void
    {
        try {
            Comprobante::crearBorrador(
                empresaId: 7,
                clienteId: 5,
                tipoComprobante: 19,
                puntoVenta: 1,
                referenciaExterna: ReferenciaExterna::desde('fact-e-iva'),
                fecha: new DateTimeImmutable('2026-12-11'),
                concepto: 1,
                renglones: [$this->renglon(1, '1.0000', '100.0000', 5, '21.000')],
                moneda: 'DOL',
                cotizacion: '1191.7390',
                exportacion: $this->exportacion(),
            );
            self::fail('La Factura E no discrimina IVA.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('alícuota 0 %', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El renglón 1 necesita la unidad de medida de exportación.');

        Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 19,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('fact-e-umed'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [$this->renglonExportacion(umed: null)],
            moneda: 'DOL',
            cotizacion: '1191.7390',
            exportacion: $this->exportacion(),
        );
    }

    public function testFacturaEConConceptoServicioNoExigeFechasDeServicio(): void
    {
        $comprobante = Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 19,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('fact-e-servicio'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 2,
            renglones: [$this->renglonExportacion()],
            moneda: 'DOL',
            cotizacion: '1191.7390',
            exportacion: $this->exportacion(tipoExpo: 2, incoterms: null, fechaPago: new DateTimeImmutable('2026-12-20')),
        );

        self::assertNull($comprobante->fechaServicioDesde());
        self::assertNull($comprobante->fechaServicioHasta());
        self::assertNull($comprobante->fechaVencimientoPago());
    }

    public function testBonificacionNoPuedeSuperarCantidadPorPrecio(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('bonificación');

        $this->renglonExportacion(bonificacion: Importe::desdeString('100.01'));
    }

    public function testComprobanteNoFacturaERechazaExportacionYDatosDeRenglon(): void
    {
        try {
            Comprobante::crearBorrador(
                empresaId: 7,
                clienteId: 5,
                tipoComprobante: 6,
                puntoVenta: 1,
                referenciaExterna: ReferenciaExterna::desde('fact-b-exp'),
                fecha: new DateTimeImmutable('2026-12-11'),
                concepto: 1,
                renglones: [$this->renglon()],
                exportacion: $this->exportacion(),
            );
            self::fail('Los datos de exportación no aplican a una Factura B.');
        } catch (DomainException $exception) {
            self::assertSame('Los datos de exportación solo aplican a una Factura E.', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('datos de exportación de los renglones');

        Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('fact-b-umed'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [$this->renglonExportacion()],
        );
    }

    public function testDetalleValidaUnidadDeMedidaYRecortaCodigoVacio(): void
    {
        try {
            $this->renglonExportacion(umed: 0);
            self::fail('La unidad de medida debe ser mayor que cero.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('unidad de medida', $exception->getMessage());
        }

        $renglon = new DetalleComprobante(
            1,
            'Producto',
            Cantidad::desdeString('1.0000'),
            PrecioUnitario::desdeString('100.0000'),
            new AlicuotaIva(null, '0.000', 3),
            null,
            null,
            1,
            '   ',
            null,
        );
        self::assertNull($renglon->codigoExportacion());
        self::assertSame('0.00', $renglon->bonificacion()->valor());
    }

    private function borrador(?string $observaciones = null): Comprobante
    {
        return Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('ref-1'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [$this->renglon()],
            observaciones: $observaciones,
        );
    }

    private function autorizado(): Comprobante
    {
        $comprobante = $this->borrador();
        $comprobante->autorizar(
            42,
            '74123456789012',
            new DateTimeImmutable('2027-01-01'),
            new DateTimeImmutable(self::AHORA),
        );

        return $comprobante;
    }

    private function renglon(
        int $secuencia = 1,
        string $cantidad = '1.0000',
        string $precio = '100.0000',
        int $alicuotaId = 5,
        string $porcentaje = '21.000',
    ): DetalleComprobante {
        return new DetalleComprobante(
            $secuencia,
            'Servicio ' . $secuencia,
            Cantidad::desdeString($cantidad),
            PrecioUnitario::desdeString($precio),
            new AlicuotaIva($alicuotaId, $porcentaje),
        );
    }

    private function renglonExportacion(
        ?int $umed = 1,
        ?Importe $bonificacion = null,
        ?string $codigo = 'COD-1',
    ): DetalleComprobante {
        return new DetalleComprobante(
            1,
            'Producto de exportación',
            Cantidad::desdeString('1.0000'),
            PrecioUnitario::desdeString('100.0000'),
            new AlicuotaIva(null, '0.000', 3),
            null,
            null,
            $umed,
            $codigo,
            $bonificacion ?? Importe::desdeString('10.00'),
        );
    }

    private function exportacion(
        int $tipoExpo = 1,
        ?string $incoterms = 'FOB',
        ?DateTimeImmutable $fechaPago = null,
    ): Exportacion {
        return Exportacion::desde(
            tipoExpo: $tipoExpo,
            dstCmp: 200,
            dstCmpNombre: 'Paraguay',
            domicilioCliente: 'Asunción',
            cuitPaisCliente: '800123456',
            idImpositivo: null,
            formaPago: '1',
            incoterms: $incoterms,
            incotermsDs: 'Puerto',
            idiomaCbte: 1,
            fechaPago: $fechaPago,
            permisoExistente: null,
            fechaComprobante: new DateTimeImmutable('2026-12-11'),
        );
    }

    private function historial(string $estado): EstadoComprobante
    {
        return new EstadoComprobante($estado, new DateTimeImmutable(self::AHORA), null, null, 1);
    }

    private function reconstituir(
        string $estado,
        ?int $numero = null,
        ?string $cae = null,
        ?DateTimeImmutable $vencimiento = null,
        array $historial = [],
        ?Importe $total = null,
    ): Comprobante {
        return Comprobante::reconstituir(
            id: 1,
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 6,
            puntoVenta: 1,
            numero: $numero,
            referenciaExterna: ReferenciaExterna::desde('ref-1'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            moneda: 'PES',
            cotizacion: '1.0000',
            impNeto: Importe::desdeString('100.00'),
            impIva: Importe::desdeString('21.00'),
            impTotal: $total ?? Importe::desdeString('121.00'),
            impTrib: Importe::cero(),
            impTotConc: Importe::cero(),
            impOpEx: Importe::cero(),
            estado: $estado,
            cae: $cae,
            caeVencimiento: $vencimiento,
            observaciones: null,
            renglones: [$this->renglon()],
            historial: $historial,
        );
    }
}
