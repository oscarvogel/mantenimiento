<?php

declare(strict_types=1);

use App\Application\Chatbot\ResolveEntity;
use App\Application\Identity\ActorContext;
use App\Infrastructure\Chatbot\CodeIgniterEntityLookup;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class ResolveEntityTest extends TestCase
{
    private BaseConnection $db;
    private ResolveEntity $resolver;
    private ActorContext $actor;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            self::markTestSkipped('Se requiere sqlite3.');
        }
        $this->db = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->resolver = new ResolveEntity(new CodeIgniterEntityLookup($this->db));
        $this->actor = new ActorContext(1, 5, false, false, [], [
            'chatbot.usar', 'equipos.ver', 'empleados.ver', 'viajes.maestros.ver', 'viajes.ver',
            'ordenes.ver', 'planes.ver', 'neumaticos.ver', 'facturacion.ver', 'lecturas.ver',
        ], [3]);

        $this->db->query('CREATE TABLE equipos (id INT PRIMARY KEY, empresa_id INT, sucursal_id INT,
            codigo VARCHAR(50), patente VARCHAR(20), chasis VARCHAR(100), deleted_at DATETIME)');
        $this->db->query("INSERT INTO equipos VALUES
            (1,5,3,'ABC','AB123CD','Q12',NULL), (2,5,4,'ABC','AB123CD','Q12',NULL),
            (3,4,3,'ABC','AB123CD','Q12',NULL), (4,5,3,'ABC','AB123CD','Q12','2026-01-01')");
    }

    public function testOnlyVisibleExactMatchesResolve(): void
    {
        foreach (['#1', 'ABC', 'AB123CD', 'Q12'] as $query) {
            $result = $this->resolver->handle($this->actor, 'equipo', $query);
            self::assertSame('unique', $result['status']);
            self::assertSame([1], array_column($result['candidates'], 'id'));
        }
        foreach (['#2', '#3', '#4', 'ZYX'] as $query) {
            self::assertSame('none', $this->resolver->handle($this->actor, 'equipo', $query)['status']);
        }
        self::assertSame('ambiguous', $this->resolver->handle($this->actor, 'equipo', 'AB12')['status']);
        $noBranches = new ActorContext(1, 5, false, false, [], ['chatbot.usar', 'equipos.ver'], []);
        self::assertSame('none', $this->resolver->handle($noBranches, 'equipo', '#1')['status']);
    }

    public function testDriverSuggestionsAreBoundedAndNeverChooseHomonymsOrInactiveEmployees(): void
    {
        $this->db->query('CREATE TABLE empleados (id INT PRIMARY KEY, empresa_id INT, nombre VARCHAR(100),
            apellido VARCHAR(100), activo TINYINT, deleted_at DATETIME)');
        $this->db->query("INSERT INTO empleados VALUES (1,5,'Ana','Paz',1,NULL),(2,5,'Juan','Luz',0,NULL)");
        self::assertSame('ambiguous', $this->resolver->handle($this->actor, 'chofer', '#2')['status']);
        self::assertSame('unique', $this->resolver->handle($this->actor, 'chofer', 'Ana Paz')['status']);
        for ($i = 3; $i <= 10; $i++) {
            $this->db->query("INSERT INTO empleados VALUES (?,5,'Ana','Paz',1,NULL)", [$i]);
        }
        $result = $this->resolver->handle($this->actor, 'chofer', 'Ana Paz');
        self::assertSame('ambiguous', $result['status']);
        self::assertTrue($result['has_more']);
        self::assertCount(8, $result['candidates']);
    }

    public function testScopedReferences(): void
    {
        $this->db->query('CREATE TABLE planes_mantenimiento (id INT, empresa_id INT, equipo_id INT, activo TINYINT, deleted_at DATETIME)');
        $this->db->query('INSERT INTO planes_mantenimiento VALUES (1,5,1,1,NULL),(2,5,2,1,NULL),(3,5,3,1,NULL)');
        self::assertSame('ambiguous', $this->resolver->handle($this->actor, 'plan', 'ABC')['status']);
        self::assertSame('unique', $this->resolver->handle($this->actor, 'plan', '#1')['status']);
        self::assertSame('none', $this->resolver->handle($this->actor, 'plan', '#2')['status']);
        self::assertSame('none', $this->resolver->handle($this->actor, 'plan', '#3')['status']);

        $this->db->query('CREATE TABLE lecturas_equipo (id INT, empresa_id INT, equipo_id INT, sucursal_id INT, fecha_lectura DATETIME)');
        $this->db->query("INSERT INTO lecturas_equipo VALUES (1,5,1,4,'2026-12-18 12:00:00'),(2,5,2,3,'2026-12-18 12:00:00')");
        self::assertSame('unique', $this->resolver->handle($this->actor, 'lectura', '#1')['status']);
        self::assertSame('none', $this->resolver->handle($this->actor, 'lectura', '#2')['status']);

        foreach ([
            'ot' => ['ordenes_trabajo', 'numero VARCHAR(20)', 'OT-01'],
            'viaje' => ['viajes_operativos', 'numero INT', '99'],
            'neumatico' => ['neumaticos', 'numero VARCHAR(20)', 'N-01'],
        ] as $type => [$table, $field, $value]) {
            $this->db->query("CREATE TABLE {$table} (id INT, empresa_id INT, sucursal_id INT, {$field})");
            $this->db->query("INSERT INTO {$table} VALUES (1,5,3,?),(2,5,4,?),(3,4,3,?)", [$value, $value, $value]);
            self::assertSame('unique', $this->resolver->handle($this->actor, $type, $value)['status']);
            self::assertSame('none', $this->resolver->handle($this->actor, $type, '#2')['status']);
        }

        $this->db->query('CREATE TABLE clientes (id INT, empresa_id INT, nombre VARCHAR(100),
            identificacion_fiscal VARCHAR(30), activo TINYINT, deleted_at DATETIME)');
        $this->db->query("INSERT INTO clientes VALUES (1,5,'Prueba','TEST',1,NULL),(2,4,'Prueba','TEST',1,NULL)");
        $customer = $this->resolver->handle($this->actor, 'cliente', 'TEST');
        self::assertSame('unique', $customer['status']);
        self::assertStringNotContainsString('TEST', $customer['candidates'][0]['label']);

        $this->db->query('CREATE TABLE comprobantes_venta (id INT, empresa_id INT, tipo_comprobante INT, punto_venta INT, numero INT)');
        $this->db->query('INSERT INTO comprobantes_venta VALUES (1,5,1,1,42),(2,5,1,2,42),(3,4,1,1,42)');
        self::assertSame('ambiguous', $this->resolver->handle($this->actor, 'comprobante', '42')['status']);
        self::assertSame('none', $this->resolver->handle($this->actor, 'comprobante', '#3')['status']);
    }
}
