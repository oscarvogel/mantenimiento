<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\TramoFacturable;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/**
 * Vínculo comprobante ↔ tramo sobre `comprobantes_venta_viajes`.
 *
 * - `vincular` es idempotente para el mismo comprobante: un reintento con la
 *   misma referencia no vuelve a insertar la fila. Si el tramo ya pertenece a
 *   otro comprobante, falla: el único (`empresa_id`, `tramo_id`) es la última
 *   barrera y no se silencia.
 * - `liberarPorComprobante` borra los vínculos de un comprobante que quedó
 *   rechazado o con error, para que el tramo vuelva a ser facturable. Es
 *   idempotente.
 * - `estadoPorTramos` y `porComprobante` solo leen las tablas de Facturación,
 *   siempre con `empresa_id`.
 */
final class CodeIgniterComprobanteViajeRepository implements ComprobanteViajeRepository
{
    private ?bool $tablaExiste = null;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function vincular(int $companyId, int $comprobanteId, array $tramos, string $monedaComprobante): void
    {
        if ($companyId <= 0 || $comprobanteId <= 0 || $tramos === []) {
            return;
        }

        if (! $this->hasTable()) {
            throw new RuntimeException('La tabla de vínculos de viajes no está migrada.');
        }

        $tramoIds = array_values(array_unique(array_map(
            static fn (TramoFacturable $tramo): int => $tramo->tramoId,
            $tramos,
        )));

        $existentes = [];
        if ($tramoIds !== []) {
            $rows = $this->db->table('comprobantes_venta_viajes')
                ->select('tramo_id, comprobante_id')
                ->where('empresa_id', $companyId)
                ->whereIn('tramo_id', $tramoIds)
                ->get()
                ->getResultArray();
            foreach ($rows as $row) {
                $existentes[(int) $row['tramo_id']] = (int) $row['comprobante_id'];
            }
        }

        $now = date('Y-m-d H:i:s');
        foreach ($tramos as $tramo) {
            if (isset($existentes[$tramo->tramoId])) {
                if ($existentes[$tramo->tramoId] !== $comprobanteId) {
                    throw new RuntimeException(
                        'El tramo ' . $tramo->orden . ' ya está vinculado a otro comprobante: no se factura dos veces.'
                    );
                }

                continue;
            }

            if ($tramo->clienteId === null) {
                throw new RuntimeException(
                    'El tramo ' . $tramo->orden . ' no tiene cliente: no se puede vincular a la factura.'
                );
            }

            $insertado = $this->db->table('comprobantes_venta_viajes')->insert([
                'empresa_id' => $companyId,
                'comprobante_id' => $comprobanteId,
                'viaje_id' => $tramo->viajeId,
                'tramo_id' => $tramo->tramoId,
                'cliente_id' => $tramo->clienteId,
                'importe_facturado' => $tramo->importeNeto($monedaComprobante),
                'created_at' => $now,
            ]);

            if (! $insertado) {
                throw new RuntimeException('No se pudo vincular el tramo a la factura.');
            }
        }
    }

    public function liberarPorComprobante(int $companyId, int $comprobanteId): int
    {
        if ($companyId <= 0 || $comprobanteId <= 0 || ! $this->hasTable()) {
            return 0;
        }

        $this->db->table('comprobantes_venta_viajes')
            ->where('empresa_id', $companyId)
            ->where('comprobante_id', $comprobanteId)
            ->delete();

        return (int) $this->db->affectedRows();
    }

    public function estadoPorTramos(int $companyId, array $tramoIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $tramoIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($companyId <= 0 || $ids === [] || ! $this->hasTable()) {
            return [];
        }

        $rows = $this->db->table('comprobantes_venta_viajes cv')
            ->select('cv.tramo_id, cv.comprobante_id, c.numero, c.estado, c.cae')
            ->join('comprobantes_venta c', 'c.id = cv.comprobante_id AND c.empresa_id = cv.empresa_id', 'inner')
            ->where('cv.empresa_id', $companyId)
            ->whereIn('cv.tramo_id', $ids)
            ->get()
            ->getResultArray();

        $estados = [];
        foreach ($rows as $row) {
            $numero = $row['numero'] === null ? null : (int) $row['numero'];
            $estados[(int) $row['tramo_id']] = new EstadoTramoFacturado(
                tramoId: (int) $row['tramo_id'],
                comprobanteId: (int) $row['comprobante_id'],
                numero: $numero,
                numeroVisible: $numero === null ? null : $this->numeroVisible($numero),
                estado: (string) $row['estado'],
                cae: $row['cae'] === null ? null : (string) $row['cae'],
            );
        }

        return $estados;
    }

    public function porComprobante(int $companyId, int $comprobanteId): array
    {
        if ($companyId <= 0 || $comprobanteId <= 0 || ! $this->hasTable()) {
            return [];
        }

        $rows = $this->db->table('comprobantes_venta_viajes')
            ->select('viaje_id, tramo_id, cliente_id, importe_facturado')
            ->where('empresa_id', $companyId)
            ->where('comprobante_id', $comprobanteId)
            ->orderBy('viaje_id', 'ASC')
            ->orderBy('tramo_id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => [
            'viaje_id' => (int) $row['viaje_id'],
            'tramo_id' => (int) $row['tramo_id'],
            'cliente_id' => (int) $row['cliente_id'],
            'importe_facturado' => (string) $row['importe_facturado'],
        ], $rows);
    }

    private function hasTable(): bool
    {
        return $this->tablaExiste ??= $this->db->tableExists('comprobantes_venta_viajes');
    }

    private function numeroVisible(int $numero): string
    {
        return str_pad((string) $numero, 8, '0', STR_PAD_LEFT);
    }
}
