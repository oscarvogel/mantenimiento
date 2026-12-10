<?php

declare(strict_types=1);

use App\Infrastructure\WorkOrders\CodeIgniterCostConceptCatalog;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * El catálogo de conceptos de costo tiene que estar scopeado por empresa y sus plantillas
 * tienen que salir ordenadas: un join mal escrito devuelve una plantilla vacía y el cierre
 * vuelve a pedir los importes a mano, que es exactamente lo que se quiere evitar.
 */
final class CodeIgniterCostConceptCatalogTest extends TestCase
{
    private BaseConnection $database;
    private CodeIgniterCostConceptCatalog $catalog;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del catálogo requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        // Los importes se declaran TEXT a propósito: en MySQL un DECIMAL vuelve como
        // cadena con su escala fija, y SQLite lo devolvería como número. Con TEXT el test
        // ejercita el mismo formato que va a leer el adaptador en producción.
        $this->database->query('CREATE TABLE costos_conceptos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            empresa_id INTEGER NOT NULL,
            nombre VARCHAR(120) NOT NULL,
            categoria VARCHAR(20) NOT NULL,
            unidad VARCHAR(20) NOT NULL,
            importe_unitario TEXT NOT NULL DEFAULT 0,
            permite_editar_importe INTEGER NOT NULL DEFAULT 1,
            activo INTEGER NOT NULL DEFAULT 1,
            created_at DATETIME NULL, updated_at DATETIME NULL,
            created_by INTEGER NULL, updated_by INTEGER NULL
        )');
        $this->database->query('CREATE TABLE tipo_servicio_costos_conceptos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            empresa_id INTEGER NOT NULL,
            tipo_servicio_id INTEGER NOT NULL,
            concepto_id INTEGER NOT NULL,
            cantidad TEXT NOT NULL DEFAULT 1,
            orden INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME NULL
        )');
        $this->database->query('CREATE TABLE tipos_servicio (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            empresa_id INTEGER NULL,
            nombre VARCHAR(150) NOT NULL
        )');

        $this->catalog = new CodeIgniterCostConceptCatalog($this->database);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testListaSoloLosConceptosDeLaEmpresaYLosActivos(): void
    {
        $this->seedConcept(1, 'Mano de obra service', 'MANO_OBRA', '10000.0000', 1);
        $this->seedConcept(1, 'Filtro de aceite', 'REPUESTO', '1500.5000', 0);
        $this->seedConcept(2, 'Concepto de otra empresa', 'OTRO', '100.0000', 1);

        $active = $this->catalog->list(1, true);
        self::assertCount(1, $active);
        self::assertSame('Mano de obra service', $active[0]['nombre']);

        $all = $this->catalog->list(1, false);
        self::assertCount(2, $all);
    }

    public function testFindManyNoTraeConceptosDeOtraEmpresa(): void
    {
        $own = $this->seedConcept(1, 'Mano de obra', 'MANO_OBRA', '10000.0000', 1);
        $foreign = $this->seedConcept(2, 'Ajeno', 'OTRO', '1.0000', 1);

        $found = $this->catalog->findMany(1, [$own, $foreign]);

        self::assertArrayHasKey($own, $found);
        self::assertArrayNotHasKey($foreign, $found);
    }

    public function testNoPermiteDosConceptosConElMismoNombreEnLaEmpresa(): void
    {
        $this->catalog->create(1, 5, [
            'nombre' => 'Mano de obra',
            'categoria' => 'MANO_OBRA',
            'unidad' => 'UNIDAD',
            'importe_unitario' => '10000.0000',
            'permite_editar_importe' => true,
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Ya existe un concepto');

        $this->catalog->create(1, 5, [
            'nombre' => 'Mano de obra',
            'categoria' => 'OTRO',
            'unidad' => 'UNIDAD',
            'importe_unitario' => '1.0000',
            'permite_editar_importe' => true,
        ]);
    }

    public function testLaPlantillaSaleOrdenadaYConLosDatosDelConcepto(): void
    {
        $this->database->table('tipos_servicio')->insert(['id' => 4, 'empresa_id' => 1, 'nombre' => 'Service 10.000 km']);
        $labor = $this->seedConcept(1, 'Mano de obra', 'MANO_OBRA', '10000.0000', 1);
        $filter = $this->seedConcept(1, 'Filtro de aceite', 'REPUESTO', '1500.5000', 1);

        $this->catalog->replaceTemplate(1, 4, [
            ['concepto_id' => $labor, 'cantidad' => '1.000'],
            ['concepto_id' => $filter, 'cantidad' => '2.000'],
        ]);

        $template = $this->catalog->template(1, 4);

        self::assertCount(2, $template);
        self::assertSame($labor, $template[0]['concepto_id']);
        self::assertSame('Mano de obra', $template[0]['nombre']);
        self::assertSame('2.000', $template[1]['cantidad']);
        self::assertSame('1500.5000', $template[1]['importe_unitario']);
    }

    public function testReemplazarLaPlantillaBorraLoAnterior(): void
    {
        $this->database->table('tipos_servicio')->insert(['id' => 4, 'empresa_id' => 1, 'nombre' => 'Service']);
        $labor = $this->seedConcept(1, 'Mano de obra', 'MANO_OBRA', '10000.0000', 1);
        $filter = $this->seedConcept(1, 'Filtro', 'REPUESTO', '1500.0000', 1);

        $this->catalog->replaceTemplate(1, 4, [
            ['concepto_id' => $labor, 'cantidad' => '1.000'],
            ['concepto_id' => $filter, 'cantidad' => '1.000'],
        ]);
        $this->catalog->replaceTemplate(1, 4, [['concepto_id' => $filter, 'cantidad' => '3.000']]);

        $template = $this->catalog->template(1, 4);
        self::assertCount(1, $template);
        self::assertSame($filter, $template[0]['concepto_id']);
        self::assertSame('3.000', $template[0]['cantidad']);
    }

    public function testNoPermitePlantillaDeUnServicioDeOtraEmpresa(): void
    {
        $this->database->table('tipos_servicio')->insert(['id' => 9, 'empresa_id' => 2, 'nombre' => 'Ajeno']);
        $concept = $this->seedConcept(1, 'Mano de obra', 'MANO_OBRA', '10000.0000', 1);

        $this->expectException(DomainException::class);

        $this->catalog->replaceTemplate(1, 9, [['concepto_id' => $concept, 'cantidad' => '1.000']]);
    }

    private function seedConcept(int $companyId, string $name, string $category, string $price, int $active): int
    {
        $this->database->table('costos_conceptos')->insert([
            'empresa_id' => $companyId,
            'nombre' => $name,
            'categoria' => $category,
            'unidad' => 'UNIDAD',
            'importe_unitario' => $price,
            'permite_editar_importe' => 1,
            'activo' => $active,
        ]);

        return (int) $this->database->insertID();
    }
}
