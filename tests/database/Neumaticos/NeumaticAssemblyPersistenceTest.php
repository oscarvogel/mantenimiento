<?php

declare(strict_types=1);

namespace Tests\Database\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\AssignNeumaticOnTruck;
use App\Application\Neumaticos\GetNeumaticAssembly;
use App\Application\Neumaticos\MountNeumatic;
use App\Application\Neumaticos\Port\NeumaticClock;
use App\Application\Neumaticos\Port\NeumaticReadingRecorder;
use App\Application\Neumaticos\SaveNeumaticAxleConfiguration;
use App\Database\Migrations\CreateEquipmentRelationsTable;
use App\Database\Migrations\CreateNeumaticoArmadoEjes;
use App\Database\Migrations\CreateNeumaticoColocaciones;
use App\Database\Migrations\CreateNeumaticosTables;
use App\Domain\Assets\EquipmentRelation;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticAssemblyReadModel;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticAxleConfigurationRepository;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticBranchScope;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticDepositRepository;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Neumaticos\NeumaticSchema;
use Throwable;

/**
 * Armado del camión contra las migraciones reales y tipos reales de columna:
 * configuración de ejes, catálogo de composición, read model, guardado y
 * asignación reutilizando `MountNeumatic`.
 */
final class NeumaticAssemblyPersistenceTest extends TestCase
{
    private BaseConnection $database;
    /** @var list<array{equipment: int, at: string, km: int, reference: string, user: int}> */
    private array $readings = [];

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La persistencia del armado de neumáticos requiere sqlite3.');
        }
        require_once APPPATH . 'Database/Migrations/2026-11-25-100000_CreateNeumaticosTables.php';
        require_once APPPATH . 'Database/Migrations/2026-11-25-150000_CreateNeumaticoColocaciones.php';
        require_once APPPATH . 'Database/Migrations/2026-12-21-100000_CreateNeumaticoArmadoEjes.php';
        require_once APPPATH . 'Database/Migrations/2026-08-08-110063_CreateEquipmentRelationsTable.php';

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true, 'foreignKeys' => true,
        ], false);

        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)');
        $this->database->query(
            'CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, codigo VARCHAR(20) NULL, '
            . 'nombre VARCHAR(80) NOT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL, UNIQUE (empresa_id, id))'
        );
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)');
        $this->database->query(
            'CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, nombre VARCHAR(100) NOT NULL, '
            . 'controla_km TINYINT NOT NULL DEFAULT 0, controla_horas TINYINT NOT NULL DEFAULT 0, activo TINYINT NOT NULL DEFAULT 1)'
        );
        $this->database->query(
            'CREATE TABLE equipos ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, '
            . 'tipo_equipo_id INTEGER NOT NULL, codigo VARCHAR(50) NOT NULL, patente VARCHAR(20) NULL, '
            . "km_actual BIGINT NULL, estado VARCHAR(20) NOT NULL DEFAULT 'ACTIVO', deleted_at DATETIME NULL, "
            . 'UNIQUE (empresa_id, id))'
        );

        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'nombre' => 'TSA'],
            ['id' => 8, 'nombre' => 'Otra'],
        ]);
        $this->database->table('sucursales')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'codigo' => 'OB', 'nombre' => 'Oberá', 'estado' => 1],
            ['id' => 2, 'empresa_id' => 7, 'codigo' => 'PO', 'nombre' => 'Posadas', 'estado' => 1],
            ['id' => 3, 'empresa_id' => 7, 'codigo' => 'IN', 'nombre' => 'Inactiva', 'estado' => 0],
            ['id' => 9, 'empresa_id' => 8, 'codigo' => 'OT', 'nombre' => 'Otra', 'estado' => 1],
        ]);
        $this->database->table('usuarios')->insertBatch([
            ['id' => 12, 'nombre' => 'Carla Gómez'],
            ['id' => 13, 'nombre' => 'Consulta'],
        ]);
        $this->database->table('tipos_equipo')->insertBatch([
            ['id' => 1, 'nombre' => 'Tractor', 'controla_km' => 1],
            ['id' => 2, 'nombre' => 'Semirremolque', 'controla_km' => 1],
            ['id' => 3, 'nombre' => 'Máquina', 'controla_km' => 0],
        ]);

        (new CreateNeumaticosTables(Database::forge($this->database)))->up();
        NeumaticSchema::installMountings($this->database);
        NeumaticSchema::installEquipmentRelations($this->database);
        (new CreateNeumaticoArmadoEjes(Database::forge($this->database)))->up();

        $now = '2026-11-01 00:00:00';
        $this->database->table('equipos')->insertBatch([
            ['id' => 10, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 1, 'codigo' => 'M10', 'patente' => 'AB123CD', 'km_actual' => 125_000, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 11, 'empresa_id' => 7, 'sucursal_id' => 2, 'tipo_equipo_id' => 2, 'codigo' => 'S11', 'patente' => 'SEM11', 'km_actual' => null, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 12, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 2, 'codigo' => 'S12', 'patente' => 'SEM12', 'km_actual' => 50_000, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 13, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 2, 'codigo' => 'S13', 'patente' => 'SEM13', 'km_actual' => null, 'estado' => 'BAJA', 'deleted_at' => null],
            ['id' => 14, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 2, 'codigo' => 'S14', 'patente' => 'SEM14', 'km_actual' => null, 'estado' => 'ACTIVO', 'deleted_at' => $now],
            ['id' => 15, 'empresa_id' => 7, 'sucursal_id' => 3, 'tipo_equipo_id' => 2, 'codigo' => 'S15', 'patente' => 'SEM15', 'km_actual' => null, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 16, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 2, 'codigo' => 'S16', 'patente' => 'SEM16', 'km_actual' => null, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 20, 'empresa_id' => 8, 'sucursal_id' => 9, 'tipo_equipo_id' => 1, 'codigo' => 'M20', 'patente' => 'XX999XX', 'km_actual' => 10_000, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 21, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 3, 'codigo' => 'MAQ1', 'patente' => 'MAQ1', 'km_actual' => null, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 30, 'empresa_id' => 7, 'sucursal_id' => 2, 'tipo_equipo_id' => 1, 'codigo' => 'M30', 'patente' => 'TR30', 'km_actual' => 80_000, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 31, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 1, 'codigo' => 'M31', 'patente' => 'BAJA31', 'km_actual' => null, 'estado' => 'BAJA', 'deleted_at' => null],
            ['id' => 32, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 1, 'codigo' => 'M32', 'patente' => 'DEL32', 'km_actual' => null, 'estado' => 'ACTIVO', 'deleted_at' => $now],
        ]);

        $this->database->table('equipo_relaciones')->insertBatch([
            $this->relation(1, 10, 11, null),
            $this->relation(2, 12, 10, null),
            $this->relation(3, 10, 13, null),
            $this->relation(4, 10, 14, null),
            $this->relation(5, 10, 15, null),
            $this->relation(6, 10, 21, null),
            $this->relation(7, 10, 16, '2026-12-01 00:00:00'),
        ]);

        $this->database->table('neumaticos')->insertBatch([
            $this->tireRow(100, 7, 1, 'TSA 100', 'NUEVA'),
            $this->tireRow(101, 7, 1, 'TSA 101', 'MEDIO_USO'),
            $this->tireRow(102, 7, 1, 'TSA 102', 'REPARADO'),
            $this->tireRow(103, 7, 1, 'TSA 103', 'EN_REPARACION'),
            $this->tireRow(104, 7, 2, 'TSA 104', 'NUEVA'),
            $this->tireRow(105, 7, 1, 'TSA 105', 'VENDIDA'),
            $this->tireRow(106, 7, 1, 'TSA 106', 'NUEVA'),
            $this->tireRow(107, 7, 1, 'TSA 107', 'MEDIO_USO'),
            $this->tireRow(108, 7, 3, 'TSA 108', 'NUEVA'),
            $this->tireRow(109, 7, 1, 'TSA 109', 'RECAPADA'),
            $this->tireRow(110, 7, 1, 'TSA 110', 'VULCANIZADA'),
            $this->tireRow(200, 8, 9, 'AJENO 200', 'NUEVA'),
        ]);

        $this->database->table('neumatico_colocaciones')->insertBatch([
            [
                'empresa_id' => 7, 'neumatico_id' => 100, 'equipo_id' => 10, 'lugar' => '2', 'lado' => 'D',
                'posicion' => 'I', 'boton' => null, 'fecha_colocacion' => '2026-10-01 08:00:00',
                'km_colocacion' => 100_000, 'fecha_extraccion' => '2026-11-30 08:00:00',
                'km_extraccion' => 110_000, 'activa' => null, 'created_by' => 12,
            ],
            [
                'empresa_id' => 7, 'neumatico_id' => 106, 'equipo_id' => 10, 'lugar' => '1', 'lado' => 'I',
                'posicion' => 'S', 'boton' => null, 'fecha_colocacion' => '2026-12-01 08:00:00',
                'km_colocacion' => 120_000, 'fecha_extraccion' => null, 'km_extraccion' => null,
                'activa' => 1, 'created_by' => 12,
            ],
            [
                'empresa_id' => 7, 'neumatico_id' => 107, 'equipo_id' => 10, 'lugar' => '4', 'lado' => 'I',
                'posicion' => 'E', 'boton' => null, 'fecha_colocacion' => '2026-12-02 08:00:00',
                'km_colocacion' => 121_000, 'fecha_extraccion' => null, 'km_extraccion' => null,
                'activa' => 1, 'created_by' => 12,
            ],
        ]);

        $this->database->table('depositos')->insert([
            'id' => 4, 'empresa_id' => 7, 'sucursal_id' => 1, 'nombre' => 'Central', 'ubicacion' => null, 'activo' => 1,
        ]);
        $this->database->table('deposito_stock')->insert([
            'empresa_id' => 7, 'deposito_id' => 4, 'neumatico_id' => 100, 'cantidad' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testTheAxleConfigurationMigrationCreatesItsTableWithTheRealColumnsAndConstraints(): void
    {
        self::assertTrue($this->database->tableExists('neumatico_armado_ejes', false));
        $fields = $this->database->getFieldNames('neumatico_armado_ejes');
        foreach (['id', 'empresa_id', 'equipo_id', 'eje', 'tipo', 'created_at', 'created_by', 'updated_at', 'updated_by'] as $field) {
            self::assertContains($field, $fields);
        }

        $this->database->table('neumatico_armado_ejes')->insert([
            'empresa_id' => 7, 'equipo_id' => 11, 'eje' => 1, 'tipo' => 'SIMPLE', 'created_by' => 12,
        ]);

        $this->expectException(Throwable::class);
        $this->database->table('neumatico_armado_ejes')->insert([
            'empresa_id' => 7, 'equipo_id' => 11, 'eje' => 1, 'tipo' => 'DOBLE', 'created_by' => 12,
        ]);
    }

    public function testTheAxleConfigurationMigrationRejectsAForeignEquipment(): void
    {
        $this->expectException(Throwable::class);

        $this->database->table('neumatico_armado_ejes')->insert([
            'empresa_id' => 7, 'equipo_id' => 999, 'eje' => 1, 'tipo' => 'SIMPLE', 'created_by' => 12,
        ]);
    }

    public function testTheAxleConfigurationMigrationRollsBackAndCanBeReapplied(): void
    {
        $migration = new CreateNeumaticoArmadoEjes(Database::forge($this->database));
        $migration->down();

        self::assertFalse($this->database->tableExists('neumatico_armado_ejes', false));
        self::assertTrue($this->database->tableExists('neumaticos', false));

        $migration->up();
        self::assertTrue($this->database->tableExists('neumatico_armado_ejes', false));
    }

    public function testTheAssemblyCatalogResolvesBothRelationDirectionsActiveUnitsAndBranchScope(): void
    {
        $catalog = new CodeIgniterEquipmentFleetLookup($this->database);

        $tractors = $catalog->activeTractors(7, null);
        self::assertSame([10, 30], array_column($tractors, 'id'));
        self::assertSame('AB123CD · M10', $tractors[0]['label']);
        self::assertSame(125_000, $tractors[0]['kmActual']);
        self::assertTrue($tractors[0]['controlsKm']);
        self::assertSame(80_000, $tractors[1]['kmActual']);
        self::assertSame([10], array_column($catalog->activeTractors(7, [1]), 'id'));
        self::assertSame([], $catalog->activeTractors(7, []));

        $trailers = $catalog->activeTrailersByTractor(7, [10], null);
        $ids = array_column($trailers[10], 'id');
        sort($ids);
        self::assertSame([11, 12, 15], $ids, 'incluye relación directa e inversa; excluye baja, borrado, finalizada y máquina');
        $byId = [];
        foreach ($trailers[10] as $item) {
            $byId[$item['id']] = $item;
        }
        self::assertSame('SEM11 · S11', $byId[11]['label']);
        self::assertSame(2, $byId[11]['branchId']);
        self::assertNull($byId[11]['kmActual']);
        self::assertSame(50_000, $byId[12]['kmActual']);
        self::assertSame(3, $byId[15]['branchId']);

        $scopedTwo = $catalog->activeTrailersByTractor(7, [10], [1, 2]);
        $idsTwo = array_column($scopedTwo[10], 'id');
        sort($idsTwo);
        self::assertSame([11, 12], $idsTwo);
        $scopedOne = $catalog->activeTrailersByTractor(7, [10], [1]);
        self::assertSame([12], array_column($scopedOne[10], 'id'));
        self::assertSame([], $catalog->activeTrailersByTractor(7, [], null));

        $tractor = $catalog->assemblyEquipmentById(7, 10, null);
        self::assertSame(true, $tractor['tractor']);
        self::assertSame(false, $tractor['trailer']);
        self::assertSame(125_000, $tractor['kmActual']);
        self::assertTrue($tractor['controlsKm']);

        $trailer = $catalog->assemblyEquipmentById(7, 11, null);
        self::assertSame(false, $trailer['tractor']);
        self::assertSame(true, $trailer['trailer']);
        self::assertNull($trailer['kmActual']);

        $machine = $catalog->assemblyEquipmentById(7, 21, null);
        self::assertFalse($machine['tractor']);
        self::assertFalse($machine['trailer']);
        self::assertFalse($machine['controlsKm']);

        self::assertNull($catalog->assemblyEquipmentById(7, 13, null), 'baja');
        self::assertNull($catalog->assemblyEquipmentById(7, 14, null), 'borrado');
        self::assertNull($catalog->assemblyEquipmentById(7, 20, null), 'otra empresa');
        self::assertNull($catalog->assemblyEquipmentById(7, 11, [1]), 'fuera de sucursal');
        self::assertNotNull($catalog->assemblyEquipmentById(8, 20, null));
    }

    public function testTheAssemblyReadModelReadsActivePlacementsAndAvailableTiresWithRealTypes(): void
    {
        $read = new CodeIgniterNeumaticAssemblyReadModel($this->database);

        $placements = $read->activePlacements(7, [10]);
        self::assertCount(2, $placements[10], 'ignora la colocación inactiva');
        self::assertSame('TSA 106', $placements[10][0]['number']);
        self::assertSame('NUEVA', $placements[10][0]['status']);
        self::assertSame(1, $placements[10][0]['axle']);
        self::assertSame('I', $placements[10][0]['side']);
        self::assertSame('S', $placements[10][0]['slot']);
        self::assertSame('TSA 107', $placements[10][1]['number']);
        self::assertSame(4, $placements[10][1]['axle']);
        self::assertSame([], $read->activePlacements(7, []));
        self::assertSame([], $read->activePlacements(8, [10]));

        $all = array_column($read->available(7, null), 'number');
        self::assertSame(['TSA 100', 'TSA 101', 'TSA 102', 'TSA 104', 'TSA 108', 'TSA 109', 'TSA 110'], $all);
        self::assertSame(['TSA 100', 'TSA 101', 'TSA 102', 'TSA 109', 'TSA 110'], array_column($read->available(7, [1]), 'number'));
        self::assertSame([], $read->available(7, []));
        self::assertSame(['AJENO 200'], array_column($read->available(8, null), 'number'));

        $branchOne = $read->available(7, [1]);
        self::assertSame('NUEVA', $branchOne[0]['status']);
        self::assertSame('Oberá', $branchOne[0]['branchName']);
        self::assertSame('MEDIO_USO', $branchOne[1]['status']);
        self::assertSame('RECAPADA', $branchOne[3]['status']);
        self::assertSame('VULCANIZADA', $branchOne[4]['status']);
    }

    public function testGetNeumaticAssemblyBuildsConfiguredUnitsPositionsAndAvailableTires(): void
    {
        $operator = $this->operatorScoped();
        $this->save()->execute($operator, 10, NeumaticAxleLayout::fromAxles([
            1 => 'SIMPLE', 2 => 'DOBLE', 3 => 'DOBLE', 4 => 'DOBLE',
        ]));
        $this->save()->execute($operator, 11, NeumaticAxleLayout::fromAxles([1 => 'DOBLE', 2 => 'SIMPLE']));

        $this->database->table('neumaticos')->insert($this->tireRow(111, 7, 1, 'TSA 111', 'NUEVA'));
        $this->database->table('neumatico_colocaciones')->insert([
            'empresa_id' => 7, 'neumatico_id' => 111, 'equipo_id' => 10, 'lugar' => '5', 'lado' => 'I',
            'posicion' => 'E', 'boton' => null, 'fecha_colocacion' => '2026-12-03 08:00:00',
            'km_colocacion' => 122_000, 'fecha_extraccion' => null, 'km_extraccion' => null,
            'activa' => 1, 'created_by' => 12,
        ]);

        $viewer = new ActorContext(13, 7, false, false, [], ['neumaticos.ver'], [1, 2]);
        $result = $this->getAssembly()->execute($viewer, 10);

        self::assertFalse($result['canOperate']);
        self::assertSame([10, 30], array_column($result['camiones'], 'id'));
        self::assertSame([10, 11, 12], array_column($result['unidades'], 'id'));

        $truck = $result['unidades'][0];
        self::assertTrue($truck['configured']);
        self::assertSame([1 => 'SIMPLE', 2 => 'DOBLE', 3 => 'DOBLE', 4 => 'DOBLE'], $truck['layout']);
        self::assertSame('Oberá', $truck['branchName']);
        self::assertSame(125_000, $truck['kmActual']);
        self::assertTrue($truck['controlsKm']);
        self::assertCount(15, $truck['positions'], '14 posiciones de 4 ejes + 1 ocupante fuera');

        $inside = $this->position($truck['positions'], 4, 'I', 'E');
        self::assertTrue($inside['withinLayout']);
        self::assertTrue($inside['occupied']);
        self::assertSame('TSA 107', $inside['tire']['number']);
        self::assertSame('1/2 uso', $inside['tire']['statusLabel']);

        $outside = $this->position($truck['positions'], 5, 'I', 'E');
        self::assertFalse($outside['withinLayout']);
        self::assertTrue($outside['outsideLayout']);
        self::assertSame('Eje 5 · izquierdo · exterior', $outside['label']);
        self::assertSame('TSA 111', $outside['tire']['number']);

        $semi = $result['unidades'][1];
        self::assertTrue($semi['isTrailer']);
        self::assertTrue($semi['configured']);
        self::assertSame([1 => 'DOBLE', 2 => 'SIMPLE'], $semi['layout']);
        self::assertSame('SEM11 · S11', $semi['label']);
        self::assertSame('Posadas', $semi['branchName']);
        self::assertNull($semi['kmActual']);
        self::assertCount(6, $semi['positions'], 'eje 1 doble (4) + eje 2 simple (2)');

        $suggestedSemi = $result['unidades'][2];
        self::assertTrue($suggestedSemi['isTrailer']);
        self::assertFalse($suggestedSemi['configured']);
        self::assertSame([1 => 'DOBLE', 2 => 'DOBLE', 3 => 'DOBLE'], $suggestedSemi['layout']);
        self::assertSame(50_000, $suggestedSemi['kmActual']);

        self::assertSame(['TSA 100', 'TSA 101', 'TSA 102', 'TSA 104', 'TSA 109', 'TSA 110'], array_column($result['disponibles'], 'number'));
        self::assertSame('Nueva', $result['disponibles'][0]['statusLabel']);
        self::assertSame('Oberá', $result['disponibles'][0]['branchName']);
        self::assertSame('Posadas', $result['disponibles'][3]['branchName']);
    }

    public function testGetNeumaticAssemblyRejectsAForeignTruck(): void
    {
        $viewer = new ActorContext(13, 7, false, false, [], ['neumaticos.ver'], [1, 2]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El camión no existe, no está activo o no está autorizado.');

        $this->getAssembly()->execute($viewer, 20);
    }

    public function testSavePersistsReplacesAndPreservesConfigurationsWhenAPlacementWouldFallOutside(): void
    {
        $operator = $this->operatorScoped();
        $save = $this->save();

        $result = $save->execute($operator, 11, NeumaticAxleLayout::fromAxles([1 => 'DOBLE', 2 => 'SIMPLE']));
        self::assertSame(['equipment' => 'SEM11 · S11', 'axleCount' => 2], $result);
        $rows = $this->database->table('neumatico_armado_ejes')
            ->where('empresa_id', 7)->where('equipo_id', 11)->orderBy('eje')->get()->getResultArray();
        self::assertSame(['DOBLE', 'SIMPLE'], array_column($rows, 'tipo'));
        self::assertSame([12, 12], array_map('intval', array_column($rows, 'created_by')));
        self::assertSame([12, 12], array_map('intval', array_column($rows, 'updated_by')));
        self::assertNotNull($rows[0]['created_at']);
        self::assertNotNull($rows[0]['updated_at']);

        $save->execute($operator, 11, NeumaticAxleLayout::fromAxles([1 => 'SIMPLE']));
        $rows = $this->database->table('neumatico_armado_ejes')
            ->where('empresa_id', 7)->where('equipo_id', 11)->get()->getResultArray();
        self::assertCount(1, $rows);
        self::assertSame('SIMPLE', $rows[0]['tipo']);
        self::assertSame([1 => 'SIMPLE'], (new CodeIgniterNeumaticAxleConfigurationRepository($this->database))
            ->forEquipment(7, 11)?->axles());

        $compatible = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE', 3 => 'DOBLE', 4 => 'DOBLE']);
        $save->execute($operator, 10, $compatible);
        self::assertCount(4, $this->database->table('neumatico_armado_ejes')->where('empresa_id', 7)->where('equipo_id', 10)->get()->getResultArray());

        try {
            $save->execute($operator, 10, NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE', 3 => 'DOBLE']));
            self::fail('Aceptó una configuración que dejaba fuera el neumático del eje 4.');
        } catch (DomainException $exception) {
            self::assertSame(
                'No se puede guardar: el neumático TSA 107 está en Eje 4 · izquierdo · exterior y quedaría fuera de la configuración.',
                $exception->getMessage(),
            );
        }

        $unchanged = (new CodeIgniterNeumaticAxleConfigurationRepository($this->database))->forEquipment(7, 10);
        self::assertSame($compatible->axles(), $unchanged?->axles());
        self::assertSame(2, $this->database->table('neumatico_colocaciones')->where('equipo_id', 10)->where('activa', 1)->countAllResults());

        try {
            $save->execute($operator, 21, NeumaticAxleLayout::suggested(false));
            self::fail('Aceptó configurar una máquina.');
        } catch (DomainException $exception) {
            self::assertSame('Solo se pueden configurar los ejes de un camión o un semirremolque.', $exception->getMessage());
        }

        $branchOne = new ActorContext(12, 7, false, false, [], ['neumaticos.operar'], [1]);
        try {
            $save->execute($branchOne, 11, NeumaticAxleLayout::suggested(true));
            self::fail('Aceptó configurar un semi fuera de la sucursal del actor.');
        } catch (DomainException $exception) {
            self::assertSame('El equipo no existe, no está activo o no está autorizado.', $exception->getMessage());
        }

        $viewer = new ActorContext(13, 7, false, false, [], ['neumaticos.ver'], [1, 2]);
        try {
            $save->execute($viewer, 10, NeumaticAxleLayout::suggested(false));
            self::fail('Aceptó configurar sin permiso de operación.');
        } catch (DomainException $exception) {
            self::assertSame('No tenés permiso para configurar los ejes del armado.', $exception->getMessage());
        }
    }

    public function testAssignOnSemiAndTractorPersistsMountingReadingBranchAndDepositWithRealAdapters(): void
    {
        $operator = $this->operatorScoped();
        $this->save()->execute($operator, 11, NeumaticAxleLayout::fromAxles([1 => 'SIMPLE']));
        $assign = $this->assign();

        $semiResult = $assign->execute($operator, 10, 11, 100, 1, 'I', 'S', 130_500);

        self::assertSame('SEM11 · S11', $semiResult['equipment']);
        self::assertSame('Eje 1 · izquierdo · simple', $semiResult['position']);
        self::assertTrue($semiResult['movedToBranch']);
        self::assertSame(1, $semiResult['depositExits']);
        self::assertSame(2, (int) $this->database->table('neumaticos')->where('id', 100)->get()->getRowArray()['sucursal_id']);

        $placements = $this->database->table('neumatico_colocaciones')
            ->where('empresa_id', 7)->where('neumatico_id', 100)->orderBy('id')->get()->getResultArray();
        self::assertCount(2, $placements, 'conserva el historial inactivo y agrega la colocación activa');
        self::assertNull($placements[0]['activa']);
        self::assertSame(1, (int) $placements[1]['activa']);
        self::assertSame(11, (int) $placements[1]['equipo_id']);
        self::assertSame('1', (string) $placements[1]['lugar']);
        self::assertSame('I', $placements[1]['lado']);
        self::assertSame('S', $placements[1]['posicion']);
        self::assertSame(130_500, (int) $placements[1]['km_colocacion']);
        self::assertSame('2026-12-21 10:00:00', $placements[1]['fecha_colocacion']);

        self::assertSame(0, (int) $this->database->table('deposito_stock')->where(['deposito_id' => 4, 'neumatico_id' => 100])->get()->getRowArray()['cantidad']);
        $movement = $this->database->table('deposito_movimientos')->where('neumatico_id', 100)->get()->getRowArray();
        self::assertSame('SALIDA', $movement['tipo']);
        self::assertSame(1, (int) $movement['cantidad']);
        self::assertSame('2026-12-21 10:00:00', $movement['fecha']);
        self::assertSame('COLOCACION', $movement['numero_planilla']);
        self::assertSame('Salida automática por colocación en SEM11 · S11', $movement['observaciones']);
        self::assertSame(12, (int) $movement['usuario_id']);
        self::assertCount(1, $this->readings);
        self::assertSame([
            'equipment' => 11, 'at' => '2026-12-21 10:00:00', 'km' => 130_500,
            'reference' => 'Neumático TSA 100 colocado: Eje 1 · izquierdo · simple', 'user' => 12,
        ], $this->readings[0]);

        $tractorResult = $assign->execute($operator, 10, 10, 104, 1, 'D', 'S', 126_000);

        self::assertSame('AB123CD · M10', $tractorResult['equipment']);
        self::assertSame('Eje 1 · derecho · simple', $tractorResult['position']);
        self::assertTrue($tractorResult['movedToBranch']);
        self::assertSame(0, $tractorResult['depositExits']);
        self::assertSame(1, (int) $this->database->table('neumaticos')->where('id', 104)->get()->getRowArray()['sucursal_id']);
        $tractorPlacement = $this->database->table('neumatico_colocaciones')
            ->where(['neumatico_id' => 104, 'activa' => 1])->get()->getRowArray();
        self::assertSame(10, (int) $tractorPlacement['equipo_id']);
        self::assertSame('D', $tractorPlacement['lado']);
        self::assertSame('S', $tractorPlacement['posicion']);
        self::assertSame(126_000, (int) $tractorPlacement['km_colocacion']);
        self::assertSame(10, $this->readings[1]['equipment']);
        self::assertSame('Neumático TSA 104 colocado: Eje 1 · derecho · simple', $this->readings[1]['reference']);

        try {
            $assign->execute($operator, 10, 10, 101, 1, 'I', 'E', 127_000);
            self::fail('Aceptó una posición fuera de la configuración del tractor.');
        } catch (DomainException $exception) {
            self::assertSame('La posición no pertenece a la configuración de ejes del equipo.', $exception->getMessage());
        }
        self::assertSame(4, $this->database->table('neumatico_colocaciones')->where('activa', 1)->countAllResults());
        self::assertNull($this->database->table('neumatico_colocaciones')->where('neumatico_id', 101)->get()->getRowArray());
        self::assertCount(2, $this->readings);

        $viewer = new ActorContext(13, 7, false, false, [], ['neumaticos.ver'], [1, 2]);
        $assembly = $this->getAssembly()->execute($viewer, 10);
        $available = array_column($assembly['disponibles'], 'number');
        self::assertNotContains('TSA 100', $available);
        self::assertNotContains('TSA 104', $available);
        $semi = $assembly['unidades'][1];
        $occupied = $this->position($semi['positions'], 1, 'I', 'S');
        self::assertTrue($occupied['occupied']);
        self::assertSame('TSA 100', $occupied['tire']['number']);
    }

    public function testSemiWithoutKmControlPlacesOnTheSemiAndRecordsTheReadingOnTheTractor(): void
    {
        // Como en staging: el tipo Semirremolque no controla km y el tractor sí.
        $this->database->table('tipos_equipo')->where('id', 2)->update(['controla_km' => 0]);
        $operator = $this->operatorScoped();

        $result = $this->assign()->execute($operator, 10, 11, 101, 1, 'I', 'E', 126_000);

        self::assertSame('SEM11 · S11', $result['equipment']);
        self::assertSame('Eje 1 · izquierdo · exterior', $result['position']);

        $placement = $this->database->table('neumatico_colocaciones')
            ->where(['empresa_id' => 7, 'neumatico_id' => 101, 'activa' => 1])->get()->getRowArray();
        self::assertSame(11, (int) $placement['equipo_id'], 'la colocación queda en el semi');
        self::assertSame(126_000, (int) $placement['km_colocacion']);

        self::assertCount(1, $this->readings);
        self::assertSame(10, $this->readings[0]['equipment'], 'la lectura se registra en el camión');
        self::assertSame(126_000, $this->readings[0]['km']);
        self::assertSame(
            'Neumático TSA 101 colocado: Eje 1 · izquierdo · exterior',
            $this->readings[0]['reference'],
        );

        $viewer = new ActorContext(13, 7, false, false, [], ['neumaticos.ver'], [1, 2]);
        $assembly = $this->getAssembly()->execute($viewer, 10);
        $byId = [];
        foreach ($assembly['unidades'] as $unit) {
            $byId[(int) $unit['id']] = $unit;
        }

        self::assertTrue($byId[10]['canRegisterReading']);
        self::assertFalse($byId[10]['readingFromTractor']);
        self::assertSame(125_000, $byId[10]['readingKm']);

        self::assertFalse($byId[11]['controlsKm']);
        self::assertTrue($byId[11]['canRegisterReading']);
        self::assertTrue($byId[11]['readingFromTractor']);
        self::assertSame(125_000, $byId[11]['readingKm'], 'el km de lectura del semi es el actual del camión');
        self::assertNull($byId[11]['kmActual']);
    }

    public function recordReading(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
    {
        $this->readings[] = [
            'equipment' => $equipmentId,
            'at' => $at->format('Y-m-d H:i:s'),
            'km' => $kilometers,
            'reference' => $reference,
            'user' => $actor->userId(),
        ];
    }

    /** @return array<string, mixed> */
    private function relation(int $id, int $principal, int $related, ?string $until): array
    {
        return [
            'id' => $id,
            'empresa_id' => 7,
            'equipo_principal_id' => $principal,
            'equipo_relacionado_id' => $related,
            'tipo_relacion' => EquipmentRelation::TRACTOR_TRAILER,
            'desde' => '2026-11-01 00:00:00',
            'hasta' => $until,
            'usuario_id' => 12,
            'finalizado_por' => null,
            'observaciones' => null,
            'observaciones_fin' => null,
            'created_at' => '2026-11-01 00:00:00',
            'updated_at' => '2026-11-01 00:00:00',
        ];
    }

    /** @return array<string, mixed> */
    private function tireRow(int $id, int $companyId, int $branchId, string $number, string $status): array
    {
        return [
            'id' => $id,
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'numero' => $number,
            'estado' => $status,
            'created_at' => '2026-11-01 00:00:00',
            'created_by' => 12,
        ];
    }

    /** @param list<array<string, mixed>> $positions @return array<string, mixed> */
    private function position(array $positions, int $axle, string $side, string $slot): array
    {
        foreach ($positions as $position) {
            if ($position['eje'] === $axle && $position['lado'] === $side && $position['lugar'] === $slot) {
                return $position;
            }
        }

        self::fail(sprintf('No estaba la posición %d %s %s.', $axle, $side, $slot));
    }

    private function getAssembly(): GetNeumaticAssembly
    {
        $read = new CodeIgniterNeumaticAssemblyReadModel($this->database);

        return new GetNeumaticAssembly(
            $read,
            new CodeIgniterNeumaticAxleConfigurationRepository($this->database),
            new CodeIgniterEquipmentFleetLookup($this->database),
            new CodeIgniterNeumaticBranchScope($this->database),
        );
    }

    private function save(): SaveNeumaticAxleConfiguration
    {
        $catalog = new CodeIgniterEquipmentFleetLookup($this->database);

        return new SaveNeumaticAxleConfiguration(
            $catalog,
            new CodeIgniterNeumaticAssemblyReadModel($this->database),
            new CodeIgniterNeumaticAxleConfigurationRepository($this->database),
            new CodeIgniterNeumaticsUnitOfWork($this->database),
        );
    }

    private function assign(): AssignNeumaticOnTruck
    {
        $catalog = new CodeIgniterEquipmentFleetLookup($this->database);
        $clock = new class implements NeumaticClock {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-21 10:00:00');
            }
        };
        $recorder = new class ($this) implements NeumaticReadingRecorder {
            public function __construct(private readonly NeumaticAssemblyPersistenceTest $test)
            {
            }

            public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
            {
                $this->test->recordReading($actor, $equipmentId, $at, $kilometers, $reference);
            }
        };
        $mount = new MountNeumatic(
            new CodeIgniterNeumaticRepository($this->database),
            new CodeIgniterNeumaticDepositRepository($this->database),
            $catalog,
            $recorder,
            new CodeIgniterNeumaticsUnitOfWork($this->database),
            $clock,
        );

        return new AssignNeumaticOnTruck(
            $catalog,
            new CodeIgniterNeumaticAxleConfigurationRepository($this->database),
            $mount,
        );
    }

    private function operatorScoped(): ActorContext
    {
        return new ActorContext(12, 7, false, false, [], ['neumaticos.operar'], [1, 2]);
    }
}
