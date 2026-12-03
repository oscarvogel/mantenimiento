<?php

declare(strict_types=1);

namespace App\Infrastructure\CustomerAccounts;

use App\Application\CustomerAccounts\Port\CustomerReceiptReadModel;
use App\Application\CustomerAccounts\ReceiptFilters;
use App\Domain\CustomerAccounts\CustomerCharge;
use App\Domain\CustomerAccounts\CustomerPayment;
use App\Domain\CustomerAccounts\CustomerReceipt;
use App\Domain\CustomerAccounts\Money;
use App\Domain\CustomerAccounts\PaymentInstrument;
use CodeIgniter\Database\BaseConnection;

/**
 * Lectura de recibos (#536 sobre #588).
 *
 * El recibo guarda el documento; lo económico sale de los cobros que lo
 * representan (`cliente_cc_pagos` vinculados por `cliente_recibo_medios.pago_id`)
 * y de sus imputaciones. Por eso lo acreditado, lo pendiente, lo imputado y lo
 * disponible se informan **por moneda** y se derivan, nunca se guardan.
 */
final class CodeIgniterCustomerReceiptReadModel implements CustomerReceiptReadModel
{
    private const STATE_LABELS = [
        CustomerPayment::VIGENTE => 'Acreditado',
        CustomerPayment::PENDIENTE => 'Pendiente',
        CustomerPayment::ANULADO => 'Anulado',
    ];

    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function list(int $companyId, ?array $branchIds, ReceiptFilters $filters): array
    {
        $total = (int) $this->listBuilder($companyId, $branchIds, $filters, 'count')->countAllResults();
        $totalPages = max(1, (int) ceil($total / $filters->perPage));
        $page = min($filters->page, $totalPages);
        $offset = ($page - 1) * $filters->perPage;
        $rows = $this->listBuilder($companyId, $branchIds, $filters, 'rows')
            ->orderBy('r.fecha_emision', 'DESC')
            ->orderBy('r.id', 'DESC')
            ->limit($filters->perPage, $offset)
            ->get()->getResultArray();

        $pageIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $amounts = $this->amountsByReceipt($companyId, $pageIds);
        $media = [];
        if ($pageIds !== []) {
            foreach ($this->database->table('cliente_recibo_medios')->select('recibo_id, medio')->distinct()
                ->where('empresa_id', $companyId)->whereIn('recibo_id', $pageIds)->orderBy('medio')->get()->getResultArray() as $instrument) {
                $media[(int) $instrument['recibo_id']][] = (string) $instrument['medio'];
            }
        }
        $confirmedIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->listBuilder($companyId, $branchIds, $filters, 'ids')->where('r.estado', CustomerReceipt::CONFIRMED)->get()->getResultArray(),
        );

        return [
            'rows' => array_map(fn (array $row): array => $this->listRow($row, $amounts[(int) $row['id']] ?? [], $media[(int) $row['id']] ?? []), $rows),
            'total' => $total,
            'totals' => $this->sumCurrencies($this->amountsByReceipt($companyId, $confirmedIds)),
            'pagination' => [
                'page' => $page,
                'perPage' => $filters->perPage,
                'total' => $total,
                'totalPages' => $totalPages,
                'perPageOptions' => [5, 10, 25, 50, 100],
            ],
        ];
    }

    public function detail(int $companyId, ?array $branchIds, int $receiptId): ?array
    {
        $sql = 'SELECT r.*, c.nombre AS cliente, c.identificacion_fiscal, c.direccion, c.email AS cliente_email,'
            . ' c.telefono AS cliente_telefono, s.nombre AS sucursal, u.nombre AS usuario,'
            . ' cu.nombre AS confirmado_por_nombre, au.nombre AS anulado_por_nombre,'
            . ' e.razon_social, e.nombre_fantasia, e.cuit'
            . ' FROM ' . $this->table('cliente_recibos') . ' r'
            . ' LEFT JOIN ' . $this->table('clientes') . ' c ON c.empresa_id = r.empresa_id AND c.id = r.cliente_id'
            . ' LEFT JOIN ' . $this->table('sucursales') . ' s ON s.id = r.sucursal_id AND s.empresa_id = r.empresa_id'
            . ' LEFT JOIN ' . $this->table('usuarios') . ' u ON u.id = r.usuario_id'
            . ' LEFT JOIN ' . $this->table('usuarios') . ' cu ON cu.id = r.confirmado_por'
            . ' LEFT JOIN ' . $this->table('usuarios') . ' au ON au.id = r.anulado_por'
            . ' LEFT JOIN ' . $this->table('empresas') . ' e ON e.id = r.empresa_id'
            . ' WHERE r.empresa_id = ? AND r.id = ?';
        $binds = [$companyId, $receiptId];
        if ($branchIds !== null) {
            if ($branchIds === []) {
                return null;
            }
            $sql .= ' AND r.sucursal_id IN (' . implode(',', array_fill(0, count($branchIds), '?')) . ')';
            $binds = [...$binds, ...$branchIds];
        }
        $header = $this->database->query($sql, $binds)->getRowArray();
        if ($header === null) {
            return null;
        }
        $draft = (string) $header['estado'] === CustomerReceipt::DRAFT;

        $instruments = $this->instruments($companyId, [$receiptId]);
        $amounts = $this->amountsByReceipt($companyId, [$receiptId])[$receiptId] ?? [];
        $means = array_map(fn (array $row): array => $this->instrumentRow($row, $draft), $instruments);

        $paymentIds = array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['pago_id'] ?? 0), $instruments)));
        $imputationRows = $draft ? $this->draftImputations($companyId, $receiptId) : $this->paymentImputations($companyId, $paymentIds);

        $attachments = $this->database->table('cliente_recibo_adjuntos')
            ->select('id, recibo_medio_id, nombre_original, mime_type, tamanio, descripcion, created_at')
            ->where('empresa_id', $companyId)
            ->where('recibo_id', $receiptId)
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();

        return [
            'receipt' => [
                'id' => (int) $header['id'],
                'serie' => (string) $header['serie'],
                'numero' => $header['numero'] === null ? null : (int) $header['numero'],
                'numero_visible' => $this->displayNumber($header),
                'estado' => (string) $header['estado'],
                'estado_label' => CustomerReceipt::LABELS[(string) $header['estado']] ?? (string) $header['estado'],
                'fecha_emision' => (string) $header['fecha_emision'],
                'fecha_recepcion' => (string) $header['fecha_recepcion'],
                'observaciones' => $header['observaciones'],
                'usuario' => $header['usuario'],
                'confirmado_por' => $header['confirmado_por_nombre'],
                'confirmado_at' => $header['confirmado_at'],
                'anulado_por' => $header['anulado_por_nombre'],
                'anulado_at' => $header['anulado_at'],
                'motivo_anulacion' => $header['motivo_anulacion'],
                'total_ars' => round((float) $header['total_ars'], 2),
                'totales' => array_values($amounts),
            ],
            'company' => [
                'razon_social' => (string) ($header['razon_social'] ?? ''),
                'nombre_fantasia' => $header['nombre_fantasia'],
                'cuit' => $header['cuit'],
            ],
            'customer' => [
                'id' => (int) $header['cliente_id'],
                'nombre' => (string) $header['cliente'],
                'identificacion_fiscal' => $header['identificacion_fiscal'],
                'direccion' => $header['direccion'],
                'email' => $header['cliente_email'],
                'telefono' => $header['cliente_telefono'],
            ],
            'branch' => ['id' => (int) $header['sucursal_id'], 'nombre' => $header['sucursal']],
            'instruments' => $means,
            'imputations' => $imputationRows,
            'attachments' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'recibo_medio_id' => $row['recibo_medio_id'] === null ? null : (int) $row['recibo_medio_id'],
                'nombre' => (string) $row['nombre_original'],
                'mime_type' => (string) $row['mime_type'],
                'tamanio' => (int) $row['tamanio'],
                'descripcion' => $row['descripcion'],
                'created_at' => $row['created_at'],
            ], $attachments),
            'history' => $this->receiptHistory($companyId, $receiptId),
        ];
    }

    public function formData(int $companyId, ?array $branchIds, int $customerId): ?array
    {
        $customer = $this->database->table('clientes')
            ->select('id, nombre, identificacion_fiscal, email, telefono, direccion')
            ->where('empresa_id', $companyId)
            ->where('id', $customerId)
            ->where('deleted_at', null)
            ->get()->getRowArray();
        if ($customer === null) {
            return null;
        }

        $branchesQuery = $this->database->table('sucursales')
            ->select('id, nombre')
            ->where('empresa_id', $companyId)
            ->where('estado', 1)
            ->where('deleted_at', null)
            ->orderBy('nombre', 'ASC');
        if ($branchIds !== null) {
            if ($branchIds === []) {
                return null;
            }
            $branchesQuery->whereIn('id', $branchIds);
        }
        $branches = array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'nombre' => (string) $row['nombre']], $branchesQuery->get()->getResultArray());

        return [
            'customer' => [
                'id' => (int) $customer['id'],
                'nombre' => (string) $customer['nombre'],
                'identificacion_fiscal' => $customer['identificacion_fiscal'],
                'direccion' => $customer['direccion'],
            ],
            'branches' => $branches,
            'defaultBranchId' => $branches[0]['id'] ?? null,
            'pendingDocuments' => $this->pendingDocuments($companyId, $customerId),
            'advances' => $this->availableAdvances($companyId, $customerId),
            'defaultSeries' => 'R',
            'today' => date('Y-m-d'),
        ];
    }

    public function customerReceipts(int $companyId, int $customerId): array
    {
        if (! $this->database->tableExists('cliente_recibos')) {
            return [];
        }
        $rows = $this->database->table('cliente_recibos r')
            ->select('r.id, r.serie, r.numero, r.fecha_emision, r.fecha_recepcion, r.estado, r.total_ars')
            ->where('r.empresa_id', $companyId)
            ->where('r.cliente_id', $customerId)
            ->orderBy('r.fecha_emision', 'DESC')
            ->orderBy('r.id', 'DESC')
            ->limit(50)
            ->get()->getResultArray();
        $amounts = $this->amountsByReceipt($companyId, array_map(static fn (array $row): int => (int) $row['id'], $rows));

        return array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'numero_visible' => $this->displayNumber($row),
            'fecha_emision' => (string) $row['fecha_emision'],
            'fecha_recepcion' => (string) $row['fecha_recepcion'],
            'estado' => (string) $row['estado'],
            'estado_label' => CustomerReceipt::LABELS[(string) $row['estado']] ?? (string) $row['estado'],
            'total_ars' => round((float) $row['total_ars'], 2),
            'totales' => array_values($amounts[(int) $row['id']] ?? []),
        ], $rows);
    }

    public function availableAdvances(int $companyId, int $customerId): array
    {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $this->database->table('cliente_recibos')
            ->select('id')
            ->where('empresa_id', $companyId)
            ->where('cliente_id', $customerId)
            ->where('estado', CustomerReceipt::CONFIRMED)
            ->get()->getResultArray());
        $result = [];
        foreach ($this->customerReceipts($companyId, $customerId) as $receipt) {
            if (! in_array($receipt['id'], $ids, true)) {
                continue;
            }
            $available = array_values(array_filter($receipt['totales'], static fn (array $total): bool => $total['disponible'] > 0));
            if ($available !== []) {
                $result[] = ['id' => $receipt['id'], 'numero_visible' => $receipt['numero_visible'], 'fecha_emision' => $receipt['fecha_emision'], 'disponible' => $available];
            }
        }

        return $result;
    }

    public function attachment(int $companyId, int $receiptId, int $attachmentId): ?array
    {
        return $this->database->table('cliente_recibo_adjuntos')
            ->where('empresa_id', $companyId)
            ->where('recibo_id', $receiptId)
            ->where('id', $attachmentId)
            ->get()->getRowArray();
    }

    /**
     * Medios de los recibos, con su cheque, el estado del cobro y lo imputado.
     *
     * @param list<int> $receiptIds
     * @return list<array<string,mixed>>
     */
    private function instruments(int $companyId, array $receiptIds): array
    {
        if ($receiptIds === []) {
            return [];
        }
        $rows = $this->database->table('cliente_recibo_medios m')
            ->select('m.*, ch.estado AS cheque_estado, ch.numero AS cheque_numero, ch.tipo AS cheque_tipo,'
                . ' ch.banco_emisor AS cheque_banco, ch.librador AS cheque_librador, ch.cuit_librador AS cheque_cuit,'
                . ' ch.fecha_emision AS cheque_fecha_emision, ch.fecha_pago AS cheque_fecha_pago, ch.fecha_recepcion AS cheque_fecha_recepcion,'
                . ' p.estado AS pago_estado, p.acreditado_at AS pago_acreditado_at')
            ->join('cliente_cheques ch', 'ch.empresa_id = m.empresa_id AND ch.recibo_medio_id = m.id', 'left')
            ->join('cliente_cc_pagos p', 'p.empresa_id = m.empresa_id AND p.id = m.pago_id', 'left')
            ->where('m.empresa_id', $companyId)
            ->whereIn('m.recibo_id', $receiptIds)
            ->orderBy('m.recibo_id', 'ASC')
            ->orderBy('m.orden', 'ASC')
            ->get()->getResultArray();

        $paymentIds = array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['pago_id'] ?? 0), $rows)));
        $imputed = [];
        if ($paymentIds !== []) {
            foreach ($this->database->table('cliente_cc_imputaciones')
                ->select('pago_id, COALESCE(SUM(importe_original), 0) AS imputado', false)
                ->where('empresa_id', $companyId)
                ->where('estado', 'VIGENTE')
                ->whereIn('pago_id', $paymentIds)
                ->groupBy('pago_id')
                ->get()->getResultArray() as $row) {
                $imputed[(int) $row['pago_id']] = Money::toMinor((string) $row['imputado']);
            }
        }
        foreach ($rows as &$row) {
            $row['imputado_minor'] = $imputed[(int) ($row['pago_id'] ?? 0)] ?? 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * Cobrado, acreditado, pendiente, imputado y disponible de cada recibo, por moneda.
     *
     * @param list<int> $receiptIds
     * @return array<int,array<string,array<string,mixed>>>
     */
    private function amountsByReceipt(int $companyId, array $receiptIds): array
    {
        $result = [];
        foreach ($this->instruments($companyId, $receiptIds) as $row) {
            $receiptId = (int) $row['recibo_id'];
            $currency = strtoupper((string) $row['moneda']);
            $entry = $result[$receiptId][$currency] ?? ['moneda' => $currency, 'cobrado' => 0, 'acreditado' => 0, 'pendiente' => 0, 'imputado' => 0, 'disponible' => 0, 'anulado' => 0];
            $amount = Money::toMinor((string) $row['importe']);
            $state = $row['pago_id'] === null ? null : (string) $row['pago_estado'];
            if ($state === CustomerPayment::ANULADO) {
                $entry['anulado'] += $amount;
            } else {
                $entry['cobrado'] += $amount;
                // En un borrador (sin cobro todavía) se informa lo que hará al confirmar.
                $credits = $state === CustomerPayment::VIGENTE
                    || ($state === null && PaymentInstrument::accreditsOnConfirmationFor((string) $row['medio'], $row['estado_verificacion'] ?? null));
                if ($credits) {
                    $entry['acreditado'] += $amount;
                } else {
                    $entry['pendiente'] += $amount;
                }
                $entry['imputado'] += (int) $row['imputado_minor'];
                $entry['disponible'] += $amount - (int) $row['imputado_minor'];
            }
            $result[$receiptId][$currency] = $entry;
        }
        foreach ($result as &$byCurrency) {
            ksort($byCurrency);
            foreach ($byCurrency as &$entry) {
                foreach (['cobrado', 'acreditado', 'pendiente', 'imputado', 'disponible', 'anulado'] as $key) {
                    $entry[$key] = Money::toDecimal($entry[$key]);
                }
            }
            unset($entry);
        }
        unset($byCurrency);

        return $result;
    }

    /**
     * @param array<int,array<string,array<string,mixed>>> $amounts
     * @return list<array<string,mixed>>
     */
    private function sumCurrencies(array $amounts): array
    {
        $totals = [];
        foreach ($amounts as $byCurrency) {
            foreach ($byCurrency as $currency => $entry) {
                foreach (['cobrado', 'acreditado', 'pendiente', 'imputado', 'disponible'] as $key) {
                    $totals[$currency]['moneda'] = $currency;
                    $totals[$currency][$key] = round(($totals[$currency][$key] ?? 0) + $entry[$key], 2);
                }
            }
        }
        ksort($totals);

        return array_values($totals);
    }

    private function listBuilder(int $companyId, ?array $branchIds, ReceiptFilters $filters, string $mode)
    {
        $select = match ($mode) {
            'count' => 'COUNT(*) AS total',
            'ids' => 'r.id',
            default => 'r.id, r.serie, r.numero, r.fecha_emision, r.fecha_recepcion, r.estado, r.total_ars, r.observaciones, r.cliente_id,'
                . ' c.nombre AS cliente, c.identificacion_fiscal, s.nombre AS sucursal, u.nombre AS usuario',
        };
        $builder = $this->database->table('cliente_recibos r')
            ->select($select, false)
            ->join('clientes c', 'c.empresa_id = r.empresa_id AND c.id = r.cliente_id', 'left')
            ->join('sucursales s', 's.empresa_id = r.empresa_id AND s.id = r.sucursal_id', 'left')
            ->join('usuarios u', 'u.id = r.usuario_id', 'left')
            ->where('r.empresa_id', $companyId);
        if ($branchIds !== null) {
            if ($branchIds === []) {
                $builder->where('1 = 0', null, false);
            } else {
                $builder->whereIn('r.sucursal_id', $branchIds);
            }
        }
        if ($filters->status !== null) {
            $builder->where('r.estado', $filters->status);
        }
        if ($filters->from !== null) {
            $builder->where('r.fecha_emision >=', $filters->from);
        }
        if ($filters->to !== null) {
            $builder->where('r.fecha_emision <=', $filters->to);
        }
        if ($filters->medium !== null) {
            $builder->where($this->existsInstrument('medio', $filters->medium), null, false);
        }
        if ($filters->currency !== null) {
            $builder->where($this->existsInstrument('moneda', $filters->currency), null, false);
        }
        if ($filters->search !== null) {
            $like = "'%" . $this->database->escapeLikeString($filters->search) . "%'";
            $builder->groupStart()
                ->like('c.nombre', $filters->search)
                ->orLike('c.identificacion_fiscal', $filters->search);
            if (ctype_digit($filters->search)) {
                $builder->orWhere('r.numero', (int) $filters->search);
            }
            $builder->orWhere(
                'EXISTS (SELECT 1 FROM ' . $this->table('cliente_recibo_medios') . ' m6'
                . ' LEFT JOIN ' . $this->table('cliente_cheques') . ' ch6 ON ch6.empresa_id = m6.empresa_id AND ch6.recibo_medio_id = m6.id'
                . " WHERE m6.empresa_id = r.empresa_id AND m6.recibo_id = r.id AND (m6.referencia LIKE {$like} ESCAPE '!' OR ch6.numero LIKE {$like} ESCAPE '!' OR m6.banco LIKE {$like} ESCAPE '!'))",
                null,
                false,
            );
            $builder->groupEnd();
        }

        return $builder;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,array<string,mixed>> $amounts
     * @param list<string> $media
     * @return array<string,mixed>
     */
    private function listRow(array $row, array $amounts, array $media): array
    {
        $pending = false;
        foreach ($amounts as $entry) {
            $pending = $pending || ($entry['pendiente'] > 0 && (string) $row['estado'] === CustomerReceipt::CONFIRMED);
        }

        return [
            'id' => (int) $row['id'],
            'numero_visible' => $this->displayNumber($row),
            'serie' => (string) $row['serie'],
            'numero' => $row['numero'] === null ? null : (int) $row['numero'],
            'cliente_id' => (int) $row['cliente_id'],
            'cliente' => $row['cliente'],
            'identificacion_fiscal' => $row['identificacion_fiscal'],
            'sucursal' => $row['sucursal'],
            'fecha_emision' => (string) $row['fecha_emision'],
            'fecha_recepcion' => (string) $row['fecha_recepcion'],
            'estado' => (string) $row['estado'],
            'estado_label' => CustomerReceipt::LABELS[(string) $row['estado']] ?? (string) $row['estado'],
            'total_ars' => round((float) $row['total_ars'], 2),
            'totales' => array_values($amounts),
            'usuario' => $row['usuario'],
            'observaciones' => $row['observaciones'],
            'tiene_pendientes' => $pending,
            'medios' => array_map(static fn (string $kind): array => ['value' => $kind, 'label' => PaymentInstrument::LABELS[$kind] ?? $kind], $media),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function instrumentRow(array $row, bool $draft): array
    {
        $kind = (string) $row['medio'];
        $state = $row['pago_id'] === null ? null : (string) $row['pago_estado'];
        $accredits = PaymentInstrument::accreditsOnConfirmationFor($kind, $row['estado_verificacion'] ?? null);
        $amount = Money::toMinor((string) $row['importe']);
        $pendingAction = 'Acreditar';

        return [
            'id' => (int) $row['id'],
            'recibo_id' => (int) $row['recibo_id'],
            'orden' => (int) $row['orden'],
            'medio' => $kind,
            'medio_label' => PaymentInstrument::LABELS[$kind] ?? $kind,
            'moneda' => (string) $row['moneda'],
            'importe' => Money::toDecimal($amount),
            'cotizacion' => (float) $row['cotizacion'],
            'cotizacion_fecha' => (string) $row['cotizacion_fecha'],
            'cotizacion_fuente' => (string) $row['cotizacion_fuente'],
            'importe_ars' => (float) $row['importe_ars'],
            'pago_id' => $row['pago_id'] === null ? null : (int) $row['pago_id'],
            'estado' => $state ?? 'BORRADOR',
            'estado_label' => $state === null
                ? ($accredits ? 'Impacta al confirmar' : 'Queda pendiente al confirmar (' . strtolower($pendingAction) . ')')
                : (self::STATE_LABELS[$state] ?? $state),
            'accion_pendiente' => ! $draft && $state === CustomerPayment::PENDIENTE ? $pendingAction : null,
            'acreditado_at' => $row['pago_acreditado_at'] ?? null,
            'imputado' => Money::toDecimal((int) $row['imputado_minor']),
            'disponible' => $state === CustomerPayment::ANULADO ? 0.0 : Money::toDecimal($amount - (int) $row['imputado_minor']),
            'banco' => $row['banco'],
            'cuenta_destino' => $row['cuenta_destino'],
            'titular' => $row['titular'],
            'fecha_transferencia' => $row['fecha_transferencia'],
            'referencia' => $row['referencia'],
            'estado_verificacion' => $row['estado_verificacion'],
            'verification_label' => match ((string) ($row['estado_verificacion'] ?? '')) {
                'VERIFICADA' => 'Verificada',
                'CONCILIADA' => 'Conciliada',
                'RECHAZADA' => 'Rechazada',
                '' => null,
                default => 'Verificación pendiente',
            },
            'observaciones' => $row['observaciones'],
            'cheque' => $row['cheque_numero'] === null ? null : [
                'estado' => $row['cheque_estado'],
                'estado_label' => match ((string) $row['cheque_estado']) {
                    'EN_CARTERA' => 'En cartera',
                    'DEPOSITADO' => 'Depositado',
                    'ENDOSADO' => 'Endosado',
                    'ACREDITADO' => 'Acreditado',
                    'RECHAZADO' => 'Rechazado',
                    'ANULADO' => 'Anulado',
                    default => (string) $row['cheque_estado'],
                },
                'tipo' => $row['cheque_tipo'],
                'numero' => $row['cheque_numero'],
                'banco' => $row['cheque_banco'],
                'librador' => $row['cheque_librador'],
                'cuit' => $row['cheque_cuit'],
                'fecha_emision' => $row['cheque_fecha_emision'],
                'fecha_pago' => $row['cheque_fecha_pago'],
                'fecha_recepcion' => $row['cheque_fecha_recepcion'],
            ],
        ];
    }

    /** @return list<array<string,mixed>> lo que el borrador pide imputar */
    private function draftImputations(int $companyId, int $receiptId): array
    {
        $rows = $this->database->table('cliente_recibo_imputaciones i')
            ->select('i.id, i.cargo_id, i.moneda, i.importe_original, i.estado, cg.documento_tipo, cg.documento_numero, cg.documento_fecha, cg.modalidad, cg.viaje_id')
            ->join('cliente_cc_cargos cg', 'cg.empresa_id = i.empresa_id AND cg.id = i.cargo_id')
            ->where('i.empresa_id', $companyId)
            ->where('i.recibo_id', $receiptId)
            ->orderBy('i.id', 'ASC')
            ->get()->getResultArray();

        return array_map(fn (array $row): array => $this->imputationRow($row, null), $rows);
    }

    /**
     * Imputaciones económicas de los cobros del recibo, con su diferencia de cambio.
     *
     * @param list<int> $paymentIds
     * @return list<array<string,mixed>>
     */
    private function paymentImputations(int $companyId, array $paymentIds): array
    {
        if ($paymentIds === []) {
            return [];
        }
        $rows = $this->database->table('cliente_cc_imputaciones i')
            ->select('i.id, i.pago_id, i.cargo_id, i.moneda, i.importe_original, i.diferencia_cambio, i.estado, cg.documento_tipo, cg.documento_numero, cg.documento_fecha, cg.modalidad, cg.viaje_id')
            ->join('cliente_cc_cargos cg', 'cg.empresa_id = i.empresa_id AND cg.id = i.cargo_id')
            ->where('i.empresa_id', $companyId)
            ->whereIn('i.pago_id', $paymentIds)
            ->orderBy('i.id', 'ASC')
            ->get()->getResultArray();

        return array_map(fn (array $row): array => $this->imputationRow($row, (float) $row['diferencia_cambio']), $rows);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function imputationRow(array $row, ?float $difference): array
    {
        return [
            'id' => (int) $row['id'],
            'pago_id' => isset($row['pago_id']) ? (int) $row['pago_id'] : null,
            'cargo_id' => (int) $row['cargo_id'],
            'moneda' => (string) $row['moneda'],
            'importe_original' => round((float) $row['importe_original'], 4),
            'diferencia_cambio' => $difference,
            'estado' => (string) $row['estado'],
            'estado_label' => match ((string) $row['estado']) {
                'VIGENTE', 'APLICADA' => 'Vigente',
                'PENDIENTE' => 'Se aplica al confirmar',
                default => 'Anulada',
            },
            'documento' => $this->chargeDocument($row),
            'documento_fecha' => $row['documento_fecha'],
            'modalidad' => $row['modalidad'],
            'modalidad_label' => CustomerCharge::LABELS[(string) $row['modalidad']] ?? (string) $row['modalidad'],
            'viaje_id' => $row['viaje_id'] === null ? null : (int) $row['viaje_id'],
        ];
    }

    /**
     * Documentos de deuda vigentes con saldo, en su moneda (#588), para el formulario.
     *
     * @return list<array<string,mixed>>
     */
    private function pendingDocuments(int $companyId, int $customerId): array
    {
        $documents = (new CodeIgniterCustomerPaymentReadModel($this->database))->customerDocuments($companyId, $customerId);

        return array_values(array_filter(
            $documents,
            static fn (array $document): bool => ! $document['anulado'] && $document['sentido'] === CustomerCharge::DEBE && (float) $document['saldo_pendiente'] > 0,
        ));
    }

    private function receiptHistory(int $companyId, int $receiptId): array
    {
        if (! $this->database->tableExists('auditoria')) {
            return [];
        }
        $labels = [
            'cliente_recibo.registrado' => 'Recibo registrado',
            'cliente_recibo.confirmado' => 'Recibo confirmado y numerado',
            'cliente_recibo.anulado' => 'Recibo anulado',
            'cliente_recibo.medio_acreditado' => 'Medio de pago acreditado',
            'cliente_recibo.pago_imputado' => 'Pago imputado a documentos',
            'cliente_recibo.adjunto_agregado' => 'Comprobante adjuntado',
            'cliente_recibo.borrador_descartado' => 'Borrador descartado',
        ];
        $rows = $this->database->query(
            'SELECT a.accion, a.fecha, a.motivo, u.nombre AS usuario'
            . ' FROM ' . $this->table('auditoria') . ' a'
            . ' LEFT JOIN ' . $this->table('usuarios') . ' u ON u.id = a.actor_usuario_id'
            . ' WHERE a.empresa_id = ? AND ('
            . " (a.entidad = 'cliente_recibos' AND a.entidad_id = ?)"
            . " OR (a.entidad = 'cliente_recibo_medios' AND a.entidad_id IN (SELECT CAST(m.id AS CHAR) FROM " . $this->table('cliente_recibo_medios') . ' m WHERE m.empresa_id = ? AND m.recibo_id = ?))'
            . " OR (a.entidad = 'cliente_recibo_adjuntos' AND a.entidad_id IN (SELECT CAST(ad.id AS CHAR) FROM " . $this->table('cliente_recibo_adjuntos') . ' ad WHERE ad.empresa_id = ? AND ad.recibo_id = ?))'
            . ') ORDER BY a.fecha ASC, a.id ASC',
            [$companyId, (string) $receiptId, $companyId, $receiptId, $companyId, $receiptId],
        )->getResultArray();

        return array_map(static fn (array $row): array => [
            'accion' => (string) $row['accion'],
            'accion_label' => $labels[(string) $row['accion']] ?? (string) $row['accion'],
            'fecha' => (string) $row['fecha'],
            'usuario' => $row['usuario'],
            'motivo' => $row['motivo'],
        ], $rows);
    }

    private function existsInstrument(string $column, string $value): string
    {
        return 'EXISTS (SELECT 1 FROM ' . $this->table('cliente_recibo_medios') . ' mx'
            . ' WHERE mx.empresa_id = r.empresa_id AND mx.recibo_id = r.id AND mx.' . $column . " = '"
            . $this->database->escapeString($value) . "')";
    }

    /** @param array<string,mixed> $row */
    private function chargeDocument(array $row): string
    {
        $modality = CustomerCharge::LABELS[(string) ($row['modalidad'] ?? '')] ?? (string) ($row['modalidad'] ?? 'Cargo');
        $number = trim((string) ($row['documento_numero'] ?? ''));

        return $number === '' ? $modality : ($modality . ' ' . $number);
    }

    /** @param array<string,mixed> $row */
    private function displayNumber(array $row): string
    {
        return ($row['numero'] ?? null) === null
            ? 'Borrador'
            : (string) $row['serie'] . '-' . str_pad((string) $row['numero'], 6, '0', STR_PAD_LEFT);
    }

    private function table(string $name): string
    {
        return $this->database->prefixTable($name);
    }
}
