<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ClienteFiscal;
use App\Application\Facturacion\ComprobanteEmisionInput;
use App\Application\Facturacion\ComprobanteLineaInput;
use App\Application\Facturacion\EmitirComprobante;
use App\Application\Facturacion\EmitirFacturaDeViaje;
use App\Application\Facturacion\PrepararEmisionComprobante;
use App\Application\Facturacion\TramoFacturable;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\GuionArcaGateway;
use Tests\Support\Facturacion\InMemoryClienteFiscalReader;
use Tests\Support\Facturacion\InMemoryComprobanteReadModel;
use Tests\Support\Facturacion\InMemoryComprobanteRepository;
use Tests\Support\Facturacion\InMemoryComprobanteViajeRepository;
use Tests\Support\Facturacion\InMemoryTramoFacturableReader;
use Tests\Support\Facturacion\InmediataFacturacionUnitOfWork;
use Tests\Support\Facturacion\RelojFacturacionFijo;

final class EmitirFacturaDeViajeTest extends TestCase
{
    public function testUnTramoAutorizadoQuedaVinculadoConSuFleteNeto(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->input(), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        $links = $vinculos->links();
        self::assertCount(1, $links);
        self::assertSame($resultado->comprobanteId, $links['7:11']['comprobante_id']);
        self::assertSame('1000.00', $links['7:11']['importe_facturado']);
        self::assertSame(1, $repositorio->count());
    }

    public function testFacturaEnDolaresConTramosUsdSeEmiteYVinculaEnDolares(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            flete: '5000000.0000',
            moneda: 'USD',
            cotizacion: '1000.000000',
            fleteFacturacion: '5000.0000',
        ));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->inputDolares(), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame('DOL', $arca->authorizeCalls[0]->moneda);
        self::assertSame('1000.0000', $arca->authorizeCalls[0]->cotizacion);
        self::assertSame('5000.00', $arca->authorizeCalls[0]->impNeto);
        self::assertSame('5000.00', $vinculos->links()['7:11']['importe_facturado']);
    }

    public function testFacturaEnDolaresConUnTramoArsSeRechazaSinLlamarAlPortal(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));

        try {
            $caso->execute($this->actor(), $this->inputDolares(), 1, [11]);
            self::fail('No se factura en dólares un tramo cargado en pesos.');
        } catch (DomainException $exception) {
            self::assertSame(
                'Para facturar en dólares, todos los tramos elegidos tienen que estar cargados en dólares.',
                $exception->getMessage(),
            );
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame([], $vinculos->links());
        }
    }

    public function testFacturaEnEurosConUnTramoUsdSeRechazaSinLlamarAlPortal(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            flete: '5000000.0000',
            moneda: 'USD',
            cotizacion: '1000.000000',
            fleteFacturacion: '5000.0000',
        ));

        try {
            $caso->execute($this->actor(), $this->inputEuros(), 1, [11]);
            self::fail('No se factura en euros un tramo cargado en otra moneda.');
        } catch (DomainException $exception) {
            self::assertSame(
                'Para facturar en euros, todos los tramos elegidos tienen que estar cargados en euros.',
                $exception->getMessage(),
            );
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame([], $vinculos->links());
        }
    }

    public function testFacturaEnDolaresRechazaUnTramoSinFleteEnDolares(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            flete: '5000000.0000',
            moneda: 'USD',
            cotizacion: '1000.000000',
            fleteFacturacion: '0.0000',
        ));

        try {
            $caso->execute($this->actor(), $this->inputDolares(), 1, [11]);
            self::fail('Un tramo sin flete en dólares no se factura en dólares.');
        } catch (DomainException $exception) {
            self::assertSame(
                'El tramo 1 no tiene flete de facturación en dólares.',
                $exception->getMessage(),
            );
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame([], $vinculos->links());
        }
    }

    public function testFacturaEnPesConTramoUsdVinculaElEquivalenteEnPesos(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            flete: '5000000.0000',
            moneda: 'USD',
            cotizacion: '1000.000000',
            fleteFacturacion: '5000.0000',
        ));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->input(), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame('PES', $arca->authorizeCalls[0]->moneda);
        self::assertSame('5000000.00', $vinculos->links()['7:11']['importe_facturado']);
    }

    public function testDosTramosDelMismoClienteVanEnUnaSolaFactura(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11, orden: 1), $this->tramo(12, orden: 2));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->inputDosTramos(), 1, [12, 11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(2, $vinculos->links());
        self::assertSame('1500.00', $arca->authorizeCalls[0]->impNeto);
    }

    public function testDosClientesDistintosSeRechazanAntesDeLlamarAlPortal(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11), $this->tramo(12, clienteId: 6, orden: 2));

        try {
            $caso->execute($this->actor(), $this->input(), 1, [11, 12]);
            self::fail('Los tramos de clientes distintos no se facturan juntos.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('clientes distintos', $exception->getMessage());
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame([], $vinculos->links());
        }
    }

    public function testUnTramoNoCerradoSeRechaza(): void
    {
        [$caso, , , $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11, cerrado: false, puedeFacturar: false, motivo: 'El tramo no está cerrado: cargá la fecha de fin antes de facturarlo.'));

        try {
            $caso->execute($this->actor(), $this->input(), 1, [11]);
            self::fail('Un tramo sin fecha de fin no se factura.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('no está cerrado', $exception->getMessage());
            self::assertCount(0, $arca->authorizeCalls);
        }
    }

    public function testUnTramoYaVinculadoSeRechaza(): void
    {
        [$caso, , , $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            puedeFacturar: false,
            motivo: 'Ya está facturado en el comprobante N° 00000042.',
            comprobanteId: 99,
            comprobanteEstado: 'AUTORIZADO',
            comprobanteReferencia: 'ref-otra',
        ));

        try {
            $caso->execute($this->actor(), $this->input(), 1, [11]);
            self::fail('Un tramo ya facturado no se vuelve a facturar.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('Ya está facturado', $exception->getMessage());
            self::assertCount(0, $arca->authorizeCalls);
        }
    }

    public function testUnClienteSinDatosFiscalesSeRechaza(): void
    {
        [$caso, , , $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            puedeFacturar: false,
            motivo: 'El cliente no tiene tipo/número de documento o condición de IVA.',
        ));

        try {
            $caso->execute($this->actor(), $this->input(), 1, [11]);
            self::fail('Un cliente sin datos fiscales no es receptor.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('condición de IVA', $exception->getMessage());
            self::assertCount(0, $arca->authorizeCalls);
        }
    }

    public function testUnTramoSinFleteEnPesosSeRechaza(): void
    {
        [$caso, , , $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            flete: '0.0000',
            puedeFacturar: false,
            motivo: 'El tramo no tiene flete de facturación en pesos.',
        ));

        try {
            $caso->execute($this->actor(), $this->input(), 1, [11]);
            self::fail('Un tramo sin flete en pesos no se factura.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('flete de facturación en pesos', $exception->getMessage());
            self::assertCount(0, $arca->authorizeCalls);
        }
    }

    public function testUnaEmisionPendienteVinculaElTramo(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->pendiente('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->input(), 1, [11]);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertCount(1, $vinculos->links());
    }

    public function testUnaEmisionRechazadaNoVinculaYElTramoSigueDisponible(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->rechazado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->input(), 1, [11]);

        self::assertSame(Comprobante::RECHAZADO, $resultado->estado);
        self::assertSame([], $vinculos->links());
    }

    public function testReintentarLaMismaReferenciaNoDuplicaElVinculo(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->pendiente('ref-1'));

        $primero = $caso->execute($this->actor(), $this->input(), 1, [11]);
        self::assertSame(Comprobante::PENDIENTE, $primero->estado);
        self::assertCount(1, $vinculos->links());

        // El tramo ahora aparece vinculado a la misma referencia.
        $lector->registrar($this->tramo(
            11,
            puedeFacturar: false,
            motivo: 'La emisión está pendiente en el comprobante.',
            comprobanteId: $primero->comprobanteId,
            comprobanteEstado: 'PENDIENTE',
            comprobanteReferencia: 'ref-1',
        ));

        $segundo = $caso->execute($this->actor(), $this->input(), 1, [11]);

        self::assertTrue($segundo->existente);
        self::assertSame($primero->comprobanteId, $segundo->comprobanteId);
        self::assertCount(1, $vinculos->links());
        self::assertCount(1, $arca->authorizeCalls);
    }

    public function testUnTramoDeOtroViajeSeRechaza(): void
    {
        [$caso, , , $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11, viajeId: 2));

        try {
            $caso->execute($this->actor(), $this->input(), 1, [11]);
            self::fail('El tramo debe pertenecer al viaje indicado.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('no existe, no pertenece al viaje', $exception->getMessage());
            self::assertCount(0, $arca->authorizeCalls);
        }
    }

    public function testUnActorSinPermisoDeViajesNoEmite(): void
    {
        [$caso, , , $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $actor = new ActorContext(1, 7, false, true, ['Administrador'], ['facturacion.emitir'], []);

        try {
            $caso->execute($actor, $this->input(), 1, [11]);
            self::fail('Emitir desde un viaje exige viajes.ver.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('viaje', $exception->getMessage());
            self::assertCount(0, $arca->authorizeCalls);
        }
    }

    /**
     * @return array{EmitirFacturaDeViaje, InMemoryComprobanteRepository, InMemoryComprobanteViajeRepository, GuionArcaGateway, InMemoryTramoFacturableReader}
     */
    private function armar(): array
    {
        $comprobantes = new InMemoryComprobanteRepository();
        $lector = new InMemoryTramoFacturableReader();
        $vinculos = new InMemoryComprobanteViajeRepository();
        $arca = new GuionArcaGateway();

        $clientes = new InMemoryClienteFiscalReader();
        $clientes->registrar(7, new ClienteFiscal(5, 'Cliente de prueba', '20123456789', 80, 5));
        $clientes->registrar(7, new ClienteFiscal(6, 'Otro cliente', '20111111112', 80, 5));

        $readModel = new InMemoryComprobanteReadModel();
        $readModel->registrarAlicuotas(7, [
            ['id' => 1, 'codigo_arca' => 3, 'nombre' => 'IVA 0%', 'porcentaje' => '0.000'],
            ['id' => 2, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000'],
        ]);

        $emitir = new EmitirComprobante(
            $comprobantes,
            $clientes,
            new InmediataFacturacionUnitOfWork(),
            new RelojFacturacionFijo(new DateTimeImmutable('2026-12-12 10:00:00')),
            $arca,
            new AplicadorResultadoArca(),
        );

        $caso = new EmitirFacturaDeViaje(
            new PrepararEmisionComprobante($readModel),
            $emitir,
            $lector,
            $vinculos,
            new InmediataFacturacionUnitOfWork(),
        );

        return [$caso, $comprobantes, $vinculos, $arca, $lector];
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 7, false, true, ['Administrador'], ['facturacion.emitir', 'viajes.ver'], []);
    }

    private function input(string $referencia = 'ref-1'): ComprobanteEmisionInput
    {
        return new ComprobanteEmisionInput(
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: $referencia,
            renglones: [
                new ComprobanteLineaInput('Flete viaje #9 tramo 1: Rosario → Córdoba', '1.0000', '1000.0000', 1),
            ],
        );
    }

    private function inputDosTramos(): ComprobanteEmisionInput
    {
        return new ComprobanteEmisionInput(
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: 'ref-1',
            renglones: [
                new ComprobanteLineaInput('Flete viaje #9 tramo 1: Rosario → Córdoba', '1.0000', '1000.0000', 1),
                new ComprobanteLineaInput('Flete viaje #9 tramo 2: Córdoba → Mendoza', '1.0000', '500.0000', 1),
            ],
        );
    }

    private function inputDolares(string $referencia = 'ref-1'): ComprobanteEmisionInput
    {
        return new ComprobanteEmisionInput(
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: $referencia,
            renglones: [
                new ComprobanteLineaInput('Flete viaje #9 tramo 1: Rosario → Córdoba', '1.0000', '5000.0000', 1),
            ],
            moneda: 'DOL',
            cotizacion: '1000.0000',
        );
    }

    private function inputEuros(string $referencia = 'ref-1'): ComprobanteEmisionInput
    {
        return new ComprobanteEmisionInput(
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: $referencia,
            renglones: [
                new ComprobanteLineaInput('Flete viaje #9 tramo 1: Rosario → Córdoba', '1.0000', '1000.0000', 1),
            ],
            moneda: 'EUR',
            cotizacion: '1200.0000',
        );
    }

    private function tramo(
        int $id,
        int $orden = 1,
        int $clienteId = 5,
        int $viajeId = 1,
        string $flete = '1000.0000',
        string $moneda = 'ARS',
        string $cotizacion = '1.000000',
        ?string $fleteFacturacion = null,
        bool $cerrado = true,
        bool $puedeFacturar = true,
        ?string $motivo = null,
        ?int $comprobanteId = null,
        ?string $comprobanteEstado = null,
        ?string $comprobanteReferencia = null,
    ): TramoFacturable {
        return new TramoFacturable(
            tramoId: $id,
            viajeId: $viajeId,
            viajeNumero: 9,
            viajeEstado: 'EN_CURSO',
            orden: $orden,
            origen: 'Rosario',
            destino: 'Córdoba',
            fechaFin: $cerrado ? '2026-12-11' : null,
            clienteId: $clienteId,
            clienteNombre: 'Cliente de prueba',
            documento: '20123456789',
            documentoTipo: 80,
            condicionIvaId: 5,
            fleteFacturacionArs: $flete,
            moneda: $moneda,
            cotizacion: $cotizacion,
            fleteFacturacion: $fleteFacturacion ?? $flete,
            puedeFacturar: $puedeFacturar,
            motivoBloqueo: $motivo,
            comprobanteId: $comprobanteId,
            comprobanteEstado: $comprobanteEstado,
            comprobanteReferencia: $comprobanteReferencia,
        );
    }

    private function autorizado(string $referencia, int $numero = 42): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: true,
            cae: '74123456789012',
            caeVencimiento: new DateTimeImmutable('2027-01-01'),
            estado: AutorizacionResult::ESTADO_AUTORIZADO,
            numero: $numero,
            referenciaExterna: $referencia,
        );
    }

    private function pendiente(string $referencia): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            mensaje: 'El comprobante está pendiente de procesamiento.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: $referencia,
        );
    }

    private function rechazado(string $referencia): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: '10016',
            mensaje: 'El comprobante no cumple con los requisitos.',
            estado: AutorizacionResult::ESTADO_RECHAZADO,
            referenciaExterna: $referencia,
        );
    }
}
