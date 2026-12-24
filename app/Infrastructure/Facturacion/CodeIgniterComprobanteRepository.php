<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\Port\ComprobanteRepository;
use App\Domain\Facturacion\AlicuotaIva;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\DetalleComprobante;
use App\Domain\Facturacion\EstadoComprobante;
use App\Domain\Facturacion\Exportacion;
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
        ] + $this->exportacionParaPersistir($comprobante) + $this->snapshotParaPersistir($emisorSnapshot) + [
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

        $esExportacion = $comprobante->tipoComprobante() === 19;

        foreach ($comprobante->renglones() as $renglon) {
            $insertado = $this->database->table('comprobantes_venta_detalle')->insert([
                'comprobante_id' => $comprobanteId,
                'secuencia' => $renglon->secuencia(),
                'descripcion' => $renglon->descripcion(),
                'cantidad' => $renglon->cantidad()->valor(),
                'precio_unitario' => $renglon->precioUnitario()->valor(),
                'importe' => $renglon->importe()->valor(),
                'alicuota_iva_id' => $esExportacion ? null : $renglon->alicuotaIvaId(),
                'alicuota_porcentaje' => $esExportacion ? '0.000' : $renglon->alicuotaPorcentaje(),
                'equipo_id' => $renglon->equipoId(),
                'umed' => $renglon->umed(),
                'codigo_exportacion' => $renglon->codigoExportacion(),
                'bonificacion' => $renglon->bonificacion()->valor(),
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

    public function descartarPendiente(int $companyId, int $comprobanteId): bool
    {
        if ($companyId <= 0 || $comprobanteId <= 0) {
            return false;
        }

        $sql = 'SELECT id FROM ' . $this->table('comprobantes_venta')
            . ' WHERE empresa_id = ? AND id = ? AND estado = ?'
            . ' AND cae IS NULL AND numero IS NULL' . $this->forUpdate();
        $row = $this->database->query(
            $sql,
            [$companyId, $comprobanteId, Comprobante::PENDIENTE],
        )->getRowArray();

        if ($row === null) {
            return false;
        }

        $this->database->table('comprobantes_venta_estados')
            ->where('comprobante_id', $comprobanteId)
            ->delete();
        $this->database->table('comprobantes_venta_detalle')
            ->where('comprobante_id', $comprobanteId)
            ->delete();
        if ($this->database->tableExists('comprobantes_venta_viajes')) {
            $this->database->table('comprobantes_venta_viajes')
                ->where('empresa_id', $companyId)
                ->where('comprobante_id', $comprobanteId)
                ->delete();
        }

        $this->database->table('comprobantes_venta')
            ->where('empresa_id', $companyId)
            ->where('id', $comprobanteId)
            ->where('estado', Comprobante::PENDIENTE)
            ->where('cae', null)
            ->where('numero', null)
            ->delete();

        return $this->database->affectedRows() > 0;
    }

    public function pendientesAnterioresA(DateTimeImmutable $corte, ?int $empresaId = null): array
    {
        $sql = 'SELECT c.empresa_id, c.id AS comprobante_id'
            . ' FROM ' . $this->table('comprobantes_venta') . ' c'
            . ' WHERE c.estado = ?'
            . ' AND COALESCE(('
            . 'SELECT MAX(e.fecha) FROM ' . $this->table('comprobantes_venta_estados') . ' e'
            . ' WHERE e.comprobante_id = c.id AND e.estado = ?'
            . '), c.updated_at, c.created_at) < ?';
        $parametros = [Comprobante::PENDIENTE, Comprobante::PENDIENTE, $corte->format('Y-m-d H:i:s')];

        if ($empresaId !== null) {
            $sql .= ' AND c.empresa_id = ?';
            $parametros[] = $empresaId;
        }

        $sql .= ' ORDER BY c.empresa_id ASC, c.id ASC';

        $rows = $this->database->query($sql, $parametros)->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'empresa_id' => (int) $row['empresa_id'],
                'comprobante_id' => (int) $row['comprobante_id'],
            ],
            $rows,
        );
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
            exportacion: $this->exportacionDesdeFila($row),
        );
    }

    /**
     * Columnas de exportación del encabezado. Para comprobantes que no son
     * Factura E quedan todas en null; `save()` no las modifica.
     *
     * @return array<string,mixed>
     */
    private function exportacionParaPersistir(Comprobante $comprobante): array
    {
        $exportacion = $comprobante->exportacion();

        if ($exportacion === null) {
            return [
                'tipo_expo' => null,
                'dst_cmp' => null,
                'dst_cmp_nombre' => null,
                'domicilio_cliente' => null,
                'cuit_pais_cliente' => null,
                'id_impositivo' => null,
                'forma_pago' => null,
                'incoterms' => null,
                'incoterms_ds' => null,
                'idioma_cbte' => null,
                'fecha_pago' => null,
                'permiso_existente' => null,
            ];
        }

        return [
            'tipo_expo' => $exportacion->tipoExpo(),
            'dst_cmp' => $exportacion->dstCmp(),
            'dst_cmp_nombre' => $exportacion->dstCmpNombre(),
            'domicilio_cliente' => $exportacion->domicilioCliente(),
            'cuit_pais_cliente' => $exportacion->cuitPaisCliente(),
            'id_impositivo' => $exportacion->idImpositivo(),
            'forma_pago' => $exportacion->formaPago(),
            'incoterms' => $exportacion->incoterms(),
            'incoterms_ds' => $exportacion->incotermsDs(),
            'idioma_cbte' => $exportacion->idiomaCbte(),
            'fecha_pago' => $exportacion->fechaPago()?->format('Y-m-d'),
            'permiso_existente' => $exportacion->permisoExistente(),
        ];
    }

    /** @param array<string,mixed> $row */
    private function exportacionDesdeFila(array $row): ?Exportacion
    {
        if ((int) ($row['tipo_comprobante'] ?? 0) !== 19) {
            return null;
        }

        return Exportacion::desde(
            tipoExpo: (int) ($row['tipo_expo'] ?? 0),
            dstCmp: (int) ($row['dst_cmp'] ?? 0),
            dstCmpNombre: ($row['dst_cmp_nombre'] ?? null) === null ? null : (string) $row['dst_cmp_nombre'],
            domicilioCliente: (string) ($row['domicilio_cliente'] ?? ''),
            cuitPaisCliente: ($row['cuit_pais_cliente'] ?? null) === null ? null : (string) $row['cuit_pais_cliente'],
            idImpositivo: ($row['id_impositivo'] ?? null) === null ? null : (string) $row['id_impositivo'],
            formaPago: (string) ($row['forma_pago'] ?? ''),
            incoterms: ($row['incoterms'] ?? null) === null ? null : (string) $row['incoterms'],
            incotermsDs: ($row['incoterms_ds'] ?? null) === null ? null : (string) $row['incoterms_ds'],
            idiomaCbte: ($row['idioma_cbte'] ?? null) === null ? 1 : (int) $row['idioma_cbte'],
            fechaPago: $this->fechaOpcional($row['fecha_pago'] ?? null),
            permisoExistente: ($row['permiso_existente'] ?? null) === null ? null : (string) $row['permiso_existente'],
            fechaComprobante: new DateTimeImmutable((string) $row['fecha']),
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
            $umed = ($row['umed'] ?? null) === null ? null : (int) $row['umed'];
            $codigo = ($row['codigo_exportacion'] ?? null) === null ? null : trim((string) $row['codigo_exportacion']);
            if ($codigo === '') {
                $codigo = null;
            }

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
                $umed,
                $codigo,
                $this->importe($row['bonificacion'] ?? null),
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
