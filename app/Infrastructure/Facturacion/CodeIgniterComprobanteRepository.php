<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Domain\Facturacion\AlicuotaIva;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\DetalleComprobante;
use App\Domain\Facturacion\EstadoComprobante;
use App\Domain\Facturacion\Importe;
use App\Domain\Facturacion\PrecioUnitario;
use App\Domain\Facturacion\ReferenciaExterna;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;

/**
 * Repositorio del agregado Comprobante sobre las tablas de H1.
 *
 * Todas las consultas se filtran por `empresa_id` desde la cabecera. Los
 * renglones y el historial no tienen `empresa_id` propio: se cargan con un
 * join a `comprobantes_venta` que vuelve a aplicar el scope, para que un id
 * de otra empresa no pueda leerse ni por error de programación.
 *
 * El porcentaje de IVA se congela por renglón al emitir. Al reconstituir se
 * usa el valor persistido; el catálogo queda solo como respaldo de los
 * comprobantes anteriores a H3b. La cabecera persistida conserva los importes
 * ya calculados y es la fuente de verdad de un comprobante emitido.
 */
final class CodeIgniterComprobanteRepository implements ComprobanteRepository
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function findByExternalReference(int $companyId, string $externalReference): ?Comprobante
    {
        $row = $this->database->table('comprobantes_venta')
            ->where('empresa_id', $companyId)
            ->where('external_reference', $externalReference)
            ->get()
            ->getRowArray();

        return $row === null ? null : $this->reconstituir($row);
    }

    public function findForUpdate(int $companyId, int $comprobanteId): ?Comprobante
    {
        $sql = 'SELECT * FROM ' . $this->table('comprobantes_venta')
            . ' WHERE empresa_id = ? AND id = ?' . $this->forUpdate();

        $row = $this->database->query($sql, [$companyId, $comprobanteId])->getRowArray();

        return $row === null ? null : $this->reconstituir($row);
    }

    public function createDraft(Comprobante $comprobante, array $emisorSnapshot = []): int
    {
        $now = date('Y-m-d H:i:s');

        $insertado = $this->database->table('comprobantes_venta')->insert([
            'empresa_id' => $comprobante->empresaId(),
            'cliente_id' => $comprobante->clienteId(),
            'tipo_comprobante' => $comprobante->tipoComprobante(),
            'punto_venta' => $comprobante->puntoVenta(),
            'numero' => $comprobante->numero(),
            'external_reference' => $comprobante->referenciaExterna()->valor(),
            'fecha' => $comprobante->fecha()->format('Y-m-d'),
            'concepto' => $comprobante->concepto(),
            'moneda' => $comprobante->moneda(),
            'cotizacion' => $comprobante->cotizacion(),
            'fecha_servicio_desde' => $comprobante->fechaServicioDesde()?->format('Y-m-d'),
            'fecha_servicio_hasta' => $comprobante->fechaServicioHasta()?->format('Y-m-d'),
            'fecha_vencimiento_pago' => $comprobante->fechaVencimientoPago()?->format('Y-m-d'),
            'imp_total' => $comprobante->impTotal()->valor(),
            'imp_neto' => $comprobante->impNeto()->valor(),
            'imp_iva' => $comprobante->impIva()->valor(),
            'imp_trib' => $comprobante->impTrib()->valor(),
            'imp_tot_conc' => $comprobante->impTotConc()->valor(),
            'imp_op_ex' => $comprobante->impOpEx()->valor(),
            'estado' => $comprobante->estado(),
            'cae' => $comprobante->cae(),
            'cae_vencimiento' => $comprobante->caeVencimiento()?->format('Y-m-d'),
            'observaciones' => $comprobante->observaciones(),
            'anulado' => 0,
        ] + $this->snapshotParaPersistir($emisorSnapshot) + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (! $insertado) {
            throw new RuntimeException('No se pudo registrar el comprobante de venta.');
        }

        $comprobanteId = (int) $this->database->insertID();
        if ($comprobanteId <= 0) {
            throw new RuntimeException('No se pudo obtener el id del comprobante de venta.');
        }

        $comprobante->asignarId($comprobanteId);

        foreach ($comprobante->renglones() as $renglon) {
            $insertado = $this->database->table('comprobantes_venta_detalle')->insert([
                'comprobante_id' => $comprobanteId,
                'secuencia' => $renglon->secuencia(),
                'descripcion' => $renglon->descripcion(),
                'cantidad' => $renglon->cantidad()->valor(),
                'precio_unitario' => $renglon->precioUnitario()->valor(),
                'importe' => $renglon->importe()->valor(),
                'alicuota_iva_id' => $renglon->alicuotaIvaId(),
                'alicuota_porcentaje' => $renglon->alicuotaPorcentaje(),
                'equipo_id' => $renglon->equipoId(),
            ]);

            if (! $insertado) {
                throw new RuntimeException('No se pudo registrar un renglón del comprobante de venta.');
            }

            $detalleId = (int) $this->database->insertID();
            if ($detalleId > 0) {
                $renglon->asignarId($detalleId);
            }
        }

        $this->insertarHistorialNuevo($comprobante);

        return $comprobanteId;
    }

    public function save(Comprobante $comprobante): void
    {
        $comprobanteId = $comprobante->id();
        if ($comprobanteId === null) {
            throw new RuntimeException('No se puede actualizar un comprobante sin identidad persistida.');
        }

        $this->database->table('comprobantes_venta')
            ->where('empresa_id', $comprobante->empresaId())
            ->where('id', $comprobanteId)
            ->update([
                'estado' => $comprobante->estado(),
                'numero' => $comprobante->numero(),
                'cae' => $comprobante->cae(),
                'cae_vencimiento' => $comprobante->caeVencimiento()?->format('Y-m-d'),
                'observaciones' => $comprobante->observaciones(),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        $this->insertarHistorialNuevo($comprobante);
    }

    /** @param array<string,mixed> $row */
    private function reconstituir(array $row): Comprobante
    {
        $companyId = (int) $row['empresa_id'];
        $comprobanteId = (int) $row['id'];

        return Comprobante::reconstituir(
            id: $comprobanteId,
            empresaId: $companyId,
            clienteId: (int) $row['cliente_id'],
            tipoComprobante: (int) $row['tipo_comprobante'],
            puntoVenta: (int) $row['punto_venta'],
            numero: $row['numero'] === null ? null : (int) $row['numero'],
            referenciaExterna: ReferenciaExterna::desde((string) $row['external_reference']),
            fecha: new DateTimeImmutable((string) $row['fecha']),
            concepto: (int) $row['concepto'],
            moneda: (string) $row['moneda'],
            cotizacion: $this->decimal($row['cotizacion'], 4, '1.0000'),
            impNeto: $this->importe($row['imp_neto']),
            impIva: $this->importe($row['imp_iva']),
            impTotal: $this->importe($row['imp_total']),
            impTrib: $this->importe($row['imp_trib']),
            impTotConc: $this->importe($row['imp_tot_conc']),
            impOpEx: $this->importe($row['imp_op_ex']),
            estado: (string) $row['estado'],
            cae: $row['cae'] === null ? null : (string) $row['cae'],
            caeVencimiento: $row['cae_vencimiento'] === null ? null : new DateTimeImmutable((string) $row['cae_vencimiento']),
            observaciones: $row['observaciones'] === null ? null : (string) $row['observaciones'],
            renglones: $this->renglones($companyId, $comprobanteId),
            historial: $this->historial($companyId, $comprobanteId),
            fechaServicioDesde: $this->fechaOpcional($row['fecha_servicio_desde'] ?? null),
            fechaServicioHasta: $this->fechaOpcional($row['fecha_servicio_hasta'] ?? null),
            fechaVencimientoPago: $this->fechaOpcional($row['fecha_vencimiento_pago'] ?? null),
        );
    }

    /** @return list<DetalleComprobante> */
    private function renglones(int $companyId, int $comprobanteId): array
    {
        $sql = 'SELECT d.*, COALESCE(d.alicuota_porcentaje, r.porcentaje) AS alicuota_porcentaje,'
            . ' r.codigo_arca AS alicuota_codigo_arca'
            . ' FROM ' . $this->table('comprobantes_venta_detalle') . ' d'
            . ' INNER JOIN ' . $this->table('comprobantes_venta') . ' c'
            . ' ON c.id = d.comprobante_id AND c.empresa_id = ?'
            . ' LEFT JOIN ' . $this->table('facturacion_referencias_contables') . ' r'
            . ' ON r.id = d.alicuota_iva_id AND r.empresa_id = c.empresa_id'
            . ' WHERE d.comprobante_id = ?'
            . ' ORDER BY d.secuencia ASC';

        $rows = $this->database->query($sql, [$companyId, $comprobanteId])->getResultArray();

        $renglones = [];
        foreach ($rows as $row) {
            $renglones[] = DetalleComprobante::reconstituir(
                (int) $row['id'],
                (int) $row['secuencia'],
                (string) $row['descripcion'],
                Cantidad::desdeString($this->decimal($row['cantidad'], 4, '0.0000')),
                PrecioUnitario::desdeString($this->decimal($row['precio_unitario'], 4, '0.0000')),
                new AlicuotaIva(
                    $row['alicuota_iva_id'] === null ? null : (int) $row['alicuota_iva_id'],
                    $this->decimal($row['alicuota_porcentaje'], 3, '0.000'),
                    $row['alicuota_codigo_arca'] === null ? null : (int) $row['alicuota_codigo_arca'],
                ),
                $row['equipo_id'] === null ? null : (int) $row['equipo_id'],
            );
        }

        return $renglones;
    }

    /** @return list<EstadoComprobante> */
    private function historial(int $companyId, int $comprobanteId): array
    {
        $sql = 'SELECT e.*'
            . ' FROM ' . $this->table('comprobantes_venta_estados') . ' e'
            . ' INNER JOIN ' . $this->table('comprobantes_venta') . ' c'
            . ' ON c.id = e.comprobante_id AND c.empresa_id = ?'
            . ' WHERE e.comprobante_id = ?'
            . ' ORDER BY e.fecha ASC, e.id ASC';

        $rows = $this->database->query($sql, [$companyId, $comprobanteId])->getResultArray();

        $historial = [];
        foreach ($rows as $row) {
            $historial[] = new EstadoComprobante(
                (string) $row['estado'],
                new DateTimeImmutable((string) $row['fecha']),
                $row['codigo'] === null ? null : (string) $row['codigo'],
                $row['detalle'] === null ? null : (string) $row['detalle'],
                (int) $row['id'],
            );
        }

        return $historial;
    }

    private function insertarHistorialNuevo(Comprobante $comprobante): void
    {
        $comprobanteId = $comprobante->id();
        if ($comprobanteId === null) {
            throw new RuntimeException('No se puede registrar el historial de un comprobante sin identidad.');
        }

        foreach ($comprobante->historial() as $estado) {
            if ($estado->id() !== null) {
                continue;
            }

            $insertado = $this->database->table('comprobantes_venta_estados')->insert([
                'comprobante_id' => $comprobanteId,
                'estado' => $estado->estado(),
                'fecha' => $estado->fecha()->format('Y-m-d H:i:s'),
                'codigo' => $estado->codigo(),
                'detalle' => $estado->detalle(),
            ]);

            if (! $insertado) {
                throw new RuntimeException('No se pudo registrar el historial del comprobante de venta.');
            }

            $estadoId = (int) $this->database->insertID();
            if ($estadoId <= 0) {
                throw new RuntimeException('No se pudo obtener el id del historial del comprobante de venta.');
            }

            $estado->marcarPersistido($estadoId);
        }
    }

    /**
     * Solo se persisten las claves del snapshot que efectivamente existen y
     * tienen valor. Un comprobante emitido sin datos del emisor sigue siendo
     * válido; el PDF explica qué falta.
     *
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    private function snapshotParaPersistir(array $snapshot): array
    {
        $permitidas = [
            'emisor_cuit',
            'emisor_razon_social',
            'emisor_domicilio',
            'emisor_condicion_iva_id',
            'emisor_ingresos_brutos',
            'emisor_inicio_actividades',
            'emisor_cuit_certificado',
        ];

        $persistir = [];
        foreach ($permitidas as $clave) {
            if (! array_key_exists($clave, $snapshot)) {
                continue;
            }
            $persistir[$clave] = $snapshot[$clave];
        }

        return $persistir;
    }

    private function importe(mixed $valor): Importe
    {
        if ($valor === null) {
            return Importe::cero();
        }

        if (is_float($valor)) {
            return Importe::desdeString(sprintf('%.2F', $valor));
        }

        return Importe::desdeString((string) $valor);
    }

    private function decimal(mixed $valor, int $escala, string $porDefecto): string
    {
        if ($valor === null) {
            return $porDefecto;
        }

        if (is_float($valor)) {
            return sprintf('%.' . $escala . 'F', $valor);
        }

        return (string) $valor;
    }

    private function fechaOpcional(mixed $valor): ?DateTimeImmutable
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        return new DateTimeImmutable(substr((string) $valor, 0, 10));
    }

    private function table(string $name): string
    {
        return $this->database->prefixTable($name);
    }

    private function forUpdate(): string
    {
        return $this->database->DBDriver === 'SQLite3' ? '' : ' FOR UPDATE';
    }
}
