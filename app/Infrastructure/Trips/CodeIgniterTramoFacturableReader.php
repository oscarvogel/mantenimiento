<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Facturacion\TramoFacturable;
use App\Domain\Facturacion\Decimal;
use App\Domain\Facturacion\DocumentoFiscal;
use App\Domain\Trips\Trip;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use Throwable;

/**
 * Adaptador de Viajes para el contrato `TramoFacturableReader`.
 *
 * Lee `viaje_operativo_tramos`, `viajes_operativos`, `clientes` y el vínculo
 * `comprobantes_venta_viajes` con su comprobante. Cada consulta lleva
 * `empresa_id`, también la de viajes y la de clientes: un id de otra empresa
 * no se resuelve.
 *
 * La decisión de negocio de qué es facturable se toma acá, sobre datos de
 * Viajes, porque es el contexto dueño del tramo; Facturación solo consume el
 * resultado. El motivo del bloqueo se devuelve ya en lenguaje humano.
 */
final class CodeIgniterTramoFacturableReader implements TramoFacturableReader
{
    /** Estado de comprobante que bloquea la reemisión del tramo. */
    private const ESTADOS_VINCULANTES = ['AUTORIZADO', 'PENDIENTE'];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function bloquearViaje(int $companyId, int $viajeId, ?array $branchIds): bool
    {
        if ($companyId <= 0 || $viajeId <= 0 || $branchIds === []) {
            return false;
        }

        $sql = 'SELECT id FROM ' . $this->db->prefixTable('viajes_operativos')
            . ' WHERE id = ? AND empresa_id = ?';
        $parametros = [$viajeId, $companyId];

        if ($branchIds !== null) {
            $marcadores = implode(', ', array_fill(0, count($branchIds), '?'));
            $sql .= ' AND sucursal_id IN (' . $marcadores . ')';
            foreach ($branchIds as $branchId) {
                $parametros[] = (int) $branchId;
            }
        }

        if ($this->db->DBDriver !== 'SQLite3') {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->db->query($sql, $parametros)->getRowArray();

        return $row !== null;
    }

    public function tramosDeViaje(int $companyId, int $viajeId, ?array $branchIds = null): array
    {
        if ($companyId <= 0 || $viajeId <= 0 || $branchIds === []) {
            return [];
        }

        $builder = $this->base($companyId)
            ->where('t.viaje_id', $viajeId);
        if ($branchIds !== null) {
            $builder->whereIn('t.sucursal_id', $branchIds);
        }

        return $this->map($builder->orderBy('t.orden', 'ASC')->get()->getResultArray());
    }

    public function porIds(int $companyId, array $tramoIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $tramoIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($companyId <= 0 || $ids === []) {
            return [];
        }

        // La ficha de la factura es histórica: un tramo anulado después de
        // facturarse conserva su descripción en el comprobante.
        return $this->map($this->base($companyId, true)->whereIn('t.id', $ids)->get()->getResultArray());
    }

    private function base(int $companyId, bool $incluirAnulados = false)
    {
        $hasVinculos = $this->db->tableExists('comprobantes_venta_viajes');

        $builder = $this->db->table('viaje_operativo_tramos t')
            ->select('t.id AS tramo_id, t.viaje_id, t.sucursal_id, t.orden, t.origen, t.destino, t.fecha_fin, t.flete_facturacion_ars, t.moneda, t.cotizacion, t.flete_facturacion, t.cliente_id, t.anulado_at')
            ->select('v.numero AS viaje_numero, v.estado AS viaje_estado')
            ->select('c.nombre AS cliente_nombre, c.identificacion_fiscal, c.identificacion_fiscal_tipo, c.condicion_iva_receptor_id')
            ->join('viajes_operativos v', 'v.id = t.viaje_id AND v.empresa_id = t.empresa_id', 'inner')
            ->join('clientes c', 'c.id = t.cliente_id AND c.empresa_id = t.empresa_id', 'left')
            ->where('t.empresa_id', $companyId)
            ->where('v.empresa_id', $companyId);

        // Antes de la migración de H3c la tabla de vínculos no existe: el
        // lector sigue funcionando sin estado de facturación en vez de romper
        // el detalle del viaje.
        if ($hasVinculos) {
            $builder
                ->select('cv.comprobante_id, cv.importe_facturado, fc.estado AS comprobante_estado, fc.numero AS comprobante_numero, fc.external_reference AS comprobante_referencia', false)
                ->join('comprobantes_venta_viajes cv', 'cv.tramo_id = t.id AND cv.empresa_id = t.empresa_id', 'left')
                ->join('comprobantes_venta fc', 'fc.id = cv.comprobante_id AND fc.empresa_id = cv.empresa_id', 'left');
        }

        if (! $incluirAnulados) {
            $builder->where('t.anulado_at', null);
        }

        return $builder;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int, TramoFacturable>
     */
    private function map(array $rows): array
    {
        $tramos = [];
        foreach ($rows as $row) {
            $estadoComprobante = ($row['comprobante_estado'] ?? null) === null ? null : (string) $row['comprobante_estado'];
            $vinculado = $estadoComprobante !== null && in_array($estadoComprobante, self::ESTADOS_VINCULANTES, true);

            $clienteId = $row['cliente_id'] === null ? null : (int) $row['cliente_id'];
            $documentoTipo = $row['identificacion_fiscal_tipo'] === null ? null : (int) $row['identificacion_fiscal_tipo'];
            $documento = $row['identificacion_fiscal'] === null ? null : (string) $row['identificacion_fiscal'];
            $condicionIva = $row['condicion_iva_receptor_id'] === null ? null : (int) $row['condicion_iva_receptor_id'];
            $flete = $this->decimal($row['flete_facturacion_ars'] ?? null, 4);
            $moneda = strtoupper(trim((string) ($row['moneda'] ?? '')));
            if ($moneda === '') {
                $moneda = 'ARS';
            }
            $cotizacion = $this->decimal($row['cotizacion'] ?? null, 6);
            $fleteFacturacion = $this->decimal($row['flete_facturacion'] ?? null, 4);

            $cerrado = $this->estaCerrado($row['fecha_fin'] ?? null);
            $anulado = ($row['anulado_at'] ?? null) !== null;
            $cancelado = (string) ($row['viaje_estado'] ?? '') === Trip::CANCELADO;
            $fiscalOk = $clienteId !== null && $this->documentoValido($documentoTipo, $documento) && $condicionIva !== null && $condicionIva > 0;
            $fletePositivo = $this->esPositivo($flete);

            $motivo = match (true) {
                $anulado => 'El tramo fue anulado: no se factura.',
                $cancelado => 'El viaje está cancelado: sus tramos no se facturan.',
                ! $cerrado => 'El tramo no está cerrado: cargá la fecha de fin antes de facturarlo.',
                $vinculado && $estadoComprobante === 'PENDIENTE' => $this->motivoVinculado($row, 'La emisión está pendiente en el comprobante'),
                $vinculado => $this->motivoVinculado($row, 'Ya está facturado en el comprobante'),
                $clienteId === null => 'El tramo no tiene cliente asignado.',
                ! $fletePositivo => 'El tramo no tiene flete de facturación en pesos.',
                ! $fiscalOk => 'El cliente no tiene tipo/número de documento o condición de IVA. Completá sus datos fiscales antes de facturar.',
                default => null,
            };

            $tramos[(int) $row['tramo_id']] = new TramoFacturable(
                tramoId: (int) $row['tramo_id'],
                viajeId: (int) $row['viaje_id'],
                viajeNumero: (int) $row['viaje_numero'],
                viajeEstado: (string) ($row['viaje_estado'] ?? ''),
                orden: (int) $row['orden'],
                origen: (string) $row['origen'],
                destino: (string) $row['destino'],
                fechaFin: $cerrado ? (string) $row['fecha_fin'] : null,
                clienteId: $clienteId,
                clienteNombre: $row['cliente_nombre'] === null ? null : (string) $row['cliente_nombre'],
                documento: $documento,
                documentoTipo: $documentoTipo,
                condicionIvaId: $condicionIva,
                fleteFacturacionArs: $flete,
                moneda: $moneda,
                cotizacion: $cotizacion,
                fleteFacturacion: $fleteFacturacion,
                puedeFacturar: $motivo === null,
                motivoBloqueo: $motivo,
                comprobanteId: $vinculado ? (int) $row['comprobante_id'] : null,
                comprobanteEstado: $vinculado ? $estadoComprobante : null,
                comprobanteReferencia: $vinculado && $row['comprobante_referencia'] !== null
                    ? (string) $row['comprobante_referencia']
                    : null,
            );
        }

        return $tramos;
    }

    /** @param array<string,mixed> $row */
    private function motivoVinculado(array $row, string $prefijo): string
    {
        $numero = $row['comprobante_numero'] === null ? null : (int) $row['comprobante_numero'];

        return $prefijo . ($numero === null ? ' (sin número todavía).' : ' N° ' . str_pad((string) $numero, 8, '0', STR_PAD_LEFT) . '.');
    }

    private function estaCerrado(mixed $fechaFin): bool
    {
        $valor = trim((string) ($fechaFin ?? ''));

        return $valor !== '' && ! str_starts_with($valor, '0000-00-00');
    }

    private function documentoValido(?int $tipo, ?string $documento): bool
    {
        try {
            DocumentoFiscal::desde($tipo, $documento);
        } catch (DomainException) {
            return false;
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function esPositivo(string $flete): bool
    {
        try {
            return Decimal::parse($flete, 4, 'flete de facturación del tramo') > 0;
        } catch (DomainException) {
            return false;
        }
    }

    private function decimal(mixed $valor, int $escala): string
    {
        $cero = '0.' . str_repeat('0', $escala);
        if ($valor === null || trim((string) $valor) === '') {
            return $cero;
        }

        if (is_float($valor)) {
            return sprintf('%.' . $escala . 'F', $valor);
        }

        $valor = trim((string) $valor);
        if (preg_match('/^\d+(?:\.\d+)?$/', $valor) !== 1) {
            return $cero;
        }

        [$entero, $fraccion] = array_pad(explode('.', $valor, 2), 2, '');

        return $entero . '.' . str_pad(substr($fraccion, 0, $escala), $escala, '0', STR_PAD_RIGHT);
    }
}
