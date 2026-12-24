<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Application\Audit\AuditAction;
use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ComprobanteEmisionInput;
use App\Application\Facturacion\ComprobanteLineaInput;
use App\Application\Facturacion\ComprobanteParaAutorizar;
use App\Application\Facturacion\ConsultarEstadoComprobante;
use App\Application\Facturacion\EmitirComprobante;
use App\Application\Facturacion\EmitirFacturaDeViaje;
use App\Application\Facturacion\PrepararEmisionComprobante;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use App\Infrastructure\Audit\CodeIgniterAuditTrail;
use App\Infrastructure\Facturacion\CodeIgniterClienteFiscalReader;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteReadModel;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteRepository;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteViajeRepository;
use App\Infrastructure\Facturacion\CodeIgniterFacturacionUnitOfWork;
use App\Infrastructure\Trips\CodeIgniterTramoFacturableReader;
use Closure;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Facturacion\RelojFacturacionFijo;
use Throwable;

/**
 * Parte A de la emisión segura de facturas sobre adaptadores CodeIgniter reales.
 *
 * SQLite en memoria verifica commit/rollback, el estado PENDIENTE y el vínculo
 * antes de ARCA, la falla de guardado con trigger y la liberación de tramos.
 * La carrera real del criterio 1 usa dos conexiones a MariaDB cuando se define
 * FACTURACION_MYSQL (o CUSTOMER_ACCOUNTS_MYSQL) con host:usuario:clave:base.
 */
final class FacturacionEmisionSeguraIntegrationTest extends TestCase
{
    private BaseConnection $db;
    private CodeIgniterComprobanteRepository $comprobantes;
    private CodeIgniterComprobanteViajeRepository $vinculos;
    private CodeIgniterTramoFacturableReader $lector;
    private CodeIgniterFacturacionUnitOfWork $unitOfWork;
    private RelojFacturacionFijo $clock;
    private FacturacionProbeArcaGateway $gateway;
    private EmitirFacturaDeViaje $caso;
    private ConsultarEstadoComprobante $consultar;
    private ?int $transDepthEnAuthorize = null;
    private ?string $estadoEnAuthorize = null;
    private ?int $vinculosEnAuthorize = null;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de integración requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        $this->crearEsquema($this->db);
        $this->sembrar($this->db);

        $this->comprobantes = new CodeIgniterComprobanteRepository($this->db);
        $this->vinculos = new CodeIgniterComprobanteViajeRepository($this->db);
        $this->lector = new CodeIgniterTramoFacturableReader($this->db);
        $this->unitOfWork = new CodeIgniterFacturacionUnitOfWork($this->db);
        $this->clock = new RelojFacturacionFijo(new DateTimeImmutable('2026-12-12 10:00:00'));
        $this->gateway = new FacturacionProbeArcaGateway();
        $this->gateway->onAuthorize = function (ComprobanteParaAutorizar $comprobante): void {
            $this->transDepthEnAuthorize = $this->db->transDepth;
            $row = $this->db->table('comprobantes_venta')
                ->where('empresa_id', $comprobante->companyId)
                ->where('external_reference', $comprobante->externalReference)
                ->get()
                ->getRowArray();
            $this->estadoEnAuthorize = $row === null ? null : (string) $row['estado'];
            $this->vinculosEnAuthorize = $row === null ? null : $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', $comprobante->companyId)
                ->where('comprobante_id', (int) $row['id'])
                ->countAllResults();
        };
        $this->caso = $this->armarCaso($this->db, $this->gateway, $this->clock);
        $this->consultar = new ConsultarEstadoComprobante(
            $this->comprobantes,
            $this->unitOfWork,
            $this->clock,
            $this->gateway,
            new AplicadorResultadoArca(),
            $this->vinculos,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testCorreccion1LaUnidadDeTrabajoFuncionaTrasUnFalloConRollback(): void
    {
        $this->db->query('CREATE TABLE prueba_uow (id INT NOT NULL PRIMARY KEY, estado VARCHAR(20) NOT NULL)');
        $this->db->table('prueba_uow')->insert(['id' => 1, 'estado' => 'PENDIENTE']);
        $this->db->query(
            "CREATE TRIGGER falla_uow BEFORE UPDATE ON prueba_uow "
            . "WHEN NEW.estado = 'AUTORIZADO' "
            . "BEGIN SELECT RAISE(ABORT, 'falla de transaccion'); END"
        );

        try {
            $this->unitOfWork->transactional(function (): void {
                $this->db->table('prueba_uow')->where('id', 1)->update(['estado' => 'AUTORIZADO']);
            });
            self::fail('La transacción debe fallar cuando el guardado falla.');
        } catch (Throwable $error) {
            self::assertStringContainsString('transacción de facturación', $error->getMessage());
        }

        self::assertSame('PENDIENTE', $this->db->table('prueba_uow')->where('id', 1)->get()->getRowArray()['estado']);
        self::assertFalse($this->db->transStatus());

        $this->unitOfWork->transactional(function (): void {
            $this->db->table('prueba_uow')->insert(['id' => 2, 'estado' => 'PENDIENTE']);
        });

        self::assertSame(2, $this->db->table('prueba_uow')->countAllResults());
        self::assertTrue($this->db->transStatus());
    }

    public function testCriterio1DosEmisionesIntercaladasDelMismoTramoDejanUnSoloComprobante(): void
    {
        $this->gateway->encolarAutorizacion($this->autorizado('ref-1'));
        $probe = $this->gateway->onAuthorize;
        $errorSegunda = null;
        $resultadoSegunda = null;
        $this->gateway->onAuthorize = function (ComprobanteParaAutorizar $comprobante) use (
            $probe,
            &$errorSegunda,
            &$resultadoSegunda,
        ): void {
            if ($probe !== null) {
                $probe($comprobante);
            }

            try {
                $resultadoSegunda = $this->caso->execute($this->actor(), $this->input('ref-2'), 1, [11]);
            } catch (Throwable $error) {
                $errorSegunda = $error;
            }
        };

        $primero = $this->caso->execute($this->actor(), $this->input('ref-1'), 1, [11]);
        $this->gateway->onAuthorize = $probe;

        self::assertSame(Comprobante::AUTORIZADO, $primero->estado);
        self::assertInstanceOf(DomainException::class, $errorSegunda);
        self::assertStringContainsString('ya se está facturando en otro comprobante', $errorSegunda->getMessage());
        self::assertNull($resultadoSegunda);
        self::assertCount(1, $this->gateway->authorizeCalls);
        self::assertSame(1, $this->db->table('comprobantes_venta')->countAllResults());
        $links = $this->db->table('comprobantes_venta_viajes')->get()->getResultArray();
        self::assertCount(1, $links);
        self::assertSame($primero->comprobanteId, (int) $links[0]['comprobante_id']);
        self::assertSame(11, (int) $links[0]['tramo_id']);
    }

    public function testCriterio2DuranteAuthorizeNoHayTransaccionYElPendienteYVinculoEstanConfirmados(): void
    {
        $this->gateway->encolarAutorizacion($this->autorizado('ref-2'));

        $resultado = $this->caso->execute($this->actor(), $this->input('ref-2'), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(0, $this->transDepthEnAuthorize);
        self::assertSame(Comprobante::PENDIENTE, $this->estadoEnAuthorize);
        self::assertSame(1, $this->vinculosEnAuthorize);
        $row = $this->db->table('comprobantes_venta')
            ->where('id', $resultado->comprobanteId)
            ->get()
            ->getRowArray();
        self::assertNotNull($row);
        self::assertSame('AUTORIZADO', $row['estado']);
        self::assertSame(42, (int) $row['numero']);
        self::assertSame('74123456789012', $row['cae']);
        self::assertSame(
            1,
            $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('comprobante_id', $resultado->comprobanteId)
                ->countAllResults(),
        );
    }

    public function testCriterio3SiFallaElGuardadoDespuesDeAutorizarLaConsultaLoResuelve(): void
    {
        $this->db->query(
            "CREATE TRIGGER falla_guardado_autorizado BEFORE UPDATE ON comprobantes_venta "
            . "WHEN NEW.estado = 'AUTORIZADO' "
            . "BEGIN SELECT RAISE(ABORT, 'falla de guardado simulada'); END"
        );
        $this->gateway->encolarAutorizacion($this->autorizado('ref-3'));

        $resultado = $this->caso->execute($this->actor(), $this->input('ref-3'), 1, [11]);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        $row = $this->db->table('comprobantes_venta')
            ->where('external_reference', 'ref-3')
            ->get()
            ->getRowArray();
        self::assertNotNull($row);
        self::assertSame('PENDIENTE', $row['estado']);
        self::assertNull($row['numero']);
        self::assertNull($row['cae']);
        self::assertSame(
            1,
            $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('comprobante_id', (int) $row['id'])
                ->countAllResults(),
        );
        $historial = $this->db->table('comprobantes_venta_estados')
            ->where('comprobante_id', (int) $row['id'])
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        self::assertCount(2, $historial);
        self::assertStringContainsString('No se pudo confirmar', (string) $historial[1]['detalle']);
        self::assertStringContainsString('no reemitas', (string) $historial[1]['detalle']);

        $this->db->query('DROP TRIGGER falla_guardado_autorizado');
        $this->gateway->encolarConsulta($this->autorizado('ref-3'));

        $resuelto = $this->consultar->execute($this->actor(), (int) $row['id']);

        self::assertSame(Comprobante::AUTORIZADO, $resuelto->estado);
        self::assertSame(42, $resuelto->numero);
        self::assertSame('74123456789012', $resuelto->cae);
        $actualizado = $this->db->table('comprobantes_venta')
            ->where('id', (int) $row['id'])
            ->get()
            ->getRowArray();
        self::assertSame('AUTORIZADO', $actualizado['estado']);
        self::assertSame(42, (int) $actualizado['numero']);
        self::assertSame(
            1,
            $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('comprobante_id', (int) $row['id'])
                ->countAllResults(),
        );
        self::assertCount(1, $this->gateway->statusCalls);
    }

    public function testCriterio4UnRechazoLiberaElTramoEnLaMismaTransaccionYPermiteVolverAFacturar(): void
    {
        $this->gateway->encolarAutorizacion($this->rechazado('ref-4'));

        $rechazado = $this->caso->execute($this->actor(), $this->input('ref-4'), 1, [11]);

        self::assertSame(Comprobante::RECHAZADO, $rechazado->estado);
        $fila = $this->db->table('comprobantes_venta')->where('id', $rechazado->comprobanteId)->get()->getRowArray();
        self::assertSame('RECHAZADO', $fila['estado']);
        self::assertSame(
            0,
            $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('tramo_id', 11)
                ->countAllResults(),
        );

        $this->gateway->encolarAutorizacion($this->autorizado('ref-5'));
        $nuevo = $this->caso->execute($this->actor(), $this->input('ref-5'), 1, [11]);

        self::assertSame(Comprobante::AUTORIZADO, $nuevo->estado);
        self::assertFalse($nuevo->existente);
        self::assertSame(2, $this->db->table('comprobantes_venta')->countAllResults());
        $links = $this->db->table('comprobantes_venta_viajes')
            ->where('empresa_id', 7)
            ->where('tramo_id', 11)
            ->get()
            ->getResultArray();
        self::assertCount(1, $links);
        self::assertSame($nuevo->comprobanteId, (int) $links[0]['comprobante_id']);
        self::assertCount(2, $this->gateway->authorizeCalls);
    }

    public function testCriterio4SiFallaElGuardadoDelRechazoNoSeLiberaElVinculo(): void
    {
        $this->db->query(
            "CREATE TRIGGER falla_guardado_rechazon BEFORE UPDATE ON comprobantes_venta "
            . "WHEN NEW.estado = 'RECHAZADO' "
            . "BEGIN SELECT RAISE(ABORT, 'falla de guardado simulada'); END"
        );
        $this->gateway->encolarAutorizacion($this->rechazado('ref-4b'));

        $resultado = $this->caso->execute($this->actor(), $this->input('ref-4b'), 1, [11]);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        $fila = $this->db->table('comprobantes_venta')
            ->where('external_reference', 'ref-4b')
            ->get()
            ->getRowArray();
        self::assertSame('PENDIENTE', $fila['estado']);
        self::assertSame(
            1,
            $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('comprobante_id', (int) $fila['id'])
                ->countAllResults(),
        );
    }

    /** @return iterable<string, array{0:string}> */
    public static function conexionesRechazadas(): iterable
    {
        yield 'sin conexión configurada' => ['La empresa no tiene configurada la conexión de facturación electrónica.'];
        yield 'HTTP 400' => ['El portal rechazó la configuración (HTTP 400).'];
        yield 'HTTP 401' => ['El portal rechazó la configuración (HTTP 401).'];
        yield 'HTTP 403' => ['El portal rechazó la configuración (HTTP 403).'];
    }

    #[DataProvider('conexionesRechazadas')]
    public function testCriterio5SinConexionNoDejaComprobanteNiReservaYPermiteReintentarLaMismaReferencia(
        string $mensajeConexion,
    ): void {
        $this->gateway->encolarAutorizacion(new ArcaConfigurationException($mensajeConexion));

        try {
            $this->caso->execute($this->actor(), $this->input('ref-5'), 1, [11]);
            self::fail('Una conexión rechazada no puede dejar comprobante ni reserva.');
        } catch (ArcaConfigurationException $exception) {
            self::assertSame($mensajeConexion, $exception->getMessage());
        }

        self::assertSame(0, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_viajes')->countAllResults());

        $this->gateway->encolarAutorizacion($this->autorizado('ref-5'));
        $resultado = $this->caso->execute($this->actor(), $this->input('ref-5'), 1, [11]);

        self::assertFalse($resultado->existente);
        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(1, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertSame(
            1,
            $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('comprobante_id', $resultado->comprobanteId)
                ->countAllResults(),
        );
        self::assertCount(2, $this->gateway->authorizeCalls);
        self::assertSame(0, $this->transDepthEnAuthorize);
        self::assertSame(Comprobante::PENDIENTE, $this->estadoEnAuthorize);
    }

    public function testCriterio6PortalCaidoDejaPendienteConReservaYMotivoEnHistorial(): void
    {
        $this->gateway->encolarAutorizacion(new ArcaUnavailableException('timeout'));
        $this->gateway->encolarConsulta(new ArcaUnavailableException('sin conexión'));

        $resultado = $this->caso->execute($this->actor(), $this->input('ref-6'), 1, [11]);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        $fila = $this->db->table('comprobantes_venta')
            ->where('external_reference', 'ref-6')
            ->get()
            ->getRowArray();
        self::assertSame('PENDIENTE', $fila['estado']);
        self::assertSame(
            1,
            $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('comprobante_id', (int) $fila['id'])
                ->countAllResults(),
        );
        $historial = $this->db->table('comprobantes_venta_estados')
            ->where('comprobante_id', (int) $fila['id'])
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        self::assertCount(2, $historial);
        self::assertStringContainsString('no respondió', (string) $historial[1]['detalle']);
        self::assertStringContainsString('no reemitas', (string) $historial[1]['detalle']);

        $segundo = $this->caso->execute($this->actor(), $this->input('ref-6'), 1, [11]);

        self::assertTrue($segundo->existente);
        self::assertSame(Comprobante::PENDIENTE, $segundo->estado);
        self::assertCount(1, $this->gateway->authorizeCalls);
        self::assertSame(1, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertSame(1, $this->db->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testFacturaDeVariosTramosConUnoYaReservadoNoReservaNinguno(): void
    {
        $this->gateway->encolarAutorizacion($this->autorizado('ref-7a'));
        $primero = $this->caso->execute(
            $this->actor(),
            $this->input('ref-7a', 'Flete tramo 2', '500.0000'),
            1,
            [12],
        );
        self::assertSame(Comprobante::AUTORIZADO, $primero->estado);

        try {
            $this->caso->execute($this->actor(), $this->inputDosTramos('ref-7b'), 1, [11, 12]);
            self::fail('Un tramo ya reservado no se factura otra vez.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('ya se está facturando en otro comprobante', $exception->getMessage());
        }

        self::assertSame(1, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertSame(
            0,
            $this->db->table('comprobantes_venta')
                ->where('external_reference', 'ref-7b')
                ->countAllResults(),
        );
        $links = $this->db->table('comprobantes_venta_viajes')->get()->getResultArray();
        self::assertCount(1, $links);
        self::assertSame(12, (int) $links[0]['tramo_id']);
        self::assertCount(1, $this->gateway->authorizeCalls);
    }

    public function testCriterio12EmpresaYSucursalSeRespetanEnBloqueoLecturaYReserva(): void
    {
        $actorSucursalEquivocada = $this->actor(7, false, [2]);
        try {
            $this->caso->execute($actorSucursalEquivocada, $this->input('ref-sucursal-mala'), 1, [11]);
            self::fail('Una sucursal no autorizada no puede bloquear ni facturar el viaje.');
        } catch (DomainException $exception) {
            self::assertSame('El viaje solicitado no existe o no está autorizado.', $exception->getMessage());
        }

        $actorOtraEmpresa = $this->actor(7, true);
        try {
            $this->caso->execute($actorOtraEmpresa, $this->input('ref-empresa-mala'), 2, [21]);
            self::fail('Un viaje de otra empresa no se factura.');
        } catch (DomainException $exception) {
            self::assertSame('El viaje solicitado no existe o no está autorizado.', $exception->getMessage());
        }

        self::assertSame(0, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_viajes')->countAllResults());
        self::assertCount(0, $this->gateway->authorizeCalls);

        self::assertSame([], $this->lector->tramosDeViaje(7, 2));
        self::assertSame([], $this->lector->tramosDeViaje(7, 3, [1]));
        self::assertArrayHasKey(31, $this->lector->tramosDeViaje(7, 3, [2]));

        $this->gateway->encolarAutorizacion($this->autorizado('ref-sucursal-ok'));
        $resultado = $this->caso->execute(
            $this->actor(7, false, [1]),
            $this->input('ref-sucursal-ok'),
            1,
            [11],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        $fila = $this->db->table('comprobantes_venta')
            ->where('id', $resultado->comprobanteId)
            ->get()
            ->getRowArray();
        self::assertSame(7, (int) $fila['empresa_id']);
        $link = $this->db->table('comprobantes_venta_viajes')->get()->getRowArray();
        self::assertSame(7, (int) $link['empresa_id']);
        self::assertSame(11, (int) $link['tramo_id']);
        self::assertSame($resultado->comprobanteId, (int) $link['comprobante_id']);
    }

    public function testCriterio7ClienteDistintoSeRechazaSinCrearComprobanteNiLlamarAlPortal(): void
    {
        try {
            $this->caso->execute($this->actor(), $this->input('ref-cliente', clienteId: 6), 1, [11]);
            self::fail('La factura no puede emitirse a un cliente distinto al del tramo.');
        } catch (DomainException $exception) {
            self::assertSame(
                'El tramo 1 es de otro cliente. Corregí el cliente del tramo en el viaje o emití la factura al cliente del tramo.',
                $exception->getMessage(),
            );
        }

        self::assertSame(0, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_viajes')->countAllResults());
        self::assertSame(0, $this->db->table('auditoria')->countAllResults());
        self::assertCount(0, $this->gateway->authorizeCalls);
    }

    public function testCriterio8ImporteDistintoSinConfirmarSeRechazaSinCrearNiLlamarAlPortal(): void
    {
        try {
            $this->caso->execute($this->actor(), $this->input('ref-importe', precio: '900.0000'), 1, [11]);
            self::fail('Un importe distinto al flete del tramo no se emite sin confirmación.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('900.00 PES', $exception->getMessage());
            self::assertStringContainsString('1000.00 PES', $exception->getMessage());
            self::assertStringContainsString('confirmá la diferencia', $exception->getMessage());
        }

        self::assertSame(0, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_detalle')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_estados')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_viajes')->countAllResults());
        self::assertSame(0, $this->db->table('auditoria')->countAllResults());
        self::assertCount(0, $this->gateway->authorizeCalls);
    }

    public function testCriterio8ImporteDistintoConfirmadoEmiteYAuditaLaDiferencia(): void
    {
        $this->gateway->encolarAutorizacion($this->autorizado('ref-importe-ok'));

        $resultado = $this->caso->execute(
            $this->actor(),
            $this->input('ref-importe-ok', precio: '900.0000', confirmaDiferencia: true),
            1,
            [11],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(1, $this->gateway->authorizeCalls);
        self::assertSame(
            1,
            $this->db->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('comprobante_id', $resultado->comprobanteId)
                ->countAllResults(),
        );

        $auditoria = $this->db->table('auditoria')->get()->getResultArray();
        self::assertCount(1, $auditoria);
        $entry = $auditoria[0];
        self::assertSame('EMPRESA', $entry['alcance']);
        self::assertSame(AuditAction::FACTURACION_DIFERENCIA_IMPORTE_CONFIRMADA->value, $entry['accion']);
        self::assertSame('comprobantes_venta', $entry['entidad']);
        self::assertSame((string) $resultado->comprobanteId, (string) $entry['entidad_id']);
        self::assertSame(7, (int) $entry['empresa_id']);
        self::assertSame(1, (int) $entry['actor_usuario_id']);
        self::assertSame(7, (int) $entry['actor_empresa_id']);
        $before = json_decode((string) $entry['valores_anteriores'], true);
        $after = json_decode((string) $entry['valores_nuevos'], true);
        self::assertSame(['suma_fletes' => '1000.00'], $before);
        self::assertSame([
            'neto_facturado' => '900.00',
            'moneda' => 'PES',
            'viaje_id' => 1,
            'tramos' => [11],
        ], $after);
    }

    public function testCriterio8ConfirmadoSinDiferenciaNoRegistraAuditoria(): void
    {
        $this->gateway->encolarAutorizacion($this->autorizado('ref-sin-dif'));

        $resultado = $this->caso->execute(
            $this->actor(),
            $this->input('ref-sin-dif', confirmaDiferencia: true),
            1,
            [11],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(0, $this->db->table('auditoria')->countAllResults());
    }

    public function testCriterio8ToleranciaDeUnCentavoPorTramo(): void
    {
        try {
            $this->caso->execute(
                $this->actor(),
                $this->inputDosTramos('ref-tol-excede', '1000.0000', '500.0300'),
                1,
                [11, 12],
            );
            self::fail('Tres centavos superan la tolerancia de dos centavos por dos tramos.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('1500.03 PES', $exception->getMessage());
            self::assertStringContainsString('1500.00 PES', $exception->getMessage());
        }

        self::assertSame(0, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertCount(0, $this->gateway->authorizeCalls);

        $this->gateway->encolarAutorizacion($this->autorizado('ref-tol-ok'));
        $resultado = $this->caso->execute(
            $this->actor(),
            $this->inputDosTramos('ref-tol-ok', '1000.0000', '500.0200'),
            1,
            [11, 12],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(2, $this->db->table('comprobantes_venta_viajes')->countAllResults());
        self::assertSame(0, $this->db->table('auditoria')->countAllResults());
    }

    public function testCriterio8FacturaEnPesDeUnTramoEnDolaresComparaContraElEquivalenteEnPesos(): void
    {
        try {
            $this->caso->execute($this->actor(), $this->input('ref-usd-pes-mal', precio: '5000.0000'), 1, [14]);
            self::fail('En pesos se compara contra el equivalente en pesos del tramo en dólares.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('5000.00 PES', $exception->getMessage());
            self::assertStringContainsString('5000000.00 PES', $exception->getMessage());
        }

        self::assertSame(0, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertCount(0, $this->gateway->authorizeCalls);

        $this->gateway->encolarAutorizacion($this->autorizado('ref-usd-pes-ok'));
        $resultado = $this->caso->execute(
            $this->actor(),
            $this->input('ref-usd-pes-ok', precio: '5000000.0000'),
            1,
            [14],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(1, $this->db->table('comprobantes_venta_viajes')->where('tramo_id', 14)->get()->getResultArray());
    }

    public function testFacturaCComparaElNetoCalculadoSinIva(): void
    {
        $this->db->table('viaje_operativo_tramos')
            ->where('id', 11)
            ->update(['flete_facturacion' => '1210.0000', 'flete_facturacion_ars' => '1210.0000']);
        $this->gateway->encolarAutorizacion($this->autorizado('ref-factura-c'));

        $resultado = $this->caso->execute(
            $this->actor(),
            $this->input('ref-factura-c', precio: '1210.0000'),
            1,
            [11],
        );

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame('1210.00', $this->gateway->authorizeCalls[0]->impNeto);
        self::assertSame('0.00', $this->gateway->authorizeCalls[0]->impIva);
        self::assertSame(0, $this->db->table('auditoria')->countAllResults());
    }

    public function testSiFallaLaAuditoriaSeRevierteTodoYNoSeLlamaAlPortal(): void
    {
        $this->db->query(
            "CREATE TRIGGER falla_auditoria BEFORE INSERT ON auditoria "
            . "WHEN NEW.accion = 'facturacion.diferencia_importe_confirmada' "
            . "BEGIN SELECT RAISE(ABORT, 'falla de auditoria simulada'); END"
        );
        $this->gateway->encolarAutorizacion($this->autorizado('ref-audit-falla'));

        try {
            $this->caso->execute(
                $this->actor(),
                $this->input('ref-audit-falla', precio: '900.0000', confirmaDiferencia: true),
                1,
                [11],
            );
            self::fail('La falla de auditoría debe revertir la emisión.');
        } catch (Throwable $error) {
            self::assertStringContainsString('auditor', mb_strtolower($error->getMessage()));
        }

        self::assertSame(0, $this->db->table('comprobantes_venta')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_detalle')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_estados')->countAllResults());
        self::assertSame(0, $this->db->table('comprobantes_venta_viajes')->countAllResults());
        self::assertSame(0, $this->db->table('auditoria')->countAllResults());
        self::assertCount(0, $this->gateway->authorizeCalls);
    }

    public function testCriterio1MariaDbDosConexionesRealesIntercalanElMismoTramo(): void
    {
        $dsn = getenv('FACTURACION_MYSQL');
        if (! is_string($dsn) || $dsn === '') {
            $dsn = getenv('CUSTOMER_ACCOUNTS_MYSQL');
        }
        if (! is_string($dsn) || $dsn === '') {
            $this->markTestSkipped(
                'La concurrencia real necesita MariaDB: definí FACTURACION_MYSQL=host:usuario:clave:base '
                . '(o CUSTOMER_ACCOUNTS_MYSQL).'
            );
        }

        [$host, $user, $password, $database] = explode(':', $dsn);
        $prefix = 'fact_' . bin2hex(random_bytes(4)) . '_';
        $params = [
            'hostname' => $host,
            'username' => $user,
            'password' => $password,
            'database' => $database,
            'DBDriver' => 'MySQLi',
            'DBPrefix' => $prefix,
            'DBDebug' => true,
            'charset' => 'utf8mb4',
            'DBCollat' => 'utf8mb4_general_ci',
        ];

        $first = Database::connect($params, false);
        $second = null;

        try {
            $this->crearEsquema($first);
            $this->sembrar($first);

            $gateway = new FacturacionProbeArcaGateway();
            $clock = new RelojFacturacionFijo(new DateTimeImmutable('2026-12-12 10:00:00'));
            $primeroCaso = $this->armarCaso($first, $gateway, $clock);
            $second = Database::connect($params, false);
            $segundoCaso = $this->armarCaso($second, $gateway, $clock);

            $transDepth = null;
            $estado = null;
            $vinculos = null;
            $errorSegunda = null;
            $gateway->onAuthorize = function (ComprobanteParaAutorizar $comprobante) use (
                $first,
                $segundoCaso,
                &$transDepth,
                &$estado,
                &$vinculos,
                &$errorSegunda,
            ): void {
                $transDepth = $first->transDepth;
                $row = $first->table('comprobantes_venta')
                    ->where('empresa_id', $comprobante->companyId)
                    ->where('external_reference', $comprobante->externalReference)
                    ->get()
                    ->getRowArray();
                $estado = $row === null ? null : (string) $row['estado'];
                $vinculos = $row === null ? null : $first->table('comprobantes_venta_viajes')
                    ->where('empresa_id', $comprobante->companyId)
                    ->where('comprobante_id', (int) $row['id'])
                    ->countAllResults();

                try {
                    $segundoCaso->execute($this->actor(), $this->input('ref-maria-2'), 1, [11]);
                } catch (Throwable $error) {
                    $errorSegunda = $error;
                }
            };
            $gateway->encolarAutorizacion($this->autorizado('ref-maria-1'));

            $primero = $primeroCaso->execute($this->actor(), $this->input('ref-maria-1'), 1, [11]);

            self::assertSame(Comprobante::AUTORIZADO, $primero->estado);
            self::assertSame(0, $transDepth, 'Durante authorize() no puede quedar una transacción abierta.');
            self::assertSame(Comprobante::PENDIENTE, $estado);
            self::assertSame(1, $vinculos);
            self::assertInstanceOf(DomainException::class, $errorSegunda);
            self::assertStringContainsString('ya se está facturando en otro comprobante', $errorSegunda->getMessage());
            self::assertCount(1, $gateway->authorizeCalls);
            self::assertSame(1, $first->table('comprobantes_venta')->countAllResults());
            $links = $first->table('comprobantes_venta_viajes')->get()->getResultArray();
            self::assertCount(1, $links);
            self::assertSame($primero->comprobanteId, (int) $links[0]['comprobante_id']);
            self::assertSame(11, (int) $links[0]['tramo_id']);
        } finally {
            if ($second instanceof BaseConnection) {
                $second->close();
            }
            foreach ([
                'auditoria',
                'comprobantes_venta_viajes',
                'comprobantes_venta_estados',
                'comprobantes_venta_detalle',
                'comprobantes_venta',
                'viaje_operativo_tramos',
                'viajes_operativos',
                'facturacion_referencias_contables',
                'clientes',
            ] as $table) {
                $first->query('DROP TABLE IF EXISTS ' . $first->prefixTable($table));
            }
            $first->close();
        }
    }

    private function armarCaso(
        BaseConnection $db,
        FacturacionProbeArcaGateway $gateway,
        RelojFacturacionFijo $clock,
    ): EmitirFacturaDeViaje {
        $emitir = new EmitirComprobante(
            new CodeIgniterComprobanteRepository($db),
            new CodeIgniterClienteFiscalReader($db),
            new CodeIgniterFacturacionUnitOfWork($db),
            $clock,
            $gateway,
            new AplicadorResultadoArca(),
        );

        return new EmitirFacturaDeViaje(
            new PrepararEmisionComprobante(new CodeIgniterComprobanteReadModel($db)),
            $emitir,
            new CodeIgniterTramoFacturableReader($db),
            new CodeIgniterComprobanteViajeRepository($db),
            new CodeIgniterAuditTrail($db),
        );
    }

    private function crearEsquema(BaseConnection $db): void
    {
        $mysql = $db->DBDriver !== 'SQLite3';
        $pk = $mysql ? 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $tabla = static fn (string $nombre): string => $db->prefixTable($nombre);

        $tablas = [
            "CREATE TABLE {$tabla('auditoria')} ("
            . "id {$pk}, empresa_id INT NULL, sucursal_id INT NULL, actor_usuario_id INT NULL, "
            . 'actor_empresa_id INT NULL, alcance VARCHAR(10) NOT NULL, accion VARCHAR(60) NOT NULL, '
            . 'entidad VARCHAR(60) NOT NULL, entidad_id VARCHAR(64) NULL, valores_anteriores LONGTEXT NULL, '
            . 'valores_nuevos LONGTEXT NULL, motivo VARCHAR(255) NULL, ip VARCHAR(45) NULL, '
            . 'user_agent VARCHAR(255) NULL, request_id VARCHAR(36) NULL, fecha DATETIME NOT NULL, '
            . 'created_at DATETIME NULL)',
            "CREATE TABLE {$tabla('clientes')} ("
            . 'id INT NOT NULL PRIMARY KEY, empresa_id INT NOT NULL, nombre VARCHAR(255) NOT NULL, '
            . 'identificacion_fiscal VARCHAR(50) NULL, identificacion_fiscal_tipo INT NULL, '
            . 'condicion_iva_receptor_id INT NULL, pais_exportacion_codigo VARCHAR(10) NULL, '
            . 'pais_exportacion_nombre VARCHAR(100) NULL, domicilio_exportacion VARCHAR(300) NULL, '
            . 'direccion VARCHAR(500) NULL, cuit_pais_cliente VARCHAR(11) NULL, '
            . 'id_impositivo_extranjero VARCHAR(50) NULL, deleted_at DATETIME NULL, '
            . 'activo TINYINT NOT NULL DEFAULT 1)',
            "CREATE TABLE {$tabla('facturacion_referencias_contables')} ("
            . 'id INT NOT NULL PRIMARY KEY, empresa_id INT NOT NULL, codigo_arca INT NOT NULL, '
            . 'nombre VARCHAR(100) NOT NULL, porcentaje DECIMAL(6,3) NOT NULL, activo TINYINT NOT NULL DEFAULT 1)',
            "CREATE TABLE {$tabla('comprobantes_venta')} ("
            . "id {$pk}, empresa_id INT NOT NULL, cliente_id INT NOT NULL, tipo_comprobante INT NOT NULL, "
            . "punto_venta INT NOT NULL, numero INT NULL, external_reference VARCHAR(64) NOT NULL, "
            . "fecha DATE NOT NULL, concepto INT NOT NULL, moneda VARCHAR(3) NOT NULL DEFAULT 'PES', "
            . 'cotizacion DECIMAL(18,4) NOT NULL DEFAULT 1, imp_total DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . 'imp_neto DECIMAL(18,2) NOT NULL DEFAULT 0, imp_iva DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . 'imp_trib DECIMAL(18,2) NOT NULL DEFAULT 0, imp_tot_conc DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . 'imp_op_ex DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . "estado VARCHAR(20) NOT NULL DEFAULT 'BORRADOR', cae VARCHAR(20) NULL, "
            . 'cae_vencimiento DATE NULL, observaciones TEXT NULL, anulado TINYINT NOT NULL DEFAULT 0, '
            . 'anulacion_motivo VARCHAR(255) NULL, emisor_cuit VARCHAR(11) NULL, '
            . 'emisor_razon_social VARCHAR(180) NULL, emisor_domicilio VARCHAR(240) NULL, '
            . 'emisor_condicion_iva_id INT NULL, emisor_ingresos_brutos VARCHAR(40) NULL, '
            . 'emisor_inicio_actividades DATE NULL, emisor_cuit_certificado VARCHAR(11) NULL, '
            . 'fecha_servicio_desde DATE NULL, fecha_servicio_hasta DATE NULL, fecha_vencimiento_pago DATE NULL, '
            . 'tipo_expo TINYINT NULL, dst_cmp INT NULL, dst_cmp_nombre VARCHAR(100) NULL, '
            . 'domicilio_cliente VARCHAR(300) NULL, cuit_pais_cliente VARCHAR(11) NULL, '
            . 'id_impositivo VARCHAR(50) NULL, forma_pago VARCHAR(50) NULL, incoterms VARCHAR(3) NULL, '
            . 'incoterms_ds VARCHAR(20) NULL, idioma_cbte TINYINT NULL, fecha_pago DATE NULL, '
            . 'permiso_existente VARCHAR(1) NULL, created_at DATETIME NULL, updated_at DATETIME NULL)',
            "CREATE TABLE {$tabla('comprobantes_venta_detalle')} ("
            . "id {$pk}, comprobante_id INT NOT NULL, secuencia INT NOT NULL, descripcion TEXT NOT NULL, "
            . 'cantidad DECIMAL(18,4) NOT NULL, precio_unitario DECIMAL(18,4) NOT NULL, '
            . 'importe DECIMAL(18,2) NOT NULL, alicuota_iva_id INT NULL, alicuota_porcentaje DECIMAL(6,3) NULL, '
            . 'equipo_id INT NULL, umed INT NULL, codigo_exportacion VARCHAR(50) NULL, '
            . 'bonificacion DECIMAL(18,2) NULL)',
            "CREATE TABLE {$tabla('comprobantes_venta_estados')} ("
            . "id {$pk}, comprobante_id INT NOT NULL, estado VARCHAR(20) NOT NULL, fecha DATETIME NOT NULL, "
            . 'codigo VARCHAR(20) NULL, detalle TEXT NULL)',
            "CREATE TABLE {$tabla('viajes_operativos')} ("
            . 'id INT NOT NULL PRIMARY KEY, empresa_id INT NOT NULL, sucursal_id INT NOT NULL, '
            . 'numero INT NOT NULL, estado VARCHAR(20) NOT NULL)',
            "CREATE TABLE {$tabla('viaje_operativo_tramos')} ("
            . 'id INT NOT NULL PRIMARY KEY, viaje_id INT NOT NULL, empresa_id INT NOT NULL, '
            . 'sucursal_id INT NOT NULL, orden INT NOT NULL, cliente_id INT NULL, '
            . 'origen VARCHAR(200) NOT NULL, destino VARCHAR(200) NOT NULL, fecha_fin DATE NULL, '
            . "moneda CHAR(3) NOT NULL DEFAULT 'ARS', cotizacion DECIMAL(18,6) NOT NULL DEFAULT 1, "
            . 'flete_facturacion DECIMAL(18,4) NOT NULL DEFAULT 0, '
            . 'flete_facturacion_ars DECIMAL(18,4) NOT NULL DEFAULT 0, anulado_at DATETIME NULL)',
            "CREATE TABLE {$tabla('comprobantes_venta_viajes')} ("
            . "id {$pk}, empresa_id INT NOT NULL, comprobante_id INT NOT NULL, viaje_id INT NOT NULL, "
            . 'tramo_id INT NOT NULL, cliente_id INT NOT NULL, importe_facturado DECIMAL(18,2) NOT NULL, '
            . 'created_at DATETIME NULL)',
        ];

        foreach ($tablas as $sql) {
            $db->query($sql . $engine);
        }

        $db->query(
            'CREATE UNIQUE INDEX ' . $tabla('uq_comprobantes_venta_referencia')
            . ' ON ' . $tabla('comprobantes_venta') . ' (empresa_id, external_reference)'
        );
        $db->query(
            'CREATE UNIQUE INDEX ' . $tabla('uq_comprobantes_venta_viajes_tramo')
            . ' ON ' . $tabla('comprobantes_venta_viajes') . ' (empresa_id, tramo_id)'
        );
    }

    private function sembrar(BaseConnection $db): void
    {
        $db->table('clientes')->insertBatch([
            [
                'id' => 5, 'empresa_id' => 7, 'nombre' => 'Cliente de prueba',
                'identificacion_fiscal' => '20123456789', 'identificacion_fiscal_tipo' => 80,
                'condicion_iva_receptor_id' => 5, 'deleted_at' => null, 'activo' => 1,
            ],
            [
                'id' => 6, 'empresa_id' => 7, 'nombre' => 'Otro cliente',
                'identificacion_fiscal' => '20111111112', 'identificacion_fiscal_tipo' => 80,
                'condicion_iva_receptor_id' => 5, 'deleted_at' => null, 'activo' => 1,
            ],
            [
                'id' => 12, 'empresa_id' => 8, 'nombre' => 'Cliente de otra empresa',
                'identificacion_fiscal' => '20333333333', 'identificacion_fiscal_tipo' => 80,
                'condicion_iva_receptor_id' => 5, 'deleted_at' => null, 'activo' => 1,
            ],
        ]);

        $db->table('facturacion_referencias_contables')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'codigo_arca' => 3, 'nombre' => 'IVA 0%', 'porcentaje' => '0.000', 'activo' => 1],
            ['id' => 2, 'empresa_id' => 7, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1],
            ['id' => 3, 'empresa_id' => 8, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1],
        ]);

        $db->table('viajes_operativos')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'numero' => 9, 'estado' => 'EN_CURSO'],
            ['id' => 2, 'empresa_id' => 8, 'sucursal_id' => 9, 'numero' => 10, 'estado' => 'EN_CURSO'],
            ['id' => 3, 'empresa_id' => 7, 'sucursal_id' => 2, 'numero' => 11, 'estado' => 'EN_CURSO'],
        ]);

        $db->table('viaje_operativo_tramos')->insertBatch([
            [
                'id' => 11, 'viaje_id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'orden' => 1,
                'cliente_id' => 5, 'origen' => 'Oberá', 'destino' => 'Posadas', 'fecha_fin' => '2026-12-10',
                'moneda' => 'ARS', 'cotizacion' => '1.000000', 'flete_facturacion' => '1000.0000',
                'flete_facturacion_ars' => '1000.0000', 'anulado_at' => null,
            ],
            [
                'id' => 12, 'viaje_id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'orden' => 2,
                'cliente_id' => 5, 'origen' => 'Posadas', 'destino' => 'Encarnación', 'fecha_fin' => '2026-12-10',
                'moneda' => 'ARS', 'cotizacion' => '1.000000', 'flete_facturacion' => '500.0000',
                'flete_facturacion_ars' => '500.0000', 'anulado_at' => null,
            ],
            [
                'id' => 21, 'viaje_id' => 2, 'empresa_id' => 8, 'sucursal_id' => 9, 'orden' => 1,
                'cliente_id' => 12, 'origen' => 'Posadas', 'destino' => 'Corrientes', 'fecha_fin' => '2026-12-10',
                'moneda' => 'ARS', 'cotizacion' => '1.000000', 'flete_facturacion' => '900.0000',
                'flete_facturacion_ars' => '900.0000', 'anulado_at' => null,
            ],
            [
                'id' => 31, 'viaje_id' => 3, 'empresa_id' => 7, 'sucursal_id' => 2, 'orden' => 1,
                'cliente_id' => 5, 'origen' => 'Oberá', 'destino' => 'Rosario', 'fecha_fin' => '2026-12-10',
                'moneda' => 'ARS', 'cotizacion' => '1.000000', 'flete_facturacion' => '700.0000',
                'flete_facturacion_ars' => '700.0000', 'anulado_at' => null,
            ],
            [
                'id' => 14, 'viaje_id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'orden' => 3,
                'cliente_id' => 5, 'origen' => 'Posadas', 'destino' => 'Rosario', 'fecha_fin' => '2026-12-10',
                'moneda' => 'USD', 'cotizacion' => '1000.000000', 'flete_facturacion' => '5000.0000',
                'flete_facturacion_ars' => '5000000.0000', 'anulado_at' => null,
            ],
        ]);
    }

    private function actor(int $companyId = 7, bool $allBranches = true, array $branchIds = []): ActorContext
    {
        return new ActorContext(
            1,
            $companyId,
            false,
            $allBranches,
            ['Administrador'],
            ['facturacion.emitir', 'viajes.ver'],
            $branchIds,
        );
    }

    private function input(
        string $referencia = 'ref-1',
        string $descripcion = 'Flete viaje #9 tramo 1: Oberá → Posadas',
        string $precio = '1000.0000',
        int $clienteId = 5,
        bool $confirmaDiferencia = false,
    ): ComprobanteEmisionInput {
        return new ComprobanteEmisionInput(
            clienteId: $clienteId,
            tipoComprobante: 11,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: $referencia,
            renglones: [
                new ComprobanteLineaInput($descripcion, '1.0000', $precio, 1),
            ],
            confirmaDiferencia: $confirmaDiferencia,
        );
    }

    private function inputDosTramos(
        string $referencia,
        string $precio1 = '1000.0000',
        string $precio2 = '500.0000',
        bool $confirmaDiferencia = false,
    ): ComprobanteEmisionInput {
        return new ComprobanteEmisionInput(
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-12'),
            referenciaExterna: $referencia,
            renglones: [
                new ComprobanteLineaInput('Flete viaje #9 tramo 1: Oberá → Posadas', '1.0000', $precio1, 1),
                new ComprobanteLineaInput('Flete viaje #9 tramo 2: Posadas → Encarnación', '1.0000', $precio2, 1),
            ],
            confirmaDiferencia: $confirmaDiferencia,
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

final class FacturacionProbeArcaGateway implements \App\Application\Facturacion\Port\ArcaGateway
{
    /** @var list<AutorizacionResult|Throwable> */
    public array $autorizaciones = [];

    /** @var list<AutorizacionResult|Throwable> */
    public array $consultas = [];

    /** @var list<ComprobanteParaAutorizar> */
    public array $authorizeCalls = [];

    /** @var list<array{0:int,1:string}> */
    public array $statusCalls = [];

    /** @var (Closure(ComprobanteParaAutorizar): void)|null */
    public ?Closure $onAuthorize = null;

    public function encolarAutorizacion(AutorizacionResult|Throwable $respuesta): void
    {
        $this->autorizaciones[] = $respuesta;
    }

    public function encolarConsulta(AutorizacionResult|Throwable $respuesta): void
    {
        $this->consultas[] = $respuesta;
    }

    public function authorize(ComprobanteParaAutorizar $comprobante): AutorizacionResult
    {
        $this->authorizeCalls[] = $comprobante;

        if ($this->onAuthorize !== null) {
            ($this->onAuthorize)($comprobante);
        }

        return $this->siguiente($this->autorizaciones, 'autorización');
    }

    public function statusByReference(int $companyId, string $externalReference): AutorizacionResult
    {
        $this->statusCalls[] = [$companyId, $externalReference];

        return $this->siguiente($this->consultas, 'consulta de estado');
    }

    /** @param list<AutorizacionResult|Throwable> $cola */
    private function siguiente(array &$cola, string $operacion): AutorizacionResult
    {
        if ($cola === []) {
            throw new RuntimeException('El guion no tiene respuesta para la ' . $operacion . '.');
        }

        $respuesta = array_shift($cola);

        if ($respuesta instanceof Throwable) {
            throw $respuesta;
        }

        return $respuesta;
    }
}
