<?php

declare(strict_types=1);

namespace App\Infrastructure\CustomerAccounts;

use App\Application\CustomerAccounts\Port\CustomerReceiptRepository;
use App\Domain\CustomerAccounts\CustomerReceipt;
use App\Domain\CustomerAccounts\Money;
use App\Domain\CustomerAccounts\PaymentInstrument;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;

/**
 * Persistencia del recibo como documento (#536).
 *
 * No escribe en el libro: cada medio confirmado es un cobro de la capa de
 * cobranzas (#588) y acá solo queda el vínculo `pago_id`. La cabecera, los
 * medios y el contador se bloquean con `FOR UPDATE` en MySQL/MariaDB, así dos
 * confirmaciones simultáneas del mismo recibo se ordenan.
 */
final class CodeIgniterCustomerReceiptRepository implements CustomerReceiptRepository
{
    private const RECEIPTS = 'cliente_recibos';
    private const INSTRUMENTS = 'cliente_recibo_medios';
    private const CHEQUES = 'cliente_cheques';
    private const IMPUTATIONS = 'cliente_recibo_imputaciones';
    private const ATTACHMENTS = 'cliente_recibo_adjuntos';
    private const COUNTERS = 'cliente_recibos_numeracion';
    private const CHARGES = 'cliente_cc_cargos';
    private const PAYMENTS = 'cliente_cc_pagos';
    private const PAYMENT_IMPUTATIONS = 'cliente_cc_imputaciones';

    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function customerExists(int $companyId, int $customerId): bool
    {
        return $this->database->table('clientes')
            ->where('empresa_id', $companyId)
            ->where('id', $customerId)
            ->where('deleted_at', null)
            ->countAllResults() > 0;
    }

    public function branchInScope(int $companyId, int $branchId, ?array $branchIds): bool
    {
        if ($branchIds !== null && ! in_array($branchId, $branchIds, true)) {
            return false;
        }

        return $this->database->table('sucursales')
            ->where('empresa_id', $companyId)
            ->where('id', $branchId)
            ->where('estado', 1)
            ->where('deleted_at', null)
            ->countAllResults() === 1;
    }

    public function createDraft(int $companyId, CustomerReceipt $receipt, int $userId, DateTimeImmutable $now): int
    {
        $this->database->table(self::RECEIPTS)->insert([
            'empresa_id' => $companyId,
            'sucursal_id' => $receipt->branchId(),
            'serie' => $receipt->series(),
            'numero' => null,
            'cliente_id' => $receipt->customerId(),
            'fecha_emision' => $receipt->issueDate()->format('Y-m-d'),
            'fecha_recepcion' => $receipt->receptionDate()->format('Y-m-d'),
            'estado' => CustomerReceipt::DRAFT,
            'observaciones' => $receipt->notes(),
            'total_ars' => $receipt->total(),
            'usuario_id' => $userId,
            'created_at' => $now->format('Y-m-d H:i:s'),
            'updated_at' => $now->format('Y-m-d H:i:s'),
            'created_by' => $userId,
        ]);
        $receiptId = (int) $this->database->insertID();
        if ($receiptId <= 0) {
            throw new RuntimeException('No se pudo registrar el recibo de cobranza.');
        }

        foreach ($receipt->instruments() as $index => $instrument) {
            $this->insertInstrument($companyId, $receiptId, $index + 1, $instrument, $now);
        }
        foreach ($receipt->imputations() as $imputation) {
            $this->insertImputation($companyId, $receiptId, $imputation->chargeId(), $imputation->currency(), $imputation->amountMinor(), $now, $userId);
        }

        return $receiptId;
    }

    public function findForUpdate(int $companyId, int $receiptId): ?array
    {
        $sql = 'SELECT r.*, c.nombre AS cliente, s.nombre AS sucursal, u.nombre AS usuario'
            . ' FROM ' . $this->table(self::RECEIPTS) . ' r'
            . ' LEFT JOIN ' . $this->table('clientes') . ' c ON c.empresa_id = r.empresa_id AND c.id = r.cliente_id'
            . ' LEFT JOIN ' . $this->table('sucursales') . ' s ON s.id = r.sucursal_id AND s.empresa_id = r.empresa_id'
            . ' LEFT JOIN ' . $this->table('usuarios') . ' u ON u.id = r.usuario_id'
            . ' WHERE r.empresa_id = ? AND r.id = ?' . $this->forUpdate();
        $row = $this->database->query($sql, [$companyId, $receiptId])->getRowArray();
        if ($row === null) {
            return null;
        }
        $row['numero_visible'] = $this->displayNumber($row);

        return $row;
    }

    public function instrumentsForUpdate(int $companyId, int $receiptId): array
    {
        $sql = 'SELECT m.*, ch.estado AS cheque_estado, ch.numero AS cheque_numero, ch.tipo AS cheque_tipo,'
            . ' ch.banco_emisor AS cheque_banco, ch.librador AS cheque_librador, ch.cuit_librador AS cheque_cuit,'
            . ' ch.fecha_emision AS cheque_fecha_emision, ch.fecha_pago AS cheque_fecha_pago, ch.fecha_recepcion AS cheque_fecha_recepcion,'
            . ' p.estado AS pago_estado'
            . ' FROM ' . $this->table(self::INSTRUMENTS) . ' m'
            . ' LEFT JOIN ' . $this->table(self::CHEQUES) . ' ch ON ch.empresa_id = m.empresa_id AND ch.recibo_medio_id = m.id'
            . ' LEFT JOIN ' . $this->table(self::PAYMENTS) . ' p ON p.empresa_id = m.empresa_id AND p.id = m.pago_id'
            . ' WHERE m.empresa_id = ? AND m.recibo_id = ? ORDER BY m.orden ASC' . $this->forUpdate();
        $rows = $this->database->query($sql, [$companyId, $receiptId])->getResultArray();

        $paymentIds = array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['pago_id'] ?? 0), $rows)));
        $imputed = [];
        if ($paymentIds !== []) {
            $imputations = $this->database->table(self::PAYMENT_IMPUTATIONS)
                ->select('pago_id, COALESCE(SUM(importe_original), 0) AS imputado', false)
                ->where('empresa_id', $companyId)
                ->where('estado', 'VIGENTE')
                ->whereIn('pago_id', $paymentIds)
                ->groupBy('pago_id')
                ->get()->getResultArray();
            foreach ($imputations as $row) {
                $imputed[(int) $row['pago_id']] = (string) $row['imputado'];
            }
        }
        foreach ($rows as &$row) {
            $row['imputado_original'] = $imputed[(int) ($row['pago_id'] ?? 0)] ?? '0';
        }
        unset($row);

        return $rows;
    }

    public function instrumentForUpdate(int $companyId, int $receiptId, int $instrumentId): ?array
    {
        $sql = 'SELECT m.* FROM ' . $this->table(self::INSTRUMENTS) . ' m'
            . ' WHERE m.empresa_id = ? AND m.recibo_id = ? AND m.id = ?' . $this->forUpdate();

        return $this->database->query($sql, [$companyId, $receiptId, $instrumentId])->getRowArray();
    }

    public function pendingImputations(int $companyId, int $receiptId): array
    {
        $sql = 'SELECT i.id, i.cargo_id, i.moneda, i.importe_original FROM ' . $this->table(self::IMPUTATIONS) . ' i'
            . " WHERE i.empresa_id = ? AND i.recibo_id = ? AND i.estado = 'PENDIENTE' ORDER BY i.id ASC" . $this->forUpdate();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'cargo_id' => (int) $row['cargo_id'],
            'moneda' => (string) $row['moneda'],
            'importe_original' => (string) $row['importe_original'],
        ], $this->database->query($sql, [$companyId, $receiptId])->getResultArray());
    }

    public function chargeCurrencies(int $companyId, int $customerId, array $chargeIds): array
    {
        $chargeIds = array_values(array_unique(array_map('intval', $chargeIds)));
        if ($chargeIds === []) {
            return [];
        }
        $rows = $this->database->table(self::CHARGES)
            ->select('id, moneda, estado, sentido')
            ->where('empresa_id', $companyId)
            ->where('cliente_id', $customerId)
            ->whereIn('id', $chargeIds)
            ->get()->getResultArray();
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['id']] = ['moneda' => (string) $row['moneda'], 'estado' => (string) $row['estado'], 'sentido' => (string) $row['sentido']];
        }

        return $result;
    }

    public function nextNumber(int $companyId, int $branchId, string $series): int
    {
        $table = $this->table(self::COUNTERS);
        $now = date('Y-m-d H:i:s');
        $insert = $this->database->DBDriver === 'SQLite3' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $this->database->query(
            $insert . ' INTO ' . $table . ' (empresa_id, sucursal_id, serie, ultimo_numero, updated_at) VALUES (?, ?, ?, 0, ?)',
            [$companyId, $branchId, $series, $now],
        );
        $row = $this->database->query(
            'SELECT ultimo_numero FROM ' . $table . ' WHERE empresa_id = ? AND sucursal_id = ? AND serie = ?' . $this->forUpdate(),
            [$companyId, $branchId, $series],
        )->getRowArray();
        if ($row === null) {
            throw new RuntimeException('No se pudo reservar el número del recibo.');
        }
        $next = (int) $row['ultimo_numero'] + 1;
        $this->database->table(self::COUNTERS)
            ->where('empresa_id', $companyId)
            ->where('sucursal_id', $branchId)
            ->where('serie', $series)
            ->update(['ultimo_numero' => $next, 'updated_at' => $now]);

        return $next;
    }

    public function markConfirmed(int $companyId, int $receiptId, int $number, DateTimeImmutable $now, int $userId): void
    {
        $this->database->table(self::RECEIPTS)
            ->where('empresa_id', $companyId)
            ->where('id', $receiptId)
            ->where('estado', CustomerReceipt::DRAFT)
            ->update([
                'estado' => CustomerReceipt::CONFIRMED,
                'numero' => $number,
                'confirmado_at' => $now->format('Y-m-d H:i:s'),
                'confirmado_por' => $userId,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);
        if ($this->database->affectedRows() !== 1) {
            throw new RuntimeException('El recibo ya no está en borrador.');
        }
    }

    public function linkInstrumentPayment(int $companyId, int $instrumentId, int $paymentId): void
    {
        $this->database->table(self::INSTRUMENTS)
            ->where('empresa_id', $companyId)
            ->where('id', $instrumentId)
            ->where('pago_id', null)
            ->update(['pago_id' => $paymentId]);
        if ($this->database->affectedRows() !== 1) {
            throw new RuntimeException('El medio de pago ya tiene un cobro registrado.');
        }
    }

    public function markImputationsApplied(int $companyId, int $receiptId, DateTimeImmutable $now): void
    {
        $this->database->table(self::IMPUTATIONS)
            ->where('empresa_id', $companyId)
            ->where('recibo_id', $receiptId)
            ->where('estado', 'PENDIENTE')
            ->update(['estado' => 'APLICADA', 'updated_at' => $now->format('Y-m-d H:i:s')]);
    }

    public function markAnnulled(int $companyId, int $receiptId, string $reason, DateTimeImmutable $now, int $userId): void
    {
        $this->database->table(self::RECEIPTS)
            ->where('empresa_id', $companyId)
            ->where('id', $receiptId)
            ->where('estado', CustomerReceipt::CONFIRMED)
            ->update([
                'estado' => CustomerReceipt::CANCELLED,
                'motivo_anulacion' => $reason,
                'anulado_at' => $now->format('Y-m-d H:i:s'),
                'anulado_por' => $userId,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);
        if ($this->database->affectedRows() !== 1) {
            throw new RuntimeException('El recibo ya no está confirmado.');
        }
        $this->database->table(self::CHEQUES)
            ->where('empresa_id', $companyId)
            ->where('recibo_id', $receiptId)
            ->where('estado', 'EN_CARTERA')
            ->update(['estado' => 'ANULADO', 'updated_at' => $now->format('Y-m-d H:i:s')]);
        $this->database->table(self::IMPUTATIONS)
            ->where('empresa_id', $companyId)
            ->where('recibo_id', $receiptId)
            ->where('estado', 'PENDIENTE')
            ->update(['estado' => 'ANULADA', 'anulada_at' => $now->format('Y-m-d H:i:s'), 'anulada_por' => $userId]);
    }

    public function markInstrumentAccredited(int $companyId, int $instrumentId, DateTimeImmutable $now): void
    {
        $this->database->table(self::INSTRUMENTS)
            ->where('empresa_id', $companyId)
            ->where('id', $instrumentId)
            ->where('medio', PaymentInstrument::TRANSFERENCIA)
            ->update(['estado_verificacion' => PaymentInstrument::VERIFICATION_VERIFIED, 'updated_at' => $now->format('Y-m-d H:i:s')]);
    }

    public function discardDraft(int $companyId, int $receiptId): void
    {
        foreach ([self::IMPUTATIONS, self::ATTACHMENTS, self::CHEQUES, self::INSTRUMENTS] as $table) {
            $this->database->table($table)
                ->where('empresa_id', $companyId)
                ->where('recibo_id', $receiptId)
                ->delete();
        }
        $this->database->table(self::RECEIPTS)
            ->where('empresa_id', $companyId)
            ->where('id', $receiptId)
            ->where('estado', CustomerReceipt::DRAFT)
            ->delete();
        if ($this->database->affectedRows() !== 1) {
            throw new RuntimeException('El recibo ya no está en borrador.');
        }
    }

    public function attachmentPaths(int $companyId, int $receiptId): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['ruta_privada'],
            $this->database->table(self::ATTACHMENTS)
                ->select('ruta_privada')
                ->where('empresa_id', $companyId)
                ->where('recibo_id', $receiptId)
                ->get()->getResultArray(),
        );
    }

    public function addAttachment(
        int $companyId,
        int $receiptId,
        ?int $instrumentId,
        string $originalName,
        string $storedName,
        string $privatePath,
        string $mimeType,
        int $size,
        ?string $description,
        int $userId,
        DateTimeImmutable $now,
    ): int {
        $this->database->table(self::ATTACHMENTS)->insert([
            'empresa_id' => $companyId,
            'recibo_id' => $receiptId,
            'recibo_medio_id' => $instrumentId,
            'nombre_original' => $originalName,
            'nombre_almacenado' => $storedName,
            'ruta_privada' => $privatePath,
            'mime_type' => $mimeType,
            'tamanio' => $size,
            'descripcion' => $description,
            'created_at' => $now->format('Y-m-d H:i:s'),
            'created_by' => $userId,
        ]);

        return (int) $this->database->insertID();
    }

    public function findAttachment(int $companyId, int $receiptId, int $attachmentId): ?array
    {
        return $this->database->table(self::ATTACHMENTS)
            ->where('empresa_id', $companyId)
            ->where('recibo_id', $receiptId)
            ->where('id', $attachmentId)
            ->get()->getRowArray();
    }

    public function receiptExistsForCompany(int $companyId, int $receiptId): bool
    {
        return $this->database->table(self::RECEIPTS)
            ->where('empresa_id', $companyId)
            ->where('id', $receiptId)
            ->countAllResults() > 0;
    }

    public function receiptScope(int $companyId, int $receiptId): ?array
    {
        $row = $this->database->table(self::RECEIPTS)
            ->select('sucursal_id, estado')
            ->where('empresa_id', $companyId)
            ->where('id', $receiptId)
            ->get()->getRowArray();

        return $row === null ? null : ['sucursal_id' => (int) $row['sucursal_id'], 'estado' => (string) $row['estado']];
    }

    public function instrumentBelongsToReceipt(int $companyId, int $receiptId, int $instrumentId): bool
    {
        return $this->database->table(self::INSTRUMENTS)
            ->where('empresa_id', $companyId)
            ->where('recibo_id', $receiptId)
            ->where('id', $instrumentId)
            ->countAllResults() === 1;
    }

    private function insertInstrument(int $companyId, int $receiptId, int $order, PaymentInstrument $instrument, DateTimeImmutable $now): void
    {
        $this->database->table(self::INSTRUMENTS)->insert([
            'empresa_id' => $companyId,
            'recibo_id' => $receiptId,
            'orden' => $order,
            'medio' => $instrument->kind(),
            'moneda' => $instrument->currency(),
            'importe' => $instrument->amount(),
            'cotizacion' => $instrument->rate()->rate(),
            'cotizacion_fecha' => $instrument->rate()->date()->format('Y-m-d'),
            'cotizacion_fuente' => $instrument->rate()->source(),
            'importe_ars' => $instrument->amountArs(),
            'banco' => $instrument->bank(),
            'cuenta_destino' => $instrument->account(),
            'titular' => $instrument->holder(),
            'fecha_transferencia' => $instrument->transferDate()?->format('Y-m-d'),
            'referencia' => $instrument->reference(),
            'estado_verificacion' => $instrument->kind() === PaymentInstrument::TRANSFERENCIA
                ? $instrument->verification()
                : null,
            'observaciones' => $instrument->notes(),
            'created_at' => $now->format('Y-m-d H:i:s'),
            'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
        $instrumentId = (int) $this->database->insertID();
        if ($instrumentId <= 0) {
            throw new RuntimeException('No se pudo registrar el medio de pago del recibo.');
        }

        if ($instrument->isCheque()) {
            $this->database->table(self::CHEQUES)->insert([
                'empresa_id' => $companyId,
                'recibo_id' => $receiptId,
                'recibo_medio_id' => $instrumentId,
                'tipo' => $instrument->kind(),
                'banco_emisor' => $instrument->bank(),
                'numero' => $instrument->chequeNumber(),
                'librador' => $instrument->drawer(),
                'cuit_librador' => $instrument->drawerTaxId(),
                'fecha_emision' => $instrument->chequeIssueDate()?->format('Y-m-d'),
                'fecha_pago' => $instrument->chequeDueDate()?->format('Y-m-d'),
                'fecha_recepcion' => $instrument->chequeReceivedDate()?->format('Y-m-d'),
                'moneda' => $instrument->currency(),
                'importe' => $instrument->amount(),
                'cotizacion' => $instrument->rate()->rate(),
                'importe_ars' => $instrument->amountArs(),
                'estado' => 'EN_CARTERA',
                'observaciones' => $instrument->notes(),
                'created_at' => $now->format('Y-m-d H:i:s'),
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);
        }
    }

    private function insertImputation(int $companyId, int $receiptId, int $chargeId, string $currency, int $amountMinor, DateTimeImmutable $now, int $userId): void
    {
        $this->database->table(self::IMPUTATIONS)->insert([
            'empresa_id' => $companyId,
            'recibo_id' => $receiptId,
            'cargo_id' => $chargeId,
            'moneda' => $currency,
            'importe_original' => Money::format($amountMinor),
            'estado' => 'PENDIENTE',
            'created_at' => $now->format('Y-m-d H:i:s'),
            'updated_at' => $now->format('Y-m-d H:i:s'),
            'created_by' => $userId,
        ]);
    }

    private function displayNumber(array $row): string
    {
        return $row['numero'] === null
            ? 'Borrador'
            : (string) $row['serie'] . '-' . str_pad((string) $row['numero'], 6, '0', STR_PAD_LEFT);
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
