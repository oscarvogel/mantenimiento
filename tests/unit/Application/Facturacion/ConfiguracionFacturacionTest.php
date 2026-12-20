<?php

declare(strict_types=1);

use App\Application\Audit\AuditEntry;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Facturacion\CargarAlicuotasIvaEstandar;
use App\Application\Facturacion\ConexionFacturacionInput;
use App\Application\Facturacion\ConexionFacturacionVista;
use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\EmisorFiscal;
use App\Application\Facturacion\FacturacionAccess;
use App\Application\Facturacion\GetConfiguracionFacturacion;
use App\Application\Facturacion\GuardarConexionFacturacion;
use App\Application\Facturacion\GuardarEmisorFiscal;
use App\Application\Facturacion\Port\AlicuotaIvaAdmin;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\Port\EmisorFiscalStore;
use App\Application\Facturacion\Port\FacturacionConnectionSettings;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Identity\ActorContext;
use PHPUnit\Framework\TestCase;

/**
 * Casos de uso de la pantalla de configuración de Facturación.
 *
 * Se prueban con dobles solo en los puertos: permiso `facturacion.configurar`,
 * empresa siempre del actor, validación en servidor y auditoría sin la clave
 * (en la misma transacción que el guardado).
 */
final class ConfiguracionFacturacionTest extends TestCase
{
    private const CLAVE = 'sk-configuracion-que-no-es-real';

    private function actor(array $permissions = ['facturacion.configurar'], int $companyId = 7): ActorContext
    {
        return new ActorContext(12, $companyId, false, true, [], $permissions, []);
    }

    private function superadmin(): ActorContext
    {
        return new ActorContext(1, null, true, true, [], ['facturacion.configurar'], []);
    }

    public function testConfigureResuelveLaEmpresaDelActorYSoloConPermiso(): void
    {
        self::assertSame(7, FacturacionAccess::configure($this->actor()));
    }

    public function testConfigureRechazaAlSuperadministradorGlobal(): void
    {
        $this->expectException(DomainException::class);
        FacturacionAccess::configure($this->superadmin());
    }

    public function testConfigureRechazaASinElPermiso(): void
    {
        $this->expectException(DomainException::class);
        FacturacionAccess::configure($this->actor(['facturacion.ver']));
    }

    public function testGetConfiguracionDevuelveElPayloadEnmascaradoDeLaEmpresa(): void
    {
        $conexiones = new ConfiguracionFacturacionFakeConexiones();
        $conexiones->vista = new ConexionFacturacionVista(5, 'https://portal.example.test', 'homologacion', 45, '20233472035', true, true, '2026-12-20 10:00:00');
        $readModel = new ConfiguracionFacturacionFakeReadModel();

        $payload = (new GetConfiguracionFacturacion($conexiones, new ConfiguracionFacturacionFakeEmisores(), $readModel))->execute($this->actor());

        self::assertSame(7, $readModel->companyId);
        self::assertSame('https://portal.example.test', $payload['conexion']['base_url']);
        self::assertTrue($payload['conexion']['tiene_api_key']);
        self::assertArrayNotHasKey('api_key', $payload['conexion']);
        self::assertArrayNotHasKey('api_key_cifrada', $payload['conexion']);
        self::assertSame([['id' => 1, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000']], $payload['alicuotas']);
        self::assertSame(['homologacion', 'produccion'], $payload['ambientes']);
        self::assertSame('Responsable Inscripto', $payload['condicionesIva'][1]);
        self::assertSame('CUIT', $payload['tiposDocumento'][80]);
        self::assertNull($payload['emisor']);
    }

    public function testGetConfiguracionExigeElPermisoDeConfigurar(): void
    {
        $this->expectException(DomainException::class);
        (new GetConfiguracionFacturacion(
            new ConfiguracionFacturacionFakeConexiones(),
            new ConfiguracionFacturacionFakeEmisores(),
            new ConfiguracionFacturacionFakeReadModel(),
        ))->execute($this->actor(['facturacion.ver']));
    }

    public function testGuardarConexionCifraYAuditaSinLaClave(): void
    {
        $conexiones = new ConfiguracionFacturacionFakeConexiones();
        $audit = new ConfiguracionFacturacionFakeAuditTrail();

        (new GuardarConexionFacturacion($conexiones, new ConfiguracionFacturacionFakeUow(), $audit))->execute($this->actor(), [
            'base_url' => 'https://portal.example.test',
            'ambiente' => 'produccion',
            'api_key' => self::CLAVE,
            'timeout_segundos' => '30',
            'cuit_emisor' => '20-23347203-5',
        ]);

        self::assertNotNull($conexiones->guardado);
        self::assertSame(self::CLAVE, $conexiones->guardado->apiKey);
        self::assertSame('20233472035', $conexiones->guardado->cuitEmisor);
        self::assertSame(30, $conexiones->guardado->timeoutSegundos);

        self::assertCount(1, $audit->entries);
        $entry = $audit->entries[0];
        self::assertSame('facturacion.conexion_guardada', $entry->action->value);
        self::assertSame('facturacion_conexiones', $entry->entity);
        self::assertSame('5', $entry->entityId);
        self::assertSame(7, $entry->companyId);

        $volcado = (string) json_encode([$entry->before, $entry->after]);
        self::assertStringNotContainsString(self::CLAVE, $volcado);
        self::assertTrue($entry->after['clave_actualizada']);
        self::assertTrue($entry->after['clave_configurada']);
        self::assertNull($entry->before);
    }

    public function testGuardarConexionSinClaveConservaLaGuardada(): void
    {
        $conexiones = new ConfiguracionFacturacionFakeConexiones();
        $conexiones->vista = new ConexionFacturacionVista(5, 'https://portal.example.test', 'homologacion', 60, null, true, true, '2026-12-01 09:00:00');
        $audit = new ConfiguracionFacturacionFakeAuditTrail();

        (new GuardarConexionFacturacion($conexiones, new ConfiguracionFacturacionFakeUow(), $audit))->execute($this->actor(), [
            'base_url' => 'https://portal.example.test',
            'ambiente' => 'homologacion',
            'api_key' => '',
            'timeout_segundos' => '',
            'cuit_emisor' => '',
        ]);

        self::assertNotNull($conexiones->guardado);
        self::assertNull($conexiones->guardado->apiKey, 'Conserva: el adaptador reusa el valor cifrado existente.');
        self::assertSame(60, $conexiones->guardado->timeoutSegundos);
        self::assertFalse($audit->entries[0]->after['clave_actualizada']);
        self::assertTrue($audit->entries[0]->before['clave_configurada'], 'El antes también va sin clave.');
    }

    public function testGuardarConexionSinClaveYSinConexionPreviaEsUnErrorClaro(): void
    {
        $conexiones = new ConfiguracionFacturacionFakeConexiones();

        try {
            (new GuardarConexionFacturacion($conexiones, new ConfiguracionFacturacionFakeUow(), new ConfiguracionFacturacionFakeAuditTrail()))->execute($this->actor(), [
                'base_url' => 'https://portal.example.test',
                'ambiente' => 'homologacion',
            ]);
            self::fail('Debió rechazar la conexión sin clave.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('clave de API', $exception->getMessage());
        }

        self::assertNull($conexiones->guardado);
    }

    /** @dataProvider conexionesInvalidas */
    public function testGuardarConexionValidaEnServidor(array $input, string $mensaje): void
    {
        $conexiones = new ConfiguracionFacturacionFakeConexiones();

        try {
            (new GuardarConexionFacturacion($conexiones, new ConfiguracionFacturacionFakeUow(), new ConfiguracionFacturacionFakeAuditTrail()))->execute($this->actor(), $input);
            self::fail('Debió rechazar: ' . $mensaje);
        } catch (DomainException $exception) {
            self::assertStringContainsString($mensaje, $exception->getMessage());
        }

        self::assertNull($conexiones->guardado);
    }

    /** @return iterable<string, array{0:array<string,mixed>,1:string}> */
    public static function conexionesInvalidas(): iterable
    {
        $valida = [
            'base_url' => 'https://portal.example.test',
            'ambiente' => 'homologacion',
            'api_key' => self::CLAVE,
            'timeout_segundos' => '60',
            'cuit_emisor' => '',
        ];

        yield 'url http' => [[...$valida, 'base_url' => 'http://portal.example.test'], 'https://'];
        yield 'url vacia' => [[...$valida, 'base_url' => ''], 'URL base'];
        yield 'url con espacios' => [[...$valida, 'base_url' => 'https://portal example.test'], 'espacios'];
        yield 'ambiente invalido' => [[...$valida, 'ambiente' => 'testing'], 'ambiente'];
        yield 'timeout cero' => [[...$valida, 'timeout_segundos' => '0'], 'timeout'];
        yield 'timeout no entero' => [[...$valida, 'timeout_segundos' => 'abc'], 'timeout'];
        yield 'cuit corto' => [[...$valida, 'cuit_emisor' => '2023347203'], '11 dígitos'];
    }

    public function testSiLaAuditoriaDeConexionFallaLaOperacionNoSeCompleta(): void
    {
        $conexiones = new ConfiguracionFacturacionFakeConexiones();
        $audit = new ConfiguracionFacturacionFakeAuditTrail();
        $audit->falla = true;

        $this->expectException(RuntimeException::class);

        (new GuardarConexionFacturacion($conexiones, new ConfiguracionFacturacionFakeUow(), $audit))->execute($this->actor(), [
            'base_url' => 'https://portal.example.test',
            'ambiente' => 'homologacion',
            'api_key' => self::CLAVE,
        ]);
    }

    public function testGuardarEmisorFiscalNormalizaYGuarda(): void
    {
        $emisores = new ConfiguracionFacturacionFakeEmisores();
        $audit = new ConfiguracionFacturacionFakeAuditTrail();

        (new GuardarEmisorFiscal($emisores, new ConfiguracionFacturacionFakeUow(), $audit))->execute($this->actor(), $this->emisorInput([
            'cuit' => '20-23347203-5',
        ]));

        self::assertNotNull($emisores->guardado);
        self::assertSame('20233472035', $emisores->guardado->cuit);
        self::assertSame('Empresa Ejemplo S.A.', $emisores->guardado->razonSocial);
        self::assertSame(1, $emisores->guardado->condicionIvaId);
        self::assertSame('2009-07-01', $emisores->guardado->inicioActividades);

        self::assertCount(1, $audit->entries);
        self::assertSame('facturacion.emisor_guardado', $audit->entries[0]->action->value);
        self::assertSame('facturacion_emisores', $audit->entries[0]->entity);
        self::assertSame('Empresa Ejemplo S.A.', $audit->entries[0]->after['razon_social']);
        self::assertNull($audit->entries[0]->before);
    }

    /** @dataProvider emisoresInvalidos */
    public function testGuardarEmisorFiscalValidaEnServidor(array $overrides, string $mensaje): void
    {
        $emisores = new ConfiguracionFacturacionFakeEmisores();

        try {
            (new GuardarEmisorFiscal($emisores, new ConfiguracionFacturacionFakeUow(), new ConfiguracionFacturacionFakeAuditTrail()))->execute($this->actor(), $this->emisorInput($overrides));
            self::fail('Debió rechazar: ' . $mensaje);
        } catch (DomainException $exception) {
            self::assertStringContainsString($mensaje, $exception->getMessage());
        }

        self::assertNull($emisores->guardado);
    }

    /** @return iterable<string, array{0:array<string,mixed>,1:string}> */
    public static function emisoresInvalidos(): iterable
    {
        yield 'cuit corto' => [['cuit' => '2023347203'], '11 dígitos'];
        yield 'sin razon social' => [['razon_social' => ''], 'razón social'];
        yield 'sin domicilio' => [['domicilio' => ''], 'domicilio'];
        yield 'sin localidad' => [['localidad' => ''], 'localidad'];
        yield 'sin provincia' => [['provincia' => ''], 'provincia'];
        yield 'sin codigo postal' => [['codigo_postal' => ''], 'código postal'];
        yield 'condicion inexistente' => [['condicion_iva_id' => '999'], 'condición de IVA'];
        yield 'condicion vacia' => [['condicion_iva_id' => ''], 'condición de IVA'];
        yield 'fecha inexistente' => [['inicio_actividades' => '2026-02-30'], 'no es una fecha válida'];
        yield 'fecha con otro formato' => [['inicio_actividades' => '01/07/2009'], 'no es una fecha válida'];
        yield 'razon demasiado larga' => [['razon_social' => str_repeat('a', 181)], 'largo permitido'];
        yield 'domicilio demasiado largo' => [['domicilio' => str_repeat('a', 241)], 'largo permitido'];
    }

    public function testCargarAlicuotasAuditaSoloSiInserto(): void
    {
        $admin = new ConfiguracionFacturacionFakeAlicuotas();
        $admin->insertadas = 3;
        $audit = new ConfiguracionFacturacionFakeAuditTrail();

        $resultado = (new CargarAlicuotasIvaEstandar($admin, new ConfiguracionFacturacionFakeUow(), $audit))->execute($this->actor());

        self::assertSame(3, $resultado);
        self::assertSame(7, $admin->companyId);
        self::assertArrayHasKey(5, $admin->estandares, 'Recibe la lista única de alícuotas estándar.');
        self::assertCount(1, $audit->entries);
        self::assertSame('facturacion.alicuotas_cargadas', $audit->entries[0]->action->value);
        self::assertSame(['insertadas' => 3], $audit->entries[0]->after);

        $admin->insertadas = 0;
        self::assertSame(0, (new CargarAlicuotasIvaEstandar($admin, new ConfiguracionFacturacionFakeUow(), $audit))->execute($this->actor()));
        self::assertCount(1, $audit->entries, 'Sin inserciones no hay auditoría nueva.');
    }

    public function testCargarAlicuotasExigeElPermiso(): void
    {
        $admin = new ConfiguracionFacturacionFakeAlicuotas();

        try {
            (new CargarAlicuotasIvaEstandar($admin, new ConfiguracionFacturacionFakeUow(), new ConfiguracionFacturacionFakeAuditTrail()))->execute($this->actor([]));
            self::fail('Debió exigir facturacion.configurar.');
        } catch (DomainException) {
            self::assertNull($admin->companyId);
        }
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function emisorInput(array $overrides = []): array
    {
        return array_replace([
            'cuit' => '20233472035',
            'razon_social' => 'Empresa Ejemplo S.A.',
            'nombre_fantasia' => '',
            'domicilio' => 'Concepción del Uruguay 2064',
            'localidad' => 'Oberá',
            'provincia' => 'Misiones',
            'codigo_postal' => '3360',
            'condicion_iva_id' => '1',
            'ingresos_brutos' => '9146718849',
            'inicio_actividades' => '2009-07-01',
        ], $overrides);
    }
}

final class ConfiguracionFacturacionFakeConexiones implements FacturacionConnectionSettings
{
    public ?ConexionFacturacionVista $vista = null;

    public ?ConexionFacturacionInput $guardado = null;

    public function vista(int $companyId): ?ConexionFacturacionVista
    {
        return $this->vista;
    }

    public function guardar(int $companyId, ConexionFacturacionInput $input): void
    {
        $this->guardado = $input;
        $this->vista = new ConexionFacturacionVista(
            5,
            $input->baseUrl,
            $input->ambiente,
            $input->timeoutSegundos,
            $input->cuitEmisor,
            true,
            true,
            '2026-12-20 10:00:00',
        );
    }
}

final class ConfiguracionFacturacionFakeEmisores implements EmisorFiscalStore
{
    public ?EmisorFiscal $guardado = null;

    public function find(int $companyId): ?EmisorFiscal
    {
        return $this->guardado;
    }

    public function save(int $companyId, EmisorFiscal $emisor): void
    {
        $this->guardado = $emisor;
    }
}

final class ConfiguracionFacturacionFakeReadModel implements ComprobanteReadModel
{
    public ?int $companyId = null;

    public function list(int $companyId, ComprobanteFilters $filters): array
    {
        return ['rows' => [], 'pagination' => ['page' => 1, 'perPage' => 20, 'total' => 0, 'totalPages' => 1]];
    }

    public function find(int $companyId, int $comprobanteId): ?array
    {
        return null;
    }

    public function searchClientes(int $companyId, string $term, int $limit = 20): array
    {
        return [];
    }

    public function cliente(int $companyId, int $clienteId): ?array
    {
        return null;
    }

    public function alicuotas(int $companyId): array
    {
        $this->companyId = $companyId;

        return [['id' => 1, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000']];
    }

    public function alicuota(int $companyId, int $alicuotaId): ?array
    {
        return null;
    }
}

final class ConfiguracionFacturacionFakeAlicuotas implements AlicuotaIvaAdmin
{
    public int $insertadas = 0;

    public ?int $companyId = null;

    /** @var array<int,array{nombre:string,porcentaje:string}> */
    public array $estandares = [];

    public function cargarEstandares(int $companyId, array $estandares): int
    {
        $this->companyId = $companyId;
        $this->estandares = $estandares;

        return $this->insertadas;
    }
}

final class ConfiguracionFacturacionFakeUow implements FacturacionUnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}

final class ConfiguracionFacturacionFakeAuditTrail implements AuditTrail
{
    /** @var list<AuditEntry> */
    public array $entries = [];

    public bool $falla = false;

    public function record(AuditEntry $entry): void
    {
        if ($this->falla) {
            throw new RuntimeException('No se pudo registrar la auditoría.');
        }

        $this->entries[] = $entry;
    }
}
