<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;
use CodeIgniter\Database\BaseConnection;

/**
 * Adaptador de Facturación para `EstadoFacturacionDeViaje`.
 *
 * Lee solo las tablas de Facturación: el vínculo ya guarda `viaje_id`, así
 * que contar autorizados y pendientes por viaje no necesita tocar las tablas
 * de Viajes. El estado agregado del viaje lo decide Viajes.
 */
final class CodeIgniterEstadoFacturacionDeViaje implements EstadoFacturacionDeViaje
{
    private const AUTORIZADO = 'AUTORIZADO';
    private const PENDIENTE = 'PENDIENTE';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ComprobanteViajeRepository $vinculos,
    ) {
    }

    public function porTramos(int $companyId, array $tramoIds): array
    {
        return $this->vinculos->estadoPorTramos($companyId, $tramoIds);
    }

    public function resumenPorViajes(int $companyId, array $viajeIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $viajeIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($companyId <= 0 || $ids === []) {
            return [];
        }

        // Antes de la migración de H3c no hay vínculos: el viaje se muestra
        // sin estado de facturación en vez de romper el listado.
        if (! $this->db->tableExists('comprobantes_venta_viajes')) {
            return [];
        }

        $rows = $this->db->table('comprobantes_venta_viajes cv')
            ->select('cv.viaje_id, c.estado, COUNT(*) AS cantidad')
            ->join('comprobantes_venta c', 'c.id = cv.comprobante_id AND c.empresa_id = cv.empresa_id', 'inner')
            ->where('cv.empresa_id', $companyId)
            ->whereIn('cv.viaje_id', $ids)
            ->groupBy(['cv.viaje_id', 'c.estado'])
            ->get()
            ->getResultArray();

        $resumen = [];
        foreach ($rows as $row) {
            $viajeId = (int) $row['viaje_id'];
            $resumen[$viajeId] ??= ['autorizados' => 0, 'pendientes' => 0];
            $cantidad = (int) $row['cantidad'];
            if ((string) $row['estado'] === self::AUTORIZADO) {
                $resumen[$viajeId]['autorizados'] += $cantidad;
            } elseif ((string) $row['estado'] === self::PENDIENTE) {
                $resumen[$viajeId]['pendientes'] += $cantidad;
            }
        }

        return $resumen;
    }
}
