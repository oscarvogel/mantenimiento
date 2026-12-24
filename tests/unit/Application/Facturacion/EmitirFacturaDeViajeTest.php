<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditScope;
use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ClienteFiscal;
use App\Application\Facturacion\ComprobanteEmisionInput;
use App\Application\Facturacion\ComprobanteLineaInput;
use App\Application\Facturacion\ComprobanteParaAutorizar;
use App\Application\Facturacion\ConsultarEstadoComprobante;
use App\Application\Facturacion\EmitirComprobante;
use App\Application\Facturacion\EmitirFacturaDeViaje;
use App\Application\Facturacion\PrepararEmisionComprobante;
use App\Application\Facturacion\TramoFacturable;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Facturacion\GuionArcaGateway;
use Tests\Support\Facturacion\InMemoryAuditTrail;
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

        $resultado = $caso->execute($this->actor(), $this->input('ref-1', '5000000.0000'), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame('PES', $arca->authorizeCalls[0]->moneda);
        self::assertSame('5000000.00', $vinculos->links()['7:11']['importe_facturado']);
    }

    public function testDosTramosDelMismoClienteVanEnUnaSolaFactura(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11, orden: 1), $this->tramo(12, flete: '500.0000', orden: 2));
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

    public function testCriterio2AlLlamarAAutorizarElComprobantePendienteYElTramoYaEstanVinculados(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $visto = [];
        $arca->onAuthorize = function (ComprobanteParaAutorizar $enviado) use ($repositorio, $vinculos, &$visto): void {
            $comprobante = $repositorio->findByExternalReference(7, $enviado->externalReference);
            $visto['estado'] = $comprobante?->estado();
            $visto['vinculos'] = count($vinculos->links());
        };
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->input(), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(Comprobante::PENDIENTE, $visto['estado'] ?? null);
        self::assertSame(1, $visto['vinculos'] ?? null);
    }

    public function testCriterio3SiFallaElGuardadoTrasAutorizarQuedaPendienteVinculadoYLaConsultaResuelve(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $repositorio->alGuardar = function (Comprobante $comprobante) use ($repositorio): void {
            if ($comprobante->estado() === Comprobante::AUTORIZADO) {
                $repositorio->alGuardar = null;
                throw new RuntimeException('falla real al guardar la autorización');
            }
        };
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->input(), 1, [11]);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        $persistido = $repositorio->findForUpdate(7, $resultado->comprobanteId);
        self::assertSame(Comprobante::PENDIENTE, $persistido?->estado());
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $vinculos->links());

        $consultar = new ConsultarEstadoComprobante(
            $repositorio,
            new InmediataFacturacionUnitOfWork(),
            new RelojFacturacionFijo(new DateTimeImmutable('2026-12-12 10:05:00')),
            $arca,
            new AplicadorResultadoArca(),
            $vinculos,
        );
        $arca->encolarConsulta($this->autorizado('ref-1'));

        $resuelto = $consultar->execute($this->actor(), $resultado->comprobanteId);

        self::assertSame(Comprobante::AUTORIZADO, $resuelto->estado);
        self::assertSame(42, $resuelto->numero);
        self::assertCount(1, $vinculos->links());
        self::assertSame(
            Comprobante::AUTORIZADO,
            $repositorio->findForUpdate(7, $resultado->comprobanteId)?->ultimoEstado()?->estado(),
        );
    }

    public function testCriterio4UnRechazoLiberaElTramoYPermiteVolverAFacturar(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->rechazado('ref-1'));

        $primero = $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);

        self::assertSame(Comprobante::RECHAZADO, $primero->estado);
        self::assertSame([], $vinculos->links());

        $arca->encolarAutorizacion($this->autorizado('ref-2'));
        $segundo = $caso->execute($this->actor(), $this->input('ref-2'), 1, [11]);

        self::assertFalse($segundo->existente);
        self::assertSame(Comprobante::AUTORIZADO, $segundo->estado);
        self::assertCount(1, $vinculos->links());
        self::assertSame($segundo->comprobanteId, $vinculos->links()['7:11']['comprobante_id']);
        self::assertSame(2, $repositorio->count());
        self::assertCount(2, $arca->authorizeCalls);
    }

    public function testCriterio5SinConexionEnAuthorizeNoDejaComprobanteNiReservaYPermiteReintentar(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion(new ArcaConfigurationException('HTTP 403'));

        try {
            $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);
            self::fail('Sin habilitación de ARCA no puede quedar una factura de viaje.');
        } catch (ArcaConfigurationException $exception) {
            self::assertSame('HTTP 403', $exception->getMessage());
        }

        self::assertSame(0, $repositorio->count());
        self::assertSame([], $vinculos->links());

        $arca->encolarAutorizacion($this->autorizado('ref-1'));
        $resultado = $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);

        self::assertFalse($resultado->existente);
        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $vinculos->links());
        self::assertCount(2, $arca->authorizeCalls);
    }

    public function testCriterio6ConElPortalCaidoQuedaPendienteConTramoReservadoYElMotivoEnElHistorial(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion(new ArcaUnavailableException('timeout'));
        $arca->encolarConsulta(new ArcaUnavailableException('sin conexión'));

        $resultado = $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $vinculos->links());
        $historial = $repositorio->findForUpdate(7, $resultado->comprobanteId)?->historial() ?? [];
        self::assertCount(2, $historial);
        self::assertStringContainsString('no respondió', (string) $historial[1]->detalle());
        self::assertStringContainsString('no reemitas', (string) $historial[1]->detalle());

        $segundo = $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);

        self::assertTrue($segundo->existente);
        self::assertSame(Comprobante::PENDIENTE, $segundo->estado);
        self::assertCount(1, $arca->authorizeCalls);
        self::assertCount(1, $vinculos->links());
    }

    public function testCriterio12EmpresaYSucursalesSeRespetanEnBloqueoLecturaYReserva(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11), $this->tramo(21, viajeId: 2));
        $actor = new ActorContext(1, 7, false, false, ['Administrador'], ['facturacion.emitir', 'viajes.ver'], [3]);
        $arca->encolarAutorizacion($this->autorizado('ref-sucursal'));

        $resultado = $caso->execute($actor, $this->input('ref-sucursal'), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame([
            ['companyId' => 7, 'viajeId' => 1, 'branchIds' => [3]],
        ], $lector->bloqueos);
        self::assertArrayHasKey('7:11', $vinculos->links());
        self::assertArrayNotHasKey('7:21', $vinculos->links());
    }

    public function testDosReservasDelMismoTramoConReferenciasDistintasRechazanLaSegundaSinLlamarAlPortal(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $primero = $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $primero->estado);
        self::assertCount(1, $vinculos->links());

        try {
            $caso->execute($this->actor(), $this->input('ref-2'), 1, [11]);
            self::fail('El mismo tramo no se reserva en dos comprobantes.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('ya se está facturando en otro comprobante', $exception->getMessage());
        }

        self::assertCount(1, $arca->authorizeCalls);
        self::assertCount(1, $vinculos->links());
    }

    public function testExistenteSinVinculoCompletaElVinculoAlReintentarLaMismaReferencia(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));
        $primero = $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);
        $vinculos->liberarPorComprobante(7, $primero->comprobanteId);
        self::assertSame([], $vinculos->links());

        $segundo = $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);

        self::assertTrue($segundo->existente);
        self::assertSame($primero->comprobanteId, $segundo->comprobanteId);
        self::assertCount(1, $vinculos->links());
        self::assertSame($primero->comprobanteId, $vinculos->links()['7:11']['comprobante_id']);
        self::assertCount(1, $arca->authorizeCalls);
    }

    public function testExistenteConVinculosNoAgregaOtrosTramosNiValidaAlReintentar(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));
        $primero = $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);
        self::assertCount(1, $vinculos->links());

        $lector->registrar(
            $this->tramo(12, orden: 2, puedeFacturar: false, motivo: 'No se debe validar en el reintento.'),
        );

        $segundo = $caso->execute($this->actor(), $this->inputDosTramos(), 1, [11, 12]);

        self::assertTrue($segundo->existente);
        self::assertSame($primero->comprobanteId, $segundo->comprobanteId);
        self::assertCount(1, $vinculos->links());
        self::assertArrayNotHasKey('7:12', $vinculos->links());
        self::assertCount(1, $arca->authorizeCalls);
    }

    public function testUnTramoAnuladoAntesDeEmitirSeRechazaSinReservarNiLlamarAlPortal(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            puedeFacturar: false,
            motivo: 'El tramo fue anulado: no se factura.',
        ));

        try {
            $caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);
            self::fail('Un tramo anulado no se factura.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('El tramo fue anulado', $exception->getMessage());
        }

        self::assertSame([], $vinculos->links());
        self::assertCount(0, $arca->authorizeCalls);
    }

    public function testCriterio7UnClienteDistintoAlDelTramoSeRechazaSinCrearNiLlamarAlPortal(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector, $audit] = $this->armar();
        $lector->registrar($this->tramo(11));

        try {
            $caso->execute($this->actor(), $this->inputCon(clienteId: 6), 1, [11]);
            self::fail('La factura debe emitirse al cliente del tramo.');
        } catch (DomainException $exception) {
            self::assertSame(
                'El tramo 1 es de otro cliente. Corregí el cliente del tramo en el viaje o emití la factura al cliente del tramo.',
                $exception->getMessage(),
            );
        }

        self::assertSame(0, $repositorio->count());
        self::assertSame(0, $repositorio->createDraftCalls);
        self::assertSame([], $vinculos->links());
        self::assertCount(0, $arca->authorizeCalls);
        self::assertSame([], $audit->entries);
    }

    public function testCriterio8UnImporteDistintoSinConfirmarSeRechazaConAmbosImportesYSinLlamarAlPortal(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector, $audit] = $this->armar();
        $lector->registrar($this->tramo(11));

        try {
            $caso->execute($this->actor(), $this->inputCon(precio: '900.0000'), 1, [11]);
            self::fail('Un neto distinto al flete del tramo debe pedir confirmación.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('900.00 PES', $exception->getMessage());
            self::assertStringContainsString('1000.00 PES', $exception->getMessage());
            self::assertStringContainsString('confirmá la diferencia', $exception->getMessage());
        }

        self::assertSame(0, $repositorio->count());
        self::assertSame([], $vinculos->links());
        self::assertCount(0, $arca->authorizeCalls);
        self::assertSame([], $audit->entries);
    }

    public function testCriterio8UnImporteDistintoConfirmadoSeEmiteYQuedaAuditado(): void
    {
        [$caso, , $vinculos, $arca, $lector, $audit] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute(
            $this->actor(),
            $this->inputCon(precio: '900.0000', confirmaDiferencia: true),
            1,
            [11],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(1, $vinculos->links());
        self::assertCount(1, $audit->entries);

        $entry = $audit->entries[0];
        self::assertSame(AuditScope::EMPRESA, $entry->scope);
        self::assertSame(7, $entry->companyId);
        self::assertNull($entry->branchId);
        self::assertSame(AuditAction::FACTURACION_DIFERENCIA_IMPORTE_CONFIRMADA, $entry->action);
        self::assertSame('comprobantes_venta', $entry->entity);
        self::assertSame((string) $resultado->comprobanteId, $entry->entityId);
        self::assertSame(1, $entry->actorUserId);
        self::assertSame(7, $entry->actorCompanyId);
        self::assertSame(['suma_fletes' => '1000.00'], $entry->before);
        self::assertSame([
            'neto_facturado' => '900.00',
            'moneda' => 'PES',
            'viaje_id' => 1,
            'tramos' => [11],
        ], $entry->after);
    }

    public function testConfirmadoSinDiferenciaNoAudita(): void
    {
        [$caso, , $vinculos, $arca, $lector, $audit] = $this->armar();
        $lector->registrar($this->tramo(11));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute(
            $this->actor(),
            $this->inputCon(precio: '1000.0000', confirmaDiferencia: true),
            1,
            [11],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(1, $vinculos->links());
        self::assertSame([], $audit->entries);
    }

    public function testToleranciaDeUnCentavoPorTramo(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector, $audit] = $this->armar();
        $lector->registrar(
            $this->tramo(11, orden: 1),
            $this->tramo(12, orden: 2, flete: '500.0000'),
        );

        try {
            $caso->execute(
                $this->actor(),
                $this->inputDosTramosCon('ref-excede', '1000.0000', '500.0300'),
                1,
                [11, 12],
            );
            self::fail('Con dos tramos, tres centavos de diferencia superan la tolerancia.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('1500.03 PES', $exception->getMessage());
            self::assertStringContainsString('1500.00 PES', $exception->getMessage());
        }

        self::assertSame(0, $repositorio->count());
        self::assertCount(0, $arca->authorizeCalls);

        $arca->encolarAutorizacion($this->autorizado('ref-tolerancia'));
        $resultado = $caso->execute(
            $this->actor(),
            $this->inputDosTramosCon('ref-tolerancia', '1000.0000', '500.0200'),
            1,
            [11, 12],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(2, $vinculos->links());
        self::assertSame([], $audit->entries);
    }

    public function testFacturaEnPesDeUnTramoEnDolaresComparaContraElEquivalenteEnPesos(): void
    {
        [$caso, $repositorio, $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(
            11,
            flete: '5000000.0000',
            moneda: 'USD',
            cotizacion: '1000.000000',
            fleteFacturacion: '5000.0000',
        ));

        try {
            $caso->execute($this->actor(), $this->inputCon(precio: '5000.0000'), 1, [11]);
            self::fail('En pesos se compara contra el equivalente en pesos del tramo en dólares.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('5000.00 PES', $exception->getMessage());
            self::assertStringContainsString('5000000.00 PES', $exception->getMessage());
        }

        self::assertSame(0, $repositorio->count());
        self::assertSame([], $vinculos->links());
        self::assertCount(0, $arca->authorizeCalls);

        $arca->encolarAutorizacion($this->autorizado('ref-1'));
        $resultado = $caso->execute($this->actor(), $this->inputCon(precio: '5000000.0000'), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(1, $vinculos->links());
    }

    public function testFacturaCComparaElNetoCalculadoSinIva(): void
    {
        [$caso, , $vinculos, $arca, $lector] = $this->armar();
        $lector->registrar($this->tramo(11, flete: '1210.0000'));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute(
            $this->actor(),
            $this->inputCon(precio: '1210.0000', alicuotaId: 1, tipoComprobante: 11),
            1,
            [11],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame('1210.00', $arca->authorizeCalls[0]->impNeto);
        self::assertSame('0.00', $arca->authorizeCalls[0]->impIva);
        self::assertCount(1, $vinculos->links());
    }

    public function testSiFallaLaAuditoriaNoSeLlamaAlPortal(): void
    {
        [$caso, , $vinculos, $arca, $lector, $audit] = $this->armar();
        $lector->registrar($this->tramo(11));
        $audit->falla = true;

        try {
            $caso->execute(
                $this->actor(),
                $this->inputCon(precio: '900.0000', confirmaDiferencia: true),
                1,
                [11],
            );
            self::fail('La falla de auditoría debe cortar la emisión antes de ARCA.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('auditoría', $exception->getMessage());
        }

        self::assertCount(0, $arca->authorizeCalls);
    }

    /**
     * @return array{EmitirFacturaDeViaje, InMemoryComprobanteRepository, InMemoryComprobanteViajeRepository, GuionArcaGateway, InMemoryTramoFacturableReader, InMemoryAuditTrail}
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

        $audit = new InMemoryAuditTrail();

        $caso = new EmitirFacturaDeViaje(
            new PrepararEmisionComprobante($readModel),
            $emitir,
            $lector,
            $vinculos,
            $audit,
        );

        return [$caso, $comprobantes, $vinculos, $arca, $lector, $audit];
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 7, false, true, ['Administrador'], ['facturacion.emitir', 'viajes.ver'], []);
    }

    private function input(string $referencia = 'ref-1', string $precio = '1000.0000'): ComprobanteEmisionInput
    {
        return new ComprobanteEmisionInput(
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: $referencia,
            renglones: [
                new ComprobanteLineaInput('Flete viaje #9 tramo 1: Rosario → Córdoba', '1.0000', $precio, 1),
            ],
        );
    }

    private function inputCon(
        string $referencia = 'ref-1',
        string $precio = '1000.0000',
        int $alicuotaId = 1,
        int $tipoComprobante = 11,
        bool $confirmaDiferencia = false,
        int $clienteId = 5,
        string $moneda = 'PES',
        string $cotizacion = '1.0000',
    ): ComprobanteEmisionInput {
        return new ComprobanteEmisionInput(
            clienteId: $clienteId,
            tipoComprobante: $tipoComprobante,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: $referencia,
            renglones: [
                new ComprobanteLineaInput('Flete viaje #9 tramo 1: Rosario → Córdoba', '1.0000', $precio, $alicuotaId),
            ],
            moneda: $moneda,
            cotizacion: $cotizacion,
            confirmaDiferencia: $confirmaDiferencia,
        );
    }

    private function inputDosTramosCon(
        string $referencia,
        string $precio1,
        string $precio2,
        bool $confirmaDiferencia = false,
    ): ComprobanteEmisionInput {
        return new ComprobanteEmisionInput(
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: $referencia,
            renglones: [
                new ComprobanteLineaInput('Flete viaje #9 tramo 1: Rosario → Córdoba', '1.0000', $precio1, 1),
                new ComprobanteLineaInput('Flete viaje #9 tramo 2: Córdoba → Mendoza', '1.0000', $precio2, 1),
            ],
            confirmaDiferencia: $confirmaDiferencia,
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
