<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Repara los estados WhatsApp truncados a "PENDIENTE_CONFIRMACI" (20 chars).
 *
 * La migración histórica 2026-10-19-090000 corrigió los datos antes de ampliar
 * la columna, por lo que el valor volvió a recortarse. Esta migración garantiza
 * primero la columna en VARCHAR(30) NOT NULL con default PENDIENTE y recién
 * después reemplaza exactamente el valor truncado. No toca updated_at ni
 * ninguna otra columna, y puede ejecutarse más de una vez sin efectos.
 */
final class RepairTruncatedWhatsAppDeliveryStatus extends Migration
{
    private const TABLE = 'notificacion_whatsapp_entregas';

    private const TRUNCATED = 'PENDIENTE_CONFIRMACI';

    private const FULL = 'PENDIENTE_CONFIRMACION';

    private const REQUIRED_LENGTH = 30;

    public function up(): void
    {
        if (! $this->db->tableExists(self::TABLE)) {
            return;
        }

        $length = $this->estadoLength();
        if ($length === null || $length < self::REQUIRED_LENGTH) {
            $this->forge->modifyColumn(self::TABLE, [
                'estado' => [
                    'type' => 'VARCHAR',
                    'constraint' => self::REQUIRED_LENGTH,
                    'null' => false,
                    'default' => 'PENDIENTE',
                ],
            ]);
        }

        $this->db->table(self::TABLE)
            ->where('estado', self::TRUNCATED)
            ->update(['estado' => self::FULL]);
    }

    public function down(): void
    {
        // No se revierte: volver a recortar la columna o invertir el reemplazo
        // truncaría de nuevo el estado PENDIENTE_CONFIRMACION. Esta migración
        // corrige datos y su reversión no debe volver a corromperlos.
    }

    private function estadoLength(): ?int
    {
        foreach ($this->db->getFieldData(self::TABLE) as $field) {
            if ($field->name !== 'estado') {
                continue;
            }

            if (isset($field->max_length) && (int) $field->max_length > 0) {
                return (int) $field->max_length;
            }

            $type = (string) ($field->type ?? '');
            if (preg_match('/\((\d+)\)/', $type, $matches) === 1) {
                return (int) $matches[1];
            }

            // SQLite no conserva la longitud al reconstruir la columna: un
            // VARCHAR sin límite declarado ya no es la columna corta original.
            if (strcasecmp(trim($type), 'VARCHAR') === 0) {
                return self::REQUIRED_LENGTH;
            }

            return null;
        }

        return null;
    }
}
