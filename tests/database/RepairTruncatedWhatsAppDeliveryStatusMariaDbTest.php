<?php

declare(strict_types=1);

use App\Database\Migrations\RepairTruncatedWhatsAppDeliveryStatus;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * Verifica la migración de reparación sobre MariaDB real, no sobre SQLite.
 *
 * Se ejecuta sólo cuando el grupo `tests` apunta a la base descartable creada
 * por el runner; en la suite normal queda omitido. Como ALTER TABLE provoca un
 * commit implícito, las filas de prueba y la columna se restauran explícitamente.
 */
final class RepairTruncatedWhatsAppDeliveryStatusMariaDbTest extends CIUnitTestCase
{
    private const COMPANY_ID = 9191;

    private BaseConnection $database;

    protected function setUp(): void
    {
        parent::setUp();
        $config = config('Database')->tests;
        if (($config['DBDriver'] ?? '') !== 'MySQLi' || ! preg_match('/^mantenimiento_test$/', (string) ($config['database'] ?? ''))) {
            self::markTestSkipped('Requiere MariaDB descartable mantenimiento_test en fasa_189.');
        }

        $this->database = db_connect($config, false);
        $this->database->transException(true);
        $this->database->transBegin();
        require_once APPPATH . 'Database/Migrations/2026-12-26-100000_RepairTruncatedWhatsAppDeliveryStatus.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            try {
                if ($this->database->tableExists('notificacion_whatsapp_entregas')) {
                    $table = $this->database->prefixTable('notificacion_whatsapp_entregas');
                    $this->database->query("DELETE FROM {$table} WHERE clave_entrega LIKE 'qa:repair-wa:%'");
                    $this->restoreEstadoColumn();
                }
                if ($this->database->tableExists('empresas')) {
                    $this->database->table('empresas')->where('id', self::COMPANY_ID)->delete();
                }
            } finally {
                $this->database->transRollback();
                $this->database->close();
            }
        }
        parent::tearDown();
    }

    public function testWidensColumnAndRepairsTruncatedStateOnMariaDb(): void
    {
        if (! $this->database->tableExists('notificacion_whatsapp_entregas')
            || ! $this->database->tableExists('empresas')) {
            self::markTestSkipped('La base descartable no tiene el esquema migrado de notificacion_whatsapp_entregas.');
        }

        $table = $this->database->prefixTable('notificacion_whatsapp_entregas');
        $longStates = $this->database->query(
            "SELECT COUNT(*) c FROM {$table} WHERE CHAR_LENGTH(estado) > 20",
        )->getRowArray();
        if ((int) ($longStates['c'] ?? 0) > 0) {
            self::markTestSkipped('La base descartable ya tiene estados de más de 20 caracteres; no se recorta la columna.');
        }

        $this->database->query(
            "ALTER TABLE {$table} MODIFY COLUMN estado VARCHAR(20) NOT NULL DEFAULT 'PENDIENTE'",
        );

        try {
            $this->database->table('empresas')->insert([
                'id' => self::COMPANY_ID,
                'razon_social' => 'QA Repair WhatsApp',
                'estado' => 1,
            ]);
            $this->database->table('notificacion_whatsapp_entregas')->insertBatch([
                [
                    'empresa_id' => self::COMPANY_ID,
                    'tipo_evento' => 'usuario.resumen_diario',
                    'clave_entrega' => 'qa:repair-wa:truncada',
                    'external_ref' => 'mantenimiento:qa:repair-wa:truncada',
                    'telefono' => '+5491100000001',
                    'mensaje' => 'QA',
                    'estado' => 'PENDIENTE_CONFIRMACI',
                    'created_at' => '2026-10-01 10:00:00',
                    'updated_at' => '2026-10-01 10:05:00',
                ],
                [
                    'empresa_id' => self::COMPANY_ID,
                    'tipo_evento' => 'usuario.resumen_diario',
                    'clave_entrega' => 'qa:repair-wa:aceptada',
                    'external_ref' => 'mantenimiento:qa:repair-wa:aceptada',
                    'telefono' => '+5491100000002',
                    'mensaje' => 'QA',
                    'estado' => 'ACEPTADA',
                    'created_at' => '2026-10-01 11:00:00',
                    'updated_at' => '2026-10-01 11:05:00',
                ],
            ]);

            $beforeRepaired = $this->database->table('notificacion_whatsapp_entregas')
                ->where('clave_entrega', 'qa:repair-wa:truncada')->get()->getRowArray();
            $beforeOther = $this->database->table('notificacion_whatsapp_entregas')
                ->where('clave_entrega', 'qa:repair-wa:aceptada')->get()->getRowArray();

            $migration = new RepairTruncatedWhatsAppDeliveryStatus(Database::forge($this->database));
            $migration->up();
            $migration->up();

            $afterRepaired = $this->database->table('notificacion_whatsapp_entregas')
                ->where('clave_entrega', 'qa:repair-wa:truncada')->get()->getRowArray();
            $afterOther = $this->database->table('notificacion_whatsapp_entregas')
                ->where('clave_entrega', 'qa:repair-wa:aceptada')->get()->getRowArray();

            self::assertSame('PENDIENTE_CONFIRMACION', $afterRepaired['estado']);
            self::assertSame($beforeRepaired['telefono'], $afterRepaired['telefono']);
            self::assertSame($beforeRepaired['created_at'], $afterRepaired['created_at']);
            self::assertSame($beforeRepaired['updated_at'], $afterRepaired['updated_at']);
            self::assertSame($beforeOther, $afterOther, 'Los demás estados no cambian.');

            $field = null;
            foreach ($this->database->getFieldData('notificacion_whatsapp_entregas') as $candidate) {
                if ($candidate->name === 'estado') {
                    $field = $candidate;
                    break;
                }
            }
            self::assertNotNull($field);
            self::assertSame(30, (int) $field->max_length);
            self::assertFalse($field->nullable);
            self::assertSame('PENDIENTE', trim((string) $field->default, "'\""));
        } finally {
            $this->database->query("DELETE FROM {$table} WHERE clave_entrega LIKE 'qa:repair-wa:%'");
            $this->database->table('empresas')->where('id', self::COMPANY_ID)->delete();
            $this->restoreEstadoColumn();
        }
    }

    private function restoreEstadoColumn(): void
    {
        if (! $this->database->tableExists('notificacion_whatsapp_entregas')) {
            return;
        }

        $length = null;
        foreach ($this->database->getFieldData('notificacion_whatsapp_entregas') as $field) {
            if ($field->name === 'estado') {
                $length = (int) $field->max_length;
                break;
            }
        }
        if ($length !== null && $length >= 30) {
            return;
        }

        $table = $this->database->prefixTable('notificacion_whatsapp_entregas');
        $this->database->query(
            "ALTER TABLE {$table} MODIFY COLUMN estado VARCHAR(30) NOT NULL DEFAULT 'PENDIENTE'",
        );
    }
}
