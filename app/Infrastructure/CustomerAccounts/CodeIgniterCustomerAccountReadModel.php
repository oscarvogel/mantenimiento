<?php

declare(strict_types=1);

namespace App\Infrastructure\CustomerAccounts;

use App\Application\CustomerAccounts\Port\CustomerAccountReadModel;
use App\Domain\CustomerAccounts\CustomerCharge;
use CodeIgniter\Database\BaseConnection;

/**
 * Consultas de la cuenta corriente. El saldo siempre se deriva del libro
 * (Debe − Haber); no se lee de un campo guardado.
 */
final class CodeIgniterCustomerAccountReadModel implements CustomerAccountReadModel
{
    private const QUEUE_LIMIT = 300;

    private ?bool $hasInvoiceTables = null;

    private const STATUS_LABELS = [
        'PENDIENTE' => 'Pendiente de formalizar',
        'SIN_CLIENTE' => 'Sin cliente',
        'FORMALIZADO' => 'Formalizado',
        'NO_COBRABLE' => 'No cobrable',
    ];

    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function commercialClosingQueue(int $companyId, ?array $branchIds, string $status, ?string $search): array
    {
        [$from, $binds] = $this->queueFrom($companyId, $branchIds);
        $statusSql = $this->statusExpression();

        $counts = array_fill_keys(array_keys(self::STATUS_LABELS), 0);
        $countRows = $this->database->query(
            'SELECT estado_comercial, COUNT(*) AS total FROM (SELECT ' . $statusSql . ' AS estado_comercial ' . $from . ') q GROUP BY estado_comercial',
            $binds,
        )->getResultArray();
        foreach ($countRows as $row) {
            $counts[(string) $row['estado_comercial']] = (int) $row['total'];
        }

        $where = ' AND ' . $statusSql . ' = ?';
        $rowBinds = [...$binds, $status];
        if ($search !== null) {
            $like = '%' . $this->database->escapeLikeString($search) . '%';
            $where .= " AND (c.nombre LIKE ? ESCAPE '!' OR t.origen LIKE ? ESCAPE '!' OR t.destino LIKE ? ESCAPE '!' OR CAST(v.numero AS CHAR) = ?)";
            $rowBinds = [...$rowBinds, $like, $like, $like, $search];
        }
        $order = $status === 'PENDIENTE' || $status === 'SIN_CLIENTE'
            ? ' ORDER BY v.fecha_regreso_real ASC, v.numero ASC, t.orden ASC'
            : ' ORDER BY v.fecha_regreso_real DESC, v.numero DESC, t.orden ASC';

        $rows = $this->database->query(
            'SELECT ' . $this->queueSelect($statusSql)
            . $from . $where . $order . ' LIMIT ' . self::QUEUE_LIMIT,
            $rowBinds,
        )->getResultArray();

        return [
            'rows' => array_map(fn (array $row): array => $this->queueRow($row), $rows),
            'counts' => $counts,
            'limit' => self::QUEUE_LIMIT,
        ];
    }

    public function tripLegs(int $companyId, ?array $branchIds, int $tripId): array
    {
        [$from, $binds] = $this->queueFrom($companyId, $branchIds, $tripId);
        $statusSql = $this->statusExpression();
        $rows = $this->database->query(
            'SELECT ' . $this->queueSelect($statusSql)
            . $from . ' ORDER BY t.orden ASC, t.id ASC',
            $binds,
        )->getResultArray();

        $legs = [];
        foreach ($rows as $row) {
            $mapped = $this->queueRow($row);
            $legs[$mapped['tramo_id']] = $mapped;
        }

        return $legs;
    }

    public function customerBalances(int $companyId, ?string $search, ?string $currency, int $page, int $perPage): array
    {
        $perPage = max(1, $perPage);
        $customerIds = $this->matchingCustomerIds($companyId, $search, $currency);
        $total = count($customerIds);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $pageIds = array_slice($customerIds, ($page - 1) * $perPage, $perPage);

        $rows = [];
        if ($pageIds !== []) {
            $clients = $this->database->table('clientes')
                ->select('id, nombre, identificacion_fiscal')
                ->where('empresa_id', $companyId)
                ->whereIn('id', $pageIds)
                ->get()
                ->getResultArray();
            $clientsById = [];
            foreach ($clients as $client) {
                $clientsById[(int) $client['id']] = $client;
            }

            $balances = $this->balancesByCurrency($companyId, $pageIds);
            $forecasts = $this->forecastsByCustomer($companyId, $pageIds);
            $unvalued = $this->unvaluedLegsByCustomer($companyId, $pageIds);
            foreach ($pageIds as $customerId) {
                $client = $clientsById[$customerId] ?? null;
                if ($client === null) {
                    continue;
                }
                $rows[] = $this->balanceRow($client, $balances[$customerId] ?? []) + [
                    'previsto' => $this->forecastSummary($forecasts[$customerId] ?? []),
                    'sin_valorizar' => $unvalued[$customerId] ?? 0,
                ];
            }
        }

        $totals = $this->totalsOf($companyId, $customerIds);
        $totals['previsto'] = $this->forecastSummary($this->forecastsByCustomer($companyId, $customerIds, true)[0] ?? []);
        $totals['sin_valorizar'] = array_sum($this->unvaluedLegsByCustomer($companyId, $customerIds));

        return [
            'rows' => $rows,
            'totals' => $totals,
            'pagination' => [
                'page' => $page,
                'perPage' => $perPage,
                'total' => $total,
                'pages' => $pages,
                'from' => $total === 0 ? 0 : (($page - 1) * $perPage) + 1,
                'to' => min($page * $perPage, $total),
            ],
        ];
    }

    /**
     * Clientes con movimientos o con deuda prevista (#589), con el filtro de
     * búsqueda y de moneda.
     *
     * @return list<int>
     */
    private function matchingCustomerIds(int $companyId, ?string $search, ?string $currency): array
    {
        $movements = $this->table('cliente_cc_movimientos');
        $forecasts = $this->table('cliente_cc_previstos');
        $builder = $this->database->table('clientes c')
            ->select('c.id')
            ->where('c.empresa_id', $companyId)
            ->where('c.deleted_at', null);
        $currencyFilter = $currency === null ? '' : ' AND x.moneda = ' . $this->database->escape($currency);
        $builder->where(
            '(EXISTS (SELECT 1 FROM ' . $movements . ' x WHERE x.empresa_id = c.empresa_id AND x.cliente_id = c.id' . $currencyFilter . ')'
            . ' OR EXISTS (SELECT 1 FROM ' . $forecasts . " x WHERE x.empresa_id = c.empresa_id AND x.cliente_id = c.id AND x.estado = 'VIGENTE'" . $currencyFilter . '))',
            null,
            false,
        );
        if ($search !== null) {
            $builder->groupStart()->like('c.nombre', $search)->orLike('c.identificacion_fiscal', $search)->groupEnd();
        }

        return array_map(
            static fn (array $row): int => (int) $row['id'],
            $builder->orderBy('c.nombre', 'ASC')->get()->getResultArray(),
        );
    }

    /**
     * Saldo por moneda de los clientes indicados.
     *
     * @param list<int> $customerIds
     * @return array<int,array<string,array<string,mixed>>>
     */
    private function balancesByCurrency(int $companyId, array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $rows = $this->database->table('cliente_cc_movimientos m')
            ->select('m.cliente_id, m.moneda,'
                . ' SUM(COALESCE(m.debe_original, 0)) AS debe_original,'
                . ' SUM(COALESCE(m.haber_original, 0)) AS haber_original,'
                . ' SUM(m.debe_ars) AS debe_ars, SUM(m.haber_ars) AS haber_ars,'
                . ' MAX(m.fecha) AS ultimo_movimiento, COUNT(m.id) AS movimientos')
            ->where('m.empresa_id', $companyId)
            ->whereIn('m.cliente_id', $customerIds)
            ->groupBy('m.cliente_id, m.moneda')
            ->get()
            ->getResultArray();

        $balances = [];
        foreach ($rows as $row) {
            $balances[(int) $row['cliente_id']][(string) $row['moneda']] = $row;
        }

        return $balances;
    }

    /**
     * @param array<string,mixed> $client
     * @param array<string,array<string,mixed>> $byCurrency
     * @return array<string,mixed>
     */
    private function balanceRow(array $client, array $byCurrency): array
    {
        $currencies = [];
        $debe = 0.0;
        $haber = 0.0;
        $ultimo = null;
        $movimientos = 0;

        foreach ($byCurrency as $currency => $row) {
            $saldoOriginal = round((float) $row['debe_original'] - (float) $row['haber_original'], 4);
            $saldoArs = round((float) $row['debe_ars'] - (float) $row['haber_ars'], 4);
            $currencies[$currency] = [
                'moneda' => $currency,
                'saldo_original' => $saldoOriginal,
                'pendiente' => $saldoOriginal > 0 ? $saldoOriginal : 0.0,
                'a_favor' => $saldoOriginal < 0 ? round(-$saldoOriginal, 4) : 0.0,
                'saldo_ars' => $saldoArs,
            ];
            $debe += (float) $row['debe_ars'];
            $haber += (float) $row['haber_ars'];
            $movimientos += (int) $row['movimientos'];
            if ($ultimo === null || (string) $row['ultimo_movimiento'] > $ultimo) {
                $ultimo = (string) $row['ultimo_movimiento'];
            }
        }
        ksort($currencies);

        return [
            'id' => (int) $client['id'],
            'nombre' => (string) $client['nombre'],
            'identificacion_fiscal' => $client['identificacion_fiscal'],
            'debe_ars' => round($debe, 2),
            'haber_ars' => round($haber, 2),
            'saldo_ars' => round($debe - $haber, 2),
            'balances' => $currencies,
            'monedas' => array_keys($currencies),
            'ultimo_movimiento' => $ultimo,
            'movimientos' => $movimientos,
        ];
    }

    /**
     * Deuda prevista vigente (#589) por cliente y moneda. Con `$together` suma
     * todos los clientes bajo la clave 0 (totales del listado).
     *
     * @param list<int> $customerIds
     * @return array<int,array<string,array{importe:float,importe_ars:float,tramos:int,sin_cotizacion:int}>>
     */
    private function forecastsByCustomer(int $companyId, array $customerIds, bool $together = false): array
    {
        if ($customerIds === []) {
            return [];
        }

        $rows = $this->database->table('cliente_cc_previstos p')
            ->select(($together ? '0 AS cliente_id' : 'p.cliente_id') . ', p.moneda,'
                . ' SUM(p.importe_original) AS importe, SUM(COALESCE(p.importe_ars, 0)) AS importe_ars,'
                . ' COUNT(p.id) AS tramos, SUM(CASE WHEN p.importe_ars IS NULL THEN 1 ELSE 0 END) AS sin_cotizacion', false)
            ->where('p.empresa_id', $companyId)
            ->where('p.estado', 'VIGENTE')
            ->whereIn('p.cliente_id', $customerIds)
            ->groupBy($together ? 'p.moneda' : 'p.cliente_id, p.moneda')
            ->get()
            ->getResultArray();

        $forecasts = [];
        foreach ($rows as $row) {
            $forecasts[(int) $row['cliente_id']][(string) $row['moneda']] = [
                'importe' => round((float) $row['importe'], 4),
                'importe_ars' => round((float) $row['importe_ars'], 2),
                'tramos' => (int) $row['tramos'],
                'sin_cotizacion' => (int) $row['sin_cotizacion'],
            ];
        }

        return $forecasts;
    }

    /**
     * Resumen del previsto: por moneda y su equivalente estimado en pesos. Si
     * algún tramo en otra moneda no tiene cotización, el consolidado no se
     * informa como completo.
     *
     * @param array<string,array{importe:float,importe_ars:float,tramos:int,sin_cotizacion:int}> $byCurrency
     * @return array<string,mixed>
     */
    private function forecastSummary(array $byCurrency): array
    {
        ksort($byCurrency);
        $ars = 0.0;
        $tramos = 0;
        $missing = [];
        $currencies = [];
        foreach ($byCurrency as $currency => $row) {
            $ars += $row['importe_ars'];
            $tramos += $row['tramos'];
            if ($row['sin_cotizacion'] > 0) {
                $missing[] = (string) $currency;
            }
            $currencies[$currency] = ['moneda' => (string) $currency, 'importe' => $row['importe'], 'tramos' => $row['tramos']];
        }

        return [
            'currencies' => $currencies,
            'tramos' => $tramos,
            'ars' => $missing === [] ? round($ars, 2) : null,
            'ars_parcial' => $missing === [] ? null : round($ars, 2),
            'monedas_sin_cotizacion' => $missing,
        ];
    }

    /**
     * Tramos vigentes con cliente y sin flete de facturación, de viajes que no
     * están cancelados: todavía no se puede prever cuánto se le cobra.
     *
     * @param list<int> $customerIds
     * @return array<int,int>
     */
    private function unvaluedLegsByCustomer(int $companyId, array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $rows = $this->database->table('viaje_operativo_tramos t')
            ->select('t.cliente_id, COUNT(t.id) AS tramos')
            ->join('viajes_operativos v', 'v.id = t.viaje_id AND v.empresa_id = t.empresa_id')
            ->where('t.empresa_id', $companyId)
            ->where('t.anulado_at', null)
            ->where('t.flete_facturacion', null)
            ->where('v.estado !=', 'CANCELADO')
            ->whereIn('t.cliente_id', $customerIds)
            ->groupBy('t.cliente_id')
            ->get()
            ->getResultArray();

        $unvalued = [];
        foreach ($rows as $row) {
            $unvalued[(int) $row['cliente_id']] = (int) $row['tramos'];
        }

        return $unvalued;
    }

    /**
     * Totales del conjunto filtrado, no solo de la página.
     *
     * @param list<int> $customerIds
     * @return array{debe_ars:float,haber_ars:float,saldo_ars:float,currencies:array<string,array<string,mixed>>}
     */
    private function totalsOf(int $companyId, array $customerIds): array
    {
        if ($customerIds === []) {
            return ['debe_ars' => 0.0, 'haber_ars' => 0.0, 'saldo_ars' => 0.0, 'currencies' => []];
        }

        $row = $this->database->table('cliente_cc_movimientos m')
            ->select('SUM(m.debe_ars) AS debe_ars, SUM(m.haber_ars) AS haber_ars')
            ->where('m.empresa_id', $companyId)
            ->whereIn('m.cliente_id', $customerIds)
            ->get()
            ->getRowArray();

        $debe = round((float) ($row['debe_ars'] ?? 0), 2);
        $haber = round((float) ($row['haber_ars'] ?? 0), 2);

        $byCurrency = $this->database->table('cliente_cc_movimientos m')
            ->select('m.moneda,'
                . ' SUM(COALESCE(m.debe_original, 0)) AS debe_original,'
                . ' SUM(COALESCE(m.haber_original, 0)) AS haber_original')
            ->where('m.empresa_id', $companyId)
            ->whereIn('m.cliente_id', $customerIds)
            ->groupBy('m.moneda')
            ->get()
            ->getResultArray();

        $currencies = [];
        foreach ($byCurrency as $currency) {
            $saldo = round((float) $currency['debe_original'] - (float) $currency['haber_original'], 4);
            $currencies[(string) $currency['moneda']] = [
                'moneda' => (string) $currency['moneda'],
                'saldo_original' => $saldo,
                'pendiente' => $saldo > 0 ? $saldo : 0.0,
                'a_favor' => $saldo < 0 ? round(-$saldo, 4) : 0.0,
            ];
        }
        ksort($currencies);

        return [
            'debe_ars' => $debe,
            'haber_ars' => $haber,
            'saldo_ars' => round($debe - $haber, 2),
            'currencies' => $currencies,
        ];
    }

    public function customerStatement(int $companyId, int $customerId): ?array
    {
        $customer = $this->database->table('clientes')
            ->select('id, nombre, identificacion_fiscal, email, telefono')
            ->where('empresa_id', $companyId)
            ->where('id', $customerId)
            ->get()->getRowArray();
        if ($customer === null) {
            return null;
        }

        // El número de recibo llega por el cobro: cada medio de un recibo es un
        // cobro de #588 (`cliente_cc_pagos.recibo_id`).
        $hasReceipts = $this->database->tableExists('cliente_recibos');
        $builder = $this->database->table('cliente_cc_movimientos m')
            ->select('m.id, m.fecha, m.tipo, m.cargo_id, m.debe_ars, m.haber_ars, m.descripcion, m.created_at,'
                . ' m.moneda, m.debe_original, m.haber_original, m.cotizacion, m.cotizacion_fecha, m.cotizacion_fuente, m.pago_id, m.imputacion_id,'
                . ' cg.modalidad, cg.documento_tipo, cg.documento_numero, cg.importe_original, cg.moneda AS cargo_moneda, cg.cotizacion AS cargo_cotizacion, cg.cotizacion_fecha AS cargo_cotizacion_fecha, cg.cotizacion_fuente AS cargo_cotizacion_fuente,'
                . ' cg.estado AS cargo_estado, cg.viaje_id, u.nombre AS usuario,'
                . ($hasReceipts
                    ? ' pg.recibo_id, rc.serie AS recibo_serie, rc.numero AS recibo_numero, rc.estado AS recibo_estado'
                    : ' NULL AS recibo_id, NULL AS recibo_serie, NULL AS recibo_numero, NULL AS recibo_estado'))
            ->join('cliente_cc_cargos cg', 'cg.empresa_id = m.empresa_id AND cg.id = m.cargo_id', 'left')
            ->join('usuarios u', 'u.id = m.created_by', 'left')
            ->where('m.empresa_id', $companyId)
            ->where('m.cliente_id', $customerId)
            ->orderBy('m.fecha', 'ASC')
            ->orderBy('m.id', 'ASC');
        if ($hasReceipts) {
            $builder->join('cliente_cc_pagos pg', 'pg.empresa_id = m.empresa_id AND pg.id = m.pago_id', 'left')
                ->join('cliente_recibos rc', 'rc.empresa_id = pg.empresa_id AND rc.id = pg.recibo_id', 'left');
        }
        $movements = $builder->get()->getResultArray();

        $balance = 0.0;
        $debit = 0.0;
        $credit = 0.0;
        $rows = [];
        $byCurrency = [];
        foreach ($movements as $row) {
            $rowDebit = round((float) $row['debe_ars'], 2);
            $rowCredit = round((float) $row['haber_ars'], 2);
            $debit = round($debit + $rowDebit, 2);
            $credit = round($credit + $rowCredit, 2);
            $balance = round($balance + $rowDebit - $rowCredit, 2);

            $currency = strtoupper((string) ($row['moneda'] ?? $row['cargo_moneda'] ?? 'ARS'));
            $byCurrency[$currency] ??= ['debe' => 0.0, 'haber' => 0.0, 'debe_ars' => 0.0, 'haber_ars' => 0.0];
            $byCurrency[$currency]['debe'] += (float) ($row['debe_original'] ?? 0);
            $byCurrency[$currency]['haber'] += (float) ($row['haber_original'] ?? 0);
            $byCurrency[$currency]['debe_ars'] += $rowDebit;
            $byCurrency[$currency]['haber_ars'] += $rowCredit;

            $rows[] = [
                'id' => (int) $row['id'],
                'fecha' => $row['fecha'],
                'tipo' => $row['tipo'],
                'tipo_label' => match ($row['tipo']) {
                    'CARGO' => CustomerCharge::LABELS[$row['modalidad']] ?? 'Cargo',
                    'SALDO_INICIAL' => 'Saldo inicial',
                    'ANULACION' => 'Anulación de cargo',
                    'COBRO' => $row['recibo_id'] === null ? 'Cobro' : 'Cobro de recibo',
                    'ANULACION_COBRO' => $row['recibo_id'] === null ? 'Anulación de cobro' : 'Anulación de recibo',
                    'DIFERENCIA_CAMBIO' => 'Diferencia de cambio',
                    'REVERSION_DIFERENCIA_CAMBIO' => 'Reversión de diferencia de cambio',
                    default => (string) $row['tipo'],
                },
                'descripcion' => $row['descripcion'],
                'cargo_id' => $row['cargo_id'] === null ? null : (int) $row['cargo_id'],
                'cargo_vigente' => $row['tipo'] !== 'ANULACION' && $row['cargo_estado'] === 'VIGENTE',
                'cargo_anulado' => $row['cargo_estado'] === 'ANULADO',
                'pago_id' => $row['pago_id'] === null ? null : (int) $row['pago_id'],
                'imputacion_id' => $row['imputacion_id'] === null ? null : (int) $row['imputacion_id'],
                'recibo_id' => $row['recibo_id'] === null ? null : (int) $row['recibo_id'],
                'recibo_numero_visible' => $row['recibo_numero'] === null
                    ? null
                    : (string) $row['recibo_serie'] . '-' . str_pad((string) $row['recibo_numero'], 6, '0', STR_PAD_LEFT),
                'recibo_estado' => $row['recibo_estado'],
                'viaje_id' => $row['viaje_id'] === null ? null : (int) $row['viaje_id'],
                'documento_tipo' => $row['documento_tipo'],
                'documento_numero' => $row['documento_numero'],
                'importe_original' => $row['importe_original'] === null ? null : (float) $row['importe_original'],
                'moneda' => $currency,
                'debe_original' => round((float) ($row['debe_original'] ?? 0), 4),
                'haber_original' => round((float) ($row['haber_original'] ?? 0), 4),
                'cotizacion' => $row['cotizacion'] === null ? null : (float) $row['cotizacion'],
                'cotizacion_fecha' => $row['cotizacion_fecha'],
                'cotizacion_fuente' => $row['cotizacion_fuente'],
                'debe_ars' => $rowDebit,
                'haber_ars' => $rowCredit,
                'saldo_ars' => $balance,
                'usuario' => $row['usuario'],
            ];
        }

        $balances = [];
        foreach ($byCurrency as $currency => $totals) {
            $saldoOriginal = round($totals['debe'] - $totals['haber'], 4);
            $balances[$currency] = [
                'moneda' => $currency,
                'saldo_original' => $saldoOriginal,
                'pendiente' => $saldoOriginal > 0 ? $saldoOriginal : 0.0,
                'a_favor' => $saldoOriginal < 0 ? round(-$saldoOriginal, 4) : 0.0,
                'saldo_ars' => round($totals['debe_ars'] - $totals['haber_ars'], 2),
            ];
        }
        ksort($balances);

        $hasOpening = $this->database->table('cliente_cc_cargos')
            ->where('empresa_id', $companyId)
            ->where('clave_vigente', 'SALDO_INICIAL:' . $customerId)
            ->countAllResults() > 0;

        return [
            'customer' => [
                'id' => (int) $customer['id'],
                'nombre' => (string) $customer['nombre'],
                'identificacion_fiscal' => $customer['identificacion_fiscal'],
                'email' => $customer['email'],
                'telefono' => $customer['telefono'],
            ],
            'movements' => $rows,
            'balances' => $balances,
            'totals' => ['debe_ars' => $debit, 'haber_ars' => $credit, 'saldo_ars' => $balance],
            'hasOpeningBalance' => $hasOpening,
            'forecast' => $this->customerForecast($companyId, $customerId),
        ];
    }

    /**
     * Deuda prevista del cliente (#589): aparte del saldo, porque todavía no es
     * exigible. Lista los tramos que la componen y los que tienen cliente pero
     * todavía no tienen flete.
     *
     * @return array<string,mixed>
     */
    private function customerForecast(int $companyId, int $customerId): array
    {
        $legs = $this->database->table('cliente_cc_previstos p')
            ->select('p.id, p.viaje_id, p.tramo_id, p.moneda, p.importe_original, p.cotizacion, p.importe_ars, p.created_at,'
                . ' v.numero AS viaje_numero, v.estado AS viaje_estado, t.origen, t.destino, t.fecha_inicio, t.fecha_fin')
            ->join('viajes_operativos v', 'v.id = p.viaje_id AND v.empresa_id = p.empresa_id')
            ->join('viaje_operativo_tramos t', 't.id = p.tramo_id AND t.empresa_id = p.empresa_id')
            ->where('p.empresa_id', $companyId)
            ->where('p.cliente_id', $customerId)
            ->where('p.estado', 'VIGENTE')
            ->orderBy('v.numero', 'ASC')
            ->orderBy('t.id', 'ASC')
            ->get()
            ->getResultArray();

        $unvalued = $this->database->table('viaje_operativo_tramos t')
            ->select('t.id AS tramo_id, t.viaje_id, v.numero AS viaje_numero, v.estado AS viaje_estado, t.origen, t.destino, t.fecha_inicio, t.fecha_fin')
            ->join('viajes_operativos v', 'v.id = t.viaje_id AND v.empresa_id = t.empresa_id')
            ->where('t.empresa_id', $companyId)
            ->where('t.cliente_id', $customerId)
            ->where('t.anulado_at', null)
            ->where('t.flete_facturacion', null)
            ->where('v.estado !=', 'CANCELADO')
            ->orderBy('v.numero', 'ASC')
            ->orderBy('t.id', 'ASC')
            ->get()
            ->getResultArray();

        $excepted = $this->database->table('cliente_cc_previstos_excepciones e')
            ->select('e.viaje_id, v.numero AS viaje_numero, e.motivo, e.created_at')
            ->join('viajes_operativos v', 'v.id = e.viaje_id AND v.empresa_id = e.empresa_id')
            ->where('e.empresa_id', $companyId)
            ->where('e.estado', 'VIGENTE')
            ->where('EXISTS (SELECT 1 FROM ' . $this->table('viaje_operativo_tramos') . ' te WHERE te.empresa_id = e.empresa_id AND te.viaje_id = e.viaje_id'
                . ' AND te.anulado_at IS NULL AND te.cliente_id = ' . $customerId . ')', null, false)
            ->orderBy('v.numero', 'ASC')
            ->get()
            ->getResultArray();

        return [
            'excepted' => array_map(static fn (array $row): array => [
                'viaje_id' => (int) $row['viaje_id'],
                'viaje_numero' => (int) $row['viaje_numero'],
                'motivo' => (string) $row['motivo'],
                'desde' => $row['created_at'],
            ], $excepted),
            'summary' => $this->forecastSummary($this->forecastsByCustomer($companyId, [$customerId])[$customerId] ?? []),
            'legs' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'viaje_id' => (int) $row['viaje_id'],
                'viaje_numero' => (int) $row['viaje_numero'],
                'viaje_estado' => (string) $row['viaje_estado'],
                'tramo_id' => (int) $row['tramo_id'],
                'origen' => $row['origen'],
                'destino' => $row['destino'],
                'fecha_inicio' => $row['fecha_inicio'],
                'fecha_fin' => $row['fecha_fin'],
                'moneda' => (string) $row['moneda'],
                'importe' => round((float) $row['importe_original'], 4),
                'cotizacion' => $row['cotizacion'] === null ? null : (float) $row['cotizacion'],
                'importe_ars' => $row['importe_ars'] === null ? null : round((float) $row['importe_ars'], 2),
                'desde' => $row['created_at'],
            ], $legs),
            'unvalued' => array_map(static fn (array $row): array => [
                'tramo_id' => (int) $row['tramo_id'],
                'viaje_id' => (int) $row['viaje_id'],
                'viaje_numero' => (int) $row['viaje_numero'],
                'viaje_estado' => (string) $row['viaje_estado'],
                'origen' => $row['origen'],
                'destino' => $row['destino'],
                'fecha_inicio' => $row['fecha_inicio'],
                'fecha_fin' => $row['fecha_fin'],
            ], $unvalued),
        ];
    }

    public function customerOptions(int $companyId): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'nombre' => (string) $row['nombre']],
            $this->database->table('clientes')
                ->select('id, nombre')
                ->where('empresa_id', $companyId)
                ->where('activo', 1)
                ->where('deleted_at', null)
                ->orderBy('nombre', 'ASC')
                ->limit(3000)
                ->get()->getResultArray(),
        );
    }

    /** Columnas de la fila de cierre comercial, compartidas por la cola y el panel del viaje. */
    private function queueSelect(string $statusSql): string
    {
        $invoiceSelect = $this->hasInvoiceTables()
            ? ', cv.importe_facturado AS ce_importe_neto_tramo, ce.id AS ce_comprobante_id,'
                . ' ce.tipo_comprobante AS ce_tipo_comprobante, ce.punto_venta AS ce_punto_venta,'
                . ' ce.numero AS ce_numero, ce.fecha AS ce_fecha, ce.moneda AS ce_moneda,'
                . ' ce.cotizacion AS ce_cotizacion, ce.imp_total AS ce_imp_total,'
                . ' (SELECT SUM(cv2.importe_facturado) FROM ' . $this->table('comprobantes_venta_viajes') . ' cv2'
                . ' WHERE cv2.empresa_id = cv.empresa_id AND cv2.comprobante_id = cv.comprobante_id) AS ce_importe_neto_total'
            : '';

        return 't.id AS tramo_id, t.orden, t.origen, t.destino, t.cliente_id, c.nombre AS cliente,'
            . ' t.moneda, t.cotizacion, t.flete_facturacion, t.flete_facturacion_ars, t.fecha_inicio, t.fecha_fin,'
            . ' v.id AS viaje_id, v.numero, v.fecha_regreso_real, s.nombre AS sucursal,'
            . ' cg.id AS cargo_id, cg.modalidad, cg.documento_tipo, cg.documento_numero, cg.documento_fecha,'
            . ' cg.importe_original AS cargo_importe, cg.moneda AS cargo_moneda, cg.cotizacion AS cargo_cotizacion, cg.importe_ars AS cargo_ars,'
            . ' nc.motivo AS motivo_no_cobrable' . $invoiceSelect
            . ', ' . $statusSql . ' AS estado_comercial ';
    }

    /**
     * @param list<int>|null $branchIds
     * @return array{0:string,1:list<mixed>}
     */
    private function queueFrom(int $companyId, ?array $branchIds, ?int $tripId = null): array
    {
        $sql = ' FROM ' . $this->table('viaje_operativo_tramos') . ' t'
            . ' JOIN ' . $this->table('viajes_operativos') . " v ON v.id = t.viaje_id AND v.empresa_id = t.empresa_id AND v.estado = 'FINALIZADO'"
            . ' LEFT JOIN ' . $this->table('sucursales') . ' s ON s.id = v.sucursal_id'
            . ' LEFT JOIN ' . $this->table('clientes') . ' c ON c.empresa_id = t.empresa_id AND c.id = t.cliente_id'
            . ' LEFT JOIN ' . $this->table('cliente_cc_cargos') . " cg ON cg.empresa_id = t.empresa_id AND cg.tramo_id = t.id AND cg.estado = 'VIGENTE'"
            . ' LEFT JOIN ' . $this->table('cliente_cc_tramos_no_cobrables') . " nc ON nc.empresa_id = t.empresa_id AND nc.tramo_id = t.id AND nc.estado = 'VIGENTE'";
        if ($this->hasInvoiceTables()) {
            $sql .= ' LEFT JOIN ' . $this->table('comprobantes_venta_viajes') . ' cv ON cv.empresa_id = t.empresa_id AND cv.tramo_id = t.id'
                . ' LEFT JOIN ' . $this->table('comprobantes_venta') . " ce ON ce.empresa_id = cv.empresa_id AND ce.id = cv.comprobante_id AND ce.estado = 'AUTORIZADO' AND ce.anulado = 0 AND ce.numero IS NOT NULL";
        }
        $sql .= ' WHERE t.empresa_id = ? AND t.anulado_at IS NULL';
        $binds = [$companyId];
        if ($branchIds !== null) {
            $sql .= ' AND v.sucursal_id IN (' . implode(',', array_fill(0, count($branchIds), '?')) . ')';
            $binds = [...$binds, ...$branchIds];
        }
        if ($tripId !== null) {
            $sql .= ' AND v.id = ?';
            $binds[] = $tripId;
        }

        return [$sql, $binds];
    }

    private function statusExpression(): string
    {
        return "(CASE WHEN cg.id IS NOT NULL THEN 'FORMALIZADO' WHEN nc.id IS NOT NULL THEN 'NO_COBRABLE'"
            . " WHEN t.cliente_id IS NULL THEN 'SIN_CLIENTE' ELSE 'PENDIENTE' END)";
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function queueRow(array $row): array
    {
        $status = (string) $row['estado_comercial'];

        return [
            'tramo_id' => (int) $row['tramo_id'],
            'viaje_id' => (int) $row['viaje_id'],
            'numero' => (int) $row['numero'],
            'orden' => (int) $row['orden'],
            'origen' => $row['origen'],
            'destino' => $row['destino'],
            'cliente_id' => $row['cliente_id'] === null ? null : (int) $row['cliente_id'],
            'cliente' => $row['cliente'],
            'sucursal' => $row['sucursal'],
            'fecha_regreso_real' => $row['fecha_regreso_real'],
            'fecha_inicio' => $row['fecha_inicio'],
            'fecha_fin' => $row['fecha_fin'],
            'moneda' => strtoupper((string) ($row['moneda'] ?? 'ARS')),
            'flete_estimado' => $row['flete_facturacion'] === null ? null : (float) $row['flete_facturacion'],
            'cotizacion_estimada' => $row['cotizacion'] === null ? null : (float) $row['cotizacion'],
            'flete_estimado_ars' => $row['flete_facturacion_ars'] === null ? null : (float) $row['flete_facturacion_ars'],
            'estado_comercial' => $status,
            'estado_comercial_label' => self::STATUS_LABELS[$status] ?? $status,
            'cargo' => $row['cargo_id'] === null ? null : [
                'id' => (int) $row['cargo_id'],
                'modalidad' => $row['modalidad'],
                'modalidad_label' => CustomerCharge::LABELS[$row['modalidad']] ?? $row['modalidad'],
                'documento_tipo' => $row['documento_tipo'],
                'documento_numero' => $row['documento_numero'],
                'documento_fecha' => $row['documento_fecha'],
                'importe' => (float) $row['cargo_importe'],
                'moneda' => $row['cargo_moneda'],
                'cotizacion' => (float) $row['cargo_cotizacion'],
                'importe_ars' => (float) $row['cargo_ars'],
            ],
            'comprobante' => $this->comprobanteFromRow($row),
            'motivo_no_cobrable' => $row['motivo_no_cobrable'],
        ];
    }

    private function hasInvoiceTables(): bool
    {
        return $this->hasInvoiceTables ??= $this->database->tableExists('comprobantes_venta_viajes')
            && $this->database->tableExists('comprobantes_venta');
    }

    /**
     * Comprobante electrónico autorizado vinculado al tramo (#662), o null si
     * no hay vínculo o falta algún dato necesario para formalizar con él.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function comprobanteFromRow(array $row): ?array
    {
        if (! $this->hasInvoiceTables() || ($row['ce_comprobante_id'] ?? null) === null) {
            return null;
        }
        $mapped = AuthorizedInvoiceMapping::map(
            $row['ce_tipo_comprobante'] ?? null,
            $row['ce_punto_venta'] ?? null,
            $row['ce_numero'] ?? null,
            $row['ce_fecha'] ?? null,
            $row['ce_moneda'] ?? null,
            $row['ce_cotizacion'] ?? null,
            $row['ce_imp_total'] ?? null,
        );
        if ($mapped === null) {
            return null;
        }
        $netoTramo = $row['ce_importe_neto_tramo'] ?? null;
        $netoTotal = $row['ce_importe_neto_total'] ?? null;
        if ($netoTramo === null || $netoTotal === null) {
            return null;
        }
        $netoTramo = (float) $netoTramo;
        $netoTotal = (float) $netoTotal;

        return [
            'id' => (int) $row['ce_comprobante_id'],
            'tipo' => $mapped['tipo'],
            'punto_venta' => $mapped['punto_venta'],
            'numero' => $mapped['numero'],
            'numero_documento' => $mapped['numero_documento'],
            'fecha' => $mapped['fecha'],
            'moneda' => $mapped['moneda'],
            'cotizacion' => $mapped['cotizacion'],
            'importe_neto_tramo' => $netoTramo,
            'importe_neto_total' => $netoTotal,
            'importe_total' => $mapped['importe_total'],
            'importe_proporcional' => abs($netoTramo - $netoTotal) > 0.005,
        ];
    }

    private function table(string $name): string
    {
        return $this->database->prefixTable($name);
    }
}
