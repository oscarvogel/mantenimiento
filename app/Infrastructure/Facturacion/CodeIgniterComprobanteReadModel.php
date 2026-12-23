<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Domain\Facturacion\CatalogoFiscal;
use App\Domain\Facturacion\DocumentoFiscal;
use App\Domain\Facturacion\TextoEnriquecido;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * Read model de las pantallas de Facturación.
 *
 * Consulta solo las tablas del contexto (`comprobantes_venta`, su detalle y
 * su historial) y el padrón compartido de clientes, siempre con
 * `empresa_id = ?`. No reconstituye el agregado ni recalcula importes: los
 * totales persistidos son la verdad del comprobante emitido.
 */
final class CodeIgniterComprobanteReadModel implements ComprobanteReadModel
{
    private const TIPOS = [
        1 => 'Factura A',
        2 => 'Nota de débito A',
        3 => 'Nota de crédito A',
        6 => 'Factura B',
        7 => 'Nota de débito B',
        8 => 'Nota de crédito B',
        11 => 'Factura C',
        12 => 'Nota de débito C',
        13 => 'Nota de crédito C',
        19 => 'Factura E',
    ];

    private const TIPOS_EXPO = [
        1 => 'Bienes',
        2 => 'Servicios',
        4 => 'Otros',
    ];

    private const IDIOMAS = [
        1 => 'Español',
        2 => 'Inglés',
        3 => 'Portugués',
    ];

    private const ESTADOS = [
        'BORRADOR' => 'Borrador',
        'AUTORIZADO' => 'Autorizado',
        'RECHAZADO' => 'Rechazado',
        'PENDIENTE' => 'Pendiente',
        'ERROR' => 'Error',
    ];

    private const CONCEPTOS = [
        1 => 'Productos',
        2 => 'Servicios',
        3 => 'Productos y servicios',
    ];

    // Fuente única en el dominio de Facturación: la misma lista que consumen
    // la pantalla de configuración y el maestro de clientes de Viajes.
    private const DOCUMENTOS = CatalogoFiscal::TIPOS_DOCUMENTO;

    private const CONDICIONES_IVA = CatalogoFiscal::CONDICIONES_IVA;

    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function list(int $companyId, ComprobanteFilters $filters): array
    {
        if ($companyId <= 0) {
            return [
                'rows' => [],
                'pagination' => ['page' => 1, 'perPage' => $filters->perPage, 'total' => 0, 'totalPages' => 1],
            ];
        }

        $builder = $this->database->table('comprobantes_venta c')
            ->select('c.id, c.fecha, c.tipo_comprobante, c.punto_venta, c.numero, c.cae, c.estado, c.imp_total, c.moneda, c.cliente_id')
            ->select('cl.nombre AS cliente, cl.identificacion_fiscal')
            ->join('clientes cl', 'cl.id = c.cliente_id AND cl.empresa_id = c.empresa_id', 'left')
            ->where('c.empresa_id', $companyId);

        if ($filters->search !== null) {
            $search = $filters->search;
            $builder->groupStart()
                ->like('cl.nombre', $search)
                ->orLike('c.external_reference', $search);

            if (ctype_digit($search)) {
                $builder->orWhere('c.numero', (int) $search);
            }

            $builder->groupEnd();
        }

        if ($filters->tipo !== null) {
            $builder->where('c.tipo_comprobante', $filters->tipo);
        }

        if ($filters->estado !== null) {
            $builder->where('c.estado', $filters->estado);
        }

        if ($filters->from !== null) {
            $builder->where('c.fecha >=', $filters->from);
        }

        if ($filters->to !== null) {
            $builder->where('c.fecha <=', $filters->to);
        }

        $total = $builder->countAllResults(false);
        $totalPages = max(1, (int) ceil($total / $filters->perPage));
        $page = min($filters->page, $totalPages);

        $rows = $builder
            ->orderBy('c.fecha', 'DESC')
            ->orderBy('c.id', 'DESC')
            ->get($filters->perPage, ($page - 1) * $filters->perPage)
            ->getResultArray();

        return [
            'rows' => array_map(fn (array $row): array => $this->listRow($row), $rows),
            'pagination' => [
                'page' => $page,
                'perPage' => $filters->perPage,
                'total' => (int) $total,
                'totalPages' => $totalPages,
            ],
        ];
    }

    public function find(int $companyId, int $comprobanteId): ?array
    {
        if ($companyId <= 0 || $comprobanteId <= 0) {
            return null;
        }

        $row = $this->database->table('comprobantes_venta c')
            ->select('c.*')
            ->select('cl.nombre AS cliente, cl.identificacion_fiscal, cl.identificacion_fiscal_tipo, cl.condicion_iva_receptor_id')
            ->select('cl.direccion AS cliente_direccion, cl.localidad AS cliente_localidad, cl.provincia AS cliente_provincia')
            ->select('COALESCE(e.nombre_fantasia, e.razon_social) AS empresa_nombre', false)
            ->join('clientes cl', 'cl.id = c.cliente_id AND cl.empresa_id = c.empresa_id', 'left')
            ->join('empresas e', 'e.id = c.empresa_id', 'left')
            ->where('c.empresa_id', $companyId)
            ->where('c.id', $comprobanteId)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        $historial = $this->historial($companyId, $comprobanteId);
        $ultimo = $historial === [] ? null : $historial[array_key_last($historial)];
        $numero = $row['numero'] === null ? null : (int) $row['numero'];

        return [
            'id' => (int) $row['id'],
            'empresa' => [
                'id' => (int) $row['empresa_id'],
                'nombre' => (string) ($row['empresa_nombre'] ?? ''),
            ],
            'cliente' => [
                'id' => (int) $row['cliente_id'],
                'nombre' => (string) ($row['cliente'] ?? ''),
                'documento' => $row['identificacion_fiscal'] === null ? null : (string) $row['identificacion_fiscal'],
                'tipo_documento' => $row['identificacion_fiscal_tipo'] === null ? null : (int) $row['identificacion_fiscal_tipo'],
                'tipo_documento_label' => self::DOCUMENTOS[(int) ($row['identificacion_fiscal_tipo'] ?? 0)] ?? null,
                'condicion_iva_id' => $row['condicion_iva_receptor_id'] === null ? null : (int) $row['condicion_iva_receptor_id'],
                'condicion_iva_label' => self::CONDICIONES_IVA[(int) ($row['condicion_iva_receptor_id'] ?? 0)] ?? null,
                'direccion' => $row['cliente_direccion'] === null ? null : (string) $row['cliente_direccion'],
                'localidad' => $row['cliente_localidad'] === null ? null : (string) $row['cliente_localidad'],
                'provincia' => $row['cliente_provincia'] === null ? null : (string) $row['cliente_provincia'],
            ],
            'tipo_comprobante' => (int) $row['tipo_comprobante'],
            'tipo_label' => self::TIPOS[(int) $row['tipo_comprobante']] ?? 'Comprobante',
            'punto_venta' => (int) $row['punto_venta'],
            'numero' => $numero,
            'numero_visible' => $this->numeroVisible($numero, (string) $row['estado']),
            'fecha' => $this->date($row['fecha']),
            'concepto' => (int) $row['concepto'],
            'concepto_label' => self::CONCEPTOS[(int) $row['concepto']] ?? null,
            'fecha_servicio_desde' => $this->date($row['fecha_servicio_desde'] ?? null),
            'fecha_servicio_hasta' => $this->date($row['fecha_servicio_hasta'] ?? null),
            'fecha_vencimiento_pago' => $this->date($row['fecha_vencimiento_pago'] ?? null),
            'moneda' => (string) $row['moneda'],
            'cotizacion' => $this->decimal($row['cotizacion'], 4, '1.0000'),
            'imp_neto' => $this->money($row['imp_neto']),
            'imp_iva' => $this->money($row['imp_iva']),
            'imp_total' => $this->money($row['imp_total']),
            'imp_trib' => $this->money($row['imp_trib']),
            'imp_tot_conc' => $this->money($row['imp_tot_conc']),
            'imp_op_ex' => $this->money($row['imp_op_ex']),
            'estado' => (string) $row['estado'],
            'estado_label' => self::ESTADOS[(string) $row['estado']] ?? (string) $row['estado'],
            'cae' => $row['cae'] === null ? null : (string) $row['cae'],
            'cae_vencimiento' => $row['cae_vencimiento'] === null ? null : $this->date($row['cae_vencimiento']),
            'observaciones' => $this->observaciones($row['observaciones'] ?? null),
            'referencia_externa' => (string) $row['external_reference'],
            'codigo_resultado' => $ultimo['codigo'] ?? null,
            'emisor' => [
                'cuit' => $row['emisor_cuit'] ?? null,
                'razon_social' => $row['emisor_razon_social'] ?? null,
                'domicilio' => $row['emisor_domicilio'] ?? null,
                'condicion_iva_id' => ($row['emisor_condicion_iva_id'] ?? null) === null ? null : (int) $row['emisor_condicion_iva_id'],
                'ingresos_brutos' => $row['emisor_ingresos_brutos'] ?? null,
                'inicio_actividades' => ($row['emisor_inicio_actividades'] ?? null) === null
                    ? null
                    : $this->date($row['emisor_inicio_actividades']),
                'cuit_certificado' => $row['emisor_cuit_certificado'] ?? null,
            ],
            'renglones' => $this->renglones($companyId, $comprobanteId),
            'historial' => $historial,
            'exportacion' => (int) $row['tipo_comprobante'] === 19 ? $this->exportacion($row) : null,
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function exportacion(array $row): array
    {
        $tipoExpo = ($row['tipo_expo'] ?? null) === null ? null : (int) $row['tipo_expo'];
        $idioma = ($row['idioma_cbte'] ?? null) === null ? null : (int) $row['idioma_cbte'];

        return [
            'tipo_expo' => $tipoExpo,
            'tipo_expo_label' => $tipoExpo === null ? null : (self::TIPOS_EXPO[$tipoExpo] ?? null),
            'dst_cmp' => ($row['dst_cmp'] ?? null) === null ? null : (int) $row['dst_cmp'],
            'dst_cmp_nombre' => $this->textoOpcional($row['dst_cmp_nombre'] ?? null),
            'domicilio_cliente' => $this->textoOpcional($row['domicilio_cliente'] ?? null),
            'cuit_pais_cliente' => $this->textoOpcional($row['cuit_pais_cliente'] ?? null),
            'id_impositivo' => $this->textoOpcional($row['id_impositivo'] ?? null),
            'forma_pago' => $this->textoOpcional($row['forma_pago'] ?? null),
            'incoterms' => $this->textoOpcional($row['incoterms'] ?? null),
            'incoterms_ds' => $this->textoOpcional($row['incoterms_ds'] ?? null),
            'idioma_cbte' => $idioma,
            'idioma_label' => $idioma === null ? null : (self::IDIOMAS[$idioma] ?? null),
            'fecha_pago' => $this->date($row['fecha_pago'] ?? null),
            'permiso_existente' => $this->textoOpcional($row['permiso_existente'] ?? null),
        ];
    }

    public function searchClientes(int $companyId, string $term, int $limit = 20): array
    {
        $term = trim($term);
        if ($companyId <= 0 || mb_strlen($term) < 2) {
            return [];
        }

        $limit = max(1, min(20, $limit));
        $rows = $this->database->table('clientes')
            ->select(self::CLIENTE_FISCAL_COLUMNS)
            ->where('empresa_id', $companyId)
            ->where('deleted_at', null)
            ->where('activo', 1)
            ->groupStart()
                ->like('nombre', $term)
                ->orLike('identificacion_fiscal', $term)
            ->groupEnd()
            ->orderBy('nombre', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_map(fn (array $row): array => $this->clienteFila($row), $rows);
    }

    public function cliente(int $companyId, int $clienteId): ?array
    {
        if ($companyId <= 0 || $clienteId <= 0) {
            return null;
        }

        $row = $this->database->table('clientes')
            ->select(self::CLIENTE_FISCAL_COLUMNS)
            ->where('empresa_id', $companyId)
            ->where('id', $clienteId)
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        return $this->clienteFila($row);
    }

    private const CLIENTE_FISCAL_COLUMNS = 'id, nombre, identificacion_fiscal, identificacion_fiscal_tipo, '
        . 'condicion_iva_receptor_id, pais_exportacion_codigo, pais_exportacion_nombre, domicilio_exportacion, '
        . 'direccion, cuit_pais_cliente, id_impositivo_extranjero';

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function clienteFila(array $row): array
    {
        $tipo = $row['identificacion_fiscal_tipo'] === null ? null : (int) $row['identificacion_fiscal_tipo'];
        $documento = $row['identificacion_fiscal'] === null ? null : (string) $row['identificacion_fiscal'];
        $condicion = $row['condicion_iva_receptor_id'] === null ? null : (int) $row['condicion_iva_receptor_id'];
        $paisCodigo = $this->textoOpcional($row['pais_exportacion_codigo'] ?? null);
        $paisNombre = $this->textoOpcional($row['pais_exportacion_nombre'] ?? null);
        $domicilioExportacion = $this->textoOpcional($row['domicilio_exportacion'] ?? null);
        $direccion = $this->textoOpcional($row['direccion'] ?? null);
        $cuitPais = $this->textoOpcional($row['cuit_pais_cliente'] ?? null);
        $idImpositivo = $this->textoOpcional($row['id_impositivo_extranjero'] ?? null);

        return [
            'id' => (int) $row['id'],
            'nombre' => (string) $row['nombre'],
            'documento' => $documento,
            'tipo_documento' => $tipo,
            'tipo_documento_label' => $tipo === null ? null : (self::DOCUMENTOS[$tipo] ?? 'Otro'),
            'condicion_iva_id' => $condicion,
            'condicion_iva_label' => $condicion === null ? null : (self::CONDICIONES_IVA[$condicion] ?? null),
            'pais_exportacion_codigo' => $paisCodigo,
            'pais_exportacion_nombre' => $paisNombre,
            'domicilio_exportacion' => $domicilioExportacion,
            'direccion' => $direccion,
            'cuit_pais_cliente' => $cuitPais,
            'id_impositivo_extranjero' => $idImpositivo,
            'puede_facturar' => $this->puedeFacturar($tipo, $documento, $condicion),
            'puede_facturar_exportacion' => $this->puedeFacturarExportacion(
                $condicion,
                $paisCodigo,
                $domicilioExportacion,
                $direccion,
                $cuitPais,
                $idImpositivo,
                $documento,
            ),
        ];
    }

    public function alicuotas(int $companyId): array
    {
        if ($companyId <= 0) {
            return [];
        }

        $rows = $this->database->table('facturacion_referencias_contables')
            ->select('id, codigo_arca, nombre, porcentaje')
            ->where('empresa_id', $companyId)
            ->where('activo', 1)
            ->orderBy('porcentaje', 'DESC')
            ->orderBy('codigo_arca', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'codigo_arca' => (int) $row['codigo_arca'],
            'nombre' => (string) $row['nombre'],
            'porcentaje' => $this->decimal($row['porcentaje'], 3, '0.000'),
        ], $rows);
    }

    public function alicuota(int $companyId, int $alicuotaId): ?array
    {
        if ($companyId <= 0 || $alicuotaId <= 0) {
            return null;
        }

        $row = $this->database->table('facturacion_referencias_contables')
            ->select('id, codigo_arca, nombre, porcentaje')
            ->where('empresa_id', $companyId)
            ->where('id', $alicuotaId)
            ->where('activo', 1)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'codigo_arca' => (int) $row['codigo_arca'],
            'nombre' => (string) $row['nombre'],
            'porcentaje' => $this->decimal($row['porcentaje'], 3, '0.000'),
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function listRow(array $row): array
    {
        $numero = $row['numero'] === null ? null : (int) $row['numero'];

        return [
            'id' => (int) $row['id'],
            'fecha' => $this->date($row['fecha']),
            'tipo_comprobante' => (int) $row['tipo_comprobante'],
            'tipo_label' => self::TIPOS[(int) $row['tipo_comprobante']] ?? 'Comprobante',
            'punto_venta' => (int) $row['punto_venta'],
            'numero' => $numero,
            'numero_visible' => $this->numeroVisible($numero, (string) $row['estado']),
            'cliente' => (string) ($row['cliente'] ?? ''),
            'cliente_documento' => $row['identificacion_fiscal'] === null ? null : (string) $row['identificacion_fiscal'],
            'total' => $this->money($row['imp_total']),
            'moneda' => (string) $row['moneda'],
            'estado' => (string) $row['estado'],
            'estado_label' => self::ESTADOS[(string) $row['estado']] ?? (string) $row['estado'],
            'cae' => $row['cae'] === null ? null : (string) $row['cae'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function renglones(int $companyId, int $comprobanteId): array
    {
        $rows = $this->database->table('comprobantes_venta_detalle d')
            ->select('d.*')
            ->select('r.nombre AS alicuota_nombre, COALESCE(d.alicuota_porcentaje, r.porcentaje) AS alicuota_porcentaje', false)
            ->join('comprobantes_venta c', 'c.id = d.comprobante_id AND c.empresa_id = ' . $companyId, 'inner')
            ->join('facturacion_referencias_contables r', 'r.id = d.alicuota_iva_id AND r.empresa_id = c.empresa_id', 'left')
            ->where('d.comprobante_id', $comprobanteId)
            ->orderBy('d.secuencia', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'secuencia' => (int) $row['secuencia'],
            'descripcion' => TextoEnriquecido::desde((string) $row['descripcion'])->html(),
            'cantidad' => $this->decimal($row['cantidad'], 4, '0.0000'),
            'precio_unitario' => $this->decimal($row['precio_unitario'], 4, '0.0000'),
            'importe' => $this->money($row['importe']),
            'alicuota_iva_id' => $row['alicuota_iva_id'] === null ? null : (int) $row['alicuota_iva_id'],
            'alicuota_nombre' => $row['alicuota_nombre'] === null ? null : (string) $row['alicuota_nombre'],
            'alicuota_porcentaje' => $row['alicuota_porcentaje'] === null ? null : $this->decimal($row['alicuota_porcentaje'], 3, '0.000'),
            'umed' => ($row['umed'] ?? null) === null ? null : (int) $row['umed'],
            'codigo_exportacion' => $this->textoOpcional($row['codigo_exportacion'] ?? null),
            'bonificacion' => $this->money($row['bonificacion'] ?? null),
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function historial(int $companyId, int $comprobanteId): array
    {
        $rows = $this->database->table('comprobantes_venta_estados e')
            ->select('e.*')
            ->join('comprobantes_venta c', 'c.id = e.comprobante_id AND c.empresa_id = ' . $companyId, 'inner')
            ->where('e.comprobante_id', $comprobanteId)
            ->orderBy('e.fecha', 'ASC')
            ->orderBy('e.id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'estado' => (string) $row['estado'],
            'estado_label' => self::ESTADOS[(string) $row['estado']] ?? (string) $row['estado'],
            'fecha' => (string) $row['fecha'],
            'codigo' => $row['codigo'] === null ? null : (string) $row['codigo'],
            'detalle' => $row['detalle'] === null ? null : (string) $row['detalle'],
        ], $rows);
    }

    /** Observaciones del usuario como HTML canónico saneado, o null si están vacías. */
    private function observaciones(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = TextoEnriquecido::desde((string) $valor);

        return $texto->esVacio() ? null : $texto->html();
    }

    private function puedeFacturar(?int $tipo, ?string $documento, ?int $condicionIva): bool
    {
        if ($condicionIva === null || $condicionIva <= 0) {
            return false;
        }

        try {
            DocumentoFiscal::desde($tipo, $documento);
        } catch (DomainException) {
            return false;
        }

        return true;
    }

    private function puedeFacturarExportacion(
        ?int $condicionIva,
        ?string $paisCodigo,
        ?string $domicilioExportacion,
        ?string $direccion,
        ?string $cuitPais,
        ?string $idImpositivo,
        ?string $identificacionFiscal,
    ): bool {
        if ($condicionIva !== 9) {
            return false;
        }

        $pais = trim((string) $paisCodigo);
        if ($pais === '' || preg_match('/^\d+$/', $pais) !== 1 || (int) $pais <= 0) {
            return false;
        }

        $domicilio = trim((string) $domicilioExportacion);
        if ($domicilio === '') {
            $domicilio = trim((string) $direccion);
        }
        if ($domicilio === '') {
            return false;
        }

        $cuit = trim((string) $cuitPais);
        if ($cuit !== '' && preg_match('/^\d{1,11}$/', $cuit) === 1) {
            return true;
        }

        if (trim((string) $idImpositivo) !== '') {
            return true;
        }

        return trim((string) $identificacionFiscal) !== '';
    }

    private function textoOpcional(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    private function money(mixed $value): string
    {
        return $this->decimal($value, 2, '0.00');
    }

    private function decimal(mixed $value, int $scale, string $default): string
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_float($value)) {
            return sprintf('%.' . $scale . 'F', $value);
        }

        $value = trim((string) $value);
        if (preg_match('/^\d+(\.\d+)?$/', $value) !== 1) {
            return $default;
        }

        [$integer, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        if (strlen($fraction) > $scale) {
            $fraction = substr($fraction, 0, $scale);
        }

        return $integer . ($scale > 0 ? '.' . str_pad($fraction, $scale, '0') : '');
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return substr((string) $value, 0, 10);
    }

    private function numeroVisible(?int $numero, string $estado): string
    {
        if ($numero !== null) {
            return str_pad((string) $numero, 8, '0', STR_PAD_LEFT);
        }

        // Solo un borrador todavía no intentó autorizarse. Un rechazado, un
        // pendiente o un error no son borradores: no tienen número de ARCA.
        return $estado === 'BORRADOR' ? 'Borrador' : 'Sin número';
    }
}
