<?php

declare(strict_types=1);

namespace Tests\Support\Neumaticos;

use App\Database\Migrations\CreateNeumaticoColocaciones;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Instala, sobre una base SQLite de test, lo que las colocaciones necesitan:
 * una tabla `equipos` mínima (dueña: Registro de activos) con los tipos reales
 * de sus columnas, y la migración real de `neumatico_colocaciones`.
 *
 * `equipos.estado` es VARCHAR 'ACTIVO' como en la migración de equipos, no un
 * entero: un tipo divergente haría pasar en verde una consulta que en MySQL
 * no devuelve filas.
 */
final class NeumaticSchema
{
    public static function installMountings(BaseConnection $database): void
    {
        if (! $database->tableExists('tipos_equipo', false)) {
            $database->query('CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, nombre VARCHAR(100) NOT NULL, controla_km TINYINT NOT NULL DEFAULT 0)');
        }
        if (! $database->tableExists('equipos', false)) {
            $database->query('CREATE TABLE equipos ('
                . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, '
                . 'tipo_equipo_id INTEGER NOT NULL, codigo VARCHAR(50) NOT NULL, patente VARCHAR(20) NULL, '
                . 'km_actual BIGINT NULL, '
                . "estado VARCHAR(20) NOT NULL DEFAULT 'ACTIVO', deleted_at DATETIME NULL, "
                . 'UNIQUE (empresa_id, id))');
        }

        require_once APPPATH . 'Database/Migrations/2026-11-25-150000_CreateNeumaticoColocaciones.php';
        (new CreateNeumaticoColocaciones(Database::forge($database)))->up();
    }

    /**
     * Crea la relación tractor-acoplado con los tipos reales de la migración de
     * Assets (`equipo_relaciones`). La migración original usa nombres de FK
     * que SQLite rechaza, por eso el esquema de test replica sus columnas.
     */
    public static function installEquipmentRelations(BaseConnection $database): void
    {
        if ($database->tableExists('equipo_relaciones', false)) {
            return;
        }
        $database->query(
            'CREATE TABLE equipo_relaciones ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL, '
            . 'equipo_principal_id INTEGER NOT NULL, equipo_relacionado_id INTEGER NOT NULL, '
            . 'tipo_relacion VARCHAR(30) NOT NULL, desde DATETIME NOT NULL, hasta DATETIME NULL, '
            . 'usuario_id INTEGER NOT NULL, finalizado_por INTEGER NULL, '
            . 'observaciones TEXT NULL, observaciones_fin TEXT NULL, '
            . 'created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)'
        );
    }

    /**
     * Instala la configuración de ejes del armado con la migración real.
     */
    public static function installAxleConfiguration(BaseConnection $database): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-21-100000_CreateNeumaticoArmadoEjes.php';
        (new \App\Database\Migrations\CreateNeumaticoArmadoEjes(Database::forge($database)))->up();
    }
}
