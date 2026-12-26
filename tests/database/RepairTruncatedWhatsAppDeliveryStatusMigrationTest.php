<?php

declare(strict_types=1);

use App\Database\Migrations\RepairTruncatedWhatsAppDeliveryStatus;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Reparación de datos truncados de estado WhatsApp en SQLite.
 *
 * La migración debe ampliar primero la columna y después corregir el valor,
 * sin tocar updated_at ni ninguna otra columna, de forma idempotente.
 */
final class RepairTruncatedWhatsAppDeliveryStatusMigrationTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La regresión de la migración requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query(
            'CREATE TABLE notificacion_whatsapp_entregas ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . "estado VARCHAR(20) NOT NULL DEFAULT 'PENDIENTE', "
            . 'telefono VARCHAR(20) NULL, '
            . 'created_at TEXT NOT NULL, '
            . 'updated_at TEXT NULL)',
        );
        require_once APPPATH . 'Database/Migrations/2026-12-26-100000_RepairTruncatedWhatsAppDeliveryStatus.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpWidensColumnAndRepairsOnlyTruncatedStateWithoutTouchingOtherColumns(): void
    {
        $this->database->table('notificacion_whatsapp_entregas')->insertBatch([
            [
                'id' => 1, 'estado' => 'PENDIENTE_CONFIRMACI', 'telefono' => '+5491100000001',
                'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:05:00',
            ],
            [
                'id' => 2, 'estado' => 'ACEPTADA', 'telefono' => '+5491100000002',
                'created_at' => '2026-10-01 11:00:00', 'updated_at' => '2026-10-01 11:05:00',
            ],
            [
                'id' => 3, 'estado' => 'FALLIDA', 'telefono' => null,
                'created_at' => '2026-10-01 12:00:00', 'updated_at' => null,
            ],
        ]);

        $beforeRepaired = $this->database->table('notificacion_whatsapp_entregas')->where('id', 1)->get()->getRowArray();
        $beforeOther = $this->database->table('notificacion_whatsapp_entregas')->whereIn('id', [2, 3])->orderBy('id')->get()->getResultArray();

        $migration = new RepairTruncatedWhatsAppDeliveryStatus(Database::forge($this->database));
        $migration->up();
        $migration->up();

        $afterRepaired = $this->database->table('notificacion_whatsapp_entregas')->where('id', 1)->get()->getRowArray();
        $afterOther = $this->database->table('notificacion_whatsapp_entregas')->whereIn('id', [2, 3])->orderBy('id')->get()->getResultArray();

        self::assertSame('PENDIENTE_CONFIRMACION', $afterRepaired['estado']);
        self::assertSame($beforeRepaired['telefono'], $afterRepaired['telefono']);
        self::assertSame($beforeRepaired['created_at'], $afterRepaired['created_at']);
        self::assertSame($beforeRepaired['updated_at'], $afterRepaired['updated_at']);
        self::assertSame($beforeOther, $afterOther, 'Los demás estados no cambian.');

        self::assertSame(
            0,
            $this->database->table('notificacion_whatsapp_entregas')->where('estado', 'PENDIENTE_CONFIRMACI')->countAllResults(),
        );

        $field = $this->estadoField();
        self::assertNotNull($field);
        self::assertNotSame('VARCHAR(20)', (string) $field->type, 'La columna corta fue reconstruida.');
        self::assertFalse($field->nullable);
        self::assertSame('PENDIENTE', trim((string) $field->default, "'\""));
    }

    public function testUpOnUnmigratedColumnLengthFixesDataAndKeepsDefault(): void
    {
        // La columna ya puede ser más larga que 20 en SQLite; aun así el
        // default debe seguir siendo PENDIENTE para filas nuevas.
        $this->database->table('notificacion_whatsapp_entregas')->insert([
            'id' => 1, 'estado' => 'PENDIENTE_CONFIRMACI',
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:05:00',
        ]);

        $migration = new RepairTruncatedWhatsAppDeliveryStatus(Database::forge($this->database));
        $migration->up();

        $this->database->table('notificacion_whatsapp_entregas')->insert([
            'id' => 2, 'created_at' => '2026-10-02 10:00:00',
        ]);
        $newRow = $this->database->table('notificacion_whatsapp_entregas')->where('id', 2)->get()->getRowArray();

        self::assertSame('PENDIENTE', $newRow['estado']);
    }

    public function testDownDoesNotRevertTheRepairOrShortenTheColumn(): void
    {
        $this->database->table('notificacion_whatsapp_entregas')->insert([
            'id' => 1, 'estado' => 'PENDIENTE_CONFIRMACI',
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:05:00',
        ]);

        $migration = new RepairTruncatedWhatsAppDeliveryStatus(Database::forge($this->database));
        $migration->up();
        $migration->down();

        $row = $this->database->table('notificacion_whatsapp_entregas')->where('id', 1)->get()->getRowArray();
        self::assertSame('PENDIENTE_CONFIRMACION', $row['estado']);
        self::assertSame('2026-10-01 10:05:00', $row['updated_at']);

        $field = $this->estadoField();
        self::assertNotNull($field);
        self::assertNotSame('VARCHAR(20)', (string) $field->type);
    }

    public function testUpWithoutTableDoesNothing(): void
    {
        $this->database->query('DROP TABLE notificacion_whatsapp_entregas');

        $migration = new RepairTruncatedWhatsAppDeliveryStatus(Database::forge($this->database));
        $migration->up();
        $migration->down();

        self::assertFalse($this->database->tableExists('notificacion_whatsapp_entregas'));
    }

    private function estadoField(): ?object
    {
        foreach ($this->database->getFieldData('notificacion_whatsapp_entregas') as $field) {
            if ($field->name === 'estado') {
                return $field;
            }
        }

        return null;
    }

}
