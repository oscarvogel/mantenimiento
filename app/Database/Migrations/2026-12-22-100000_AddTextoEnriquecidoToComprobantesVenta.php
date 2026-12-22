<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use DomainException;

/**
 * Texto enriquecido en el detalle y observaciones del usuario.
 *
 * Amplía `comprobantes_venta_detalle.descripcion` de VARCHAR(255) a TEXT para
 * guardar el HTML básico saneado (hasta 5000 caracteres visibles) y limpia
 * las observaciones que en realidad eran el detalle de respuesta de ARCA
 * copiado por el código anterior: solo se anula `comprobantes_venta.observaciones`
 * cuando coincide exactamente con un `comprobantes_venta_estados.detalle` del
 * mismo comprobante, así que una observación real del usuario no se toca y el
 * detalle de ARCA no se pierde (sigue en el historial append-only).
 * `comprobantes_venta.observaciones` ya es TEXT NULL: no cambia de tipo.
 *
 * El `down()` no revierte la limpieza de observaciones: el detalle de ARCA
 * sigue en `comprobantes_venta_estados.detalle`.
 */
final class AddTextoEnriquecidoToComprobantesVenta extends Migration
{
    private const TABLA_DETALLE = 'comprobantes_venta_detalle';

    private const TABLA = 'comprobantes_venta';

    private const TABLA_ESTADOS = 'comprobantes_venta_estados';

    public function up(): void
    {
        $this->db->resetDataCache();

        if ($this->db->tableExists(self::TABLA_DETALLE) && $this->db->fieldExists('descripcion', self::TABLA_DETALLE)) {
            $this->forge->modifyColumn(self::TABLA_DETALLE, [
                'descripcion' => ['type' => 'TEXT', 'null' => false],
            ]);
            $this->db->resetDataCache();
        }

        if ($this->db->tableExists(self::TABLA)
            && $this->db->tableExists(self::TABLA_ESTADOS)
            && $this->db->fieldExists('observaciones', self::TABLA)
        ) {
            $venta = $this->db->prefixTable(self::TABLA);
            $estados = $this->db->prefixTable(self::TABLA_ESTADOS);
            $observaciones = $this->db->escapeIdentifiers($venta . '.observaciones');
            $id = $this->db->escapeIdentifiers($venta . '.id');

            $this->db->query(
                'UPDATE ' . $venta
                . ' SET ' . $this->db->escapeIdentifiers('observaciones') . ' = NULL'
                . ' WHERE ' . $observaciones . ' IS NOT NULL'
                . ' AND EXISTS (SELECT 1 FROM ' . $estados . ' e'
                . ' WHERE e.' . $this->db->escapeIdentifiers('comprobante_id') . ' = ' . $id
                . ' AND e.' . $this->db->escapeIdentifiers('detalle') . ' = ' . $observaciones . ')'
            );
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->tableExists(self::TABLA_DETALLE) || ! $this->db->fieldExists('descripcion', self::TABLA_DETALLE)) {
            return;
        }

        $funcionLongitud = $this->db->DBDriver === 'SQLite3' ? 'LENGTH' : 'CHAR_LENGTH';
        $fila = $this->db->query(
            'SELECT COUNT(*) AS total FROM ' . $this->db->prefixTable(self::TABLA_DETALLE)
            . ' WHERE ' . $funcionLongitud . '(' . $this->db->escapeIdentifiers('descripcion') . ') > 255'
        )->getRowArray();

        if ((int) ($fila['total'] ?? 0) > 0) {
            throw new DomainException('No se puede revertir: hay descripciones de renglón de más de 255 caracteres.');
        }

        $this->forge->modifyColumn(self::TABLA_DETALLE, [
            'descripcion' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => false],
        ]);
        $this->db->resetDataCache();
    }
}
