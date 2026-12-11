<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * Alícuotas de IVA estándar de ARCA para cada empresa activa.
 *
 * Es idempotente: solo inserta los códigos que faltan y nunca reescribe una
 * fila existente, para no pisar los porcentajes o nombres que el administrador
 * haya personalizado. Se ejecuta a demanda:
 *
 *     php spark db:seed FacturacionReferenciasContablesSeeder
 *
 * En producción (Ferozo) no hay CLI: la carga de los catálogos tiene que
 * quedar disponible desde una pantalla antes de habilitar la emisión.
 */
final class FacturacionReferenciasContablesSeeder extends Seeder
{
    /** @var array<int, array{nombre: string, porcentaje: string}> */
    public const ALICUOTAS = [
        3 => ['nombre' => 'IVA 0%', 'porcentaje' => '0.000'],
        4 => ['nombre' => 'IVA 10,5%', 'porcentaje' => '10.500'],
        5 => ['nombre' => 'IVA 21%', 'porcentaje' => '21.000'],
        6 => ['nombre' => 'IVA 27%', 'porcentaje' => '27.000'],
        8 => ['nombre' => 'IVA 5%', 'porcentaje' => '5.000'],
        9 => ['nombre' => 'IVA 2,5%', 'porcentaje' => '2.500'],
    ];

    public function run(): void
    {
        $companies = $this->db->table('empresas')->select('id')
            ->where('estado', 1)->where('deleted_at', null)
            ->get()->getResultArray();

        foreach ($companies as $company) {
            $this->seedForCompany((int) $company['id']);
        }
    }

    /**
     * Carga las alícuotas que falten para una empresa y devuelve cuántas
     * insertó. No modifica las que ya existen.
     */
    public function seedForCompany(int $companyId): int
    {
        $inserted = 0;
        $now = date('Y-m-d H:i:s');

        foreach (self::ALICUOTAS as $codigo => $alicuota) {
            $exists = $this->db->table('facturacion_referencias_contables')
                ->where('empresa_id', $companyId)
                ->where('codigo_arca', $codigo)
                ->countAllResults();
            if ($exists) {
                continue;
            }

            $this->db->table('facturacion_referencias_contables')->insert([
                'empresa_id' => $companyId,
                'codigo_arca' => $codigo,
                'nombre' => $alicuota['nombre'],
                'porcentaje' => $alicuota['porcentaje'],
                'activo' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $inserted++;
        }

        return $inserted;
    }
}
