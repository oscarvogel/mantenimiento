<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Audit\AuditAction;
use App\Application\Audit\Port\AuditTrail;
use App\Application\CustomerAccounts\Port\CustomerAccountsClock;
use App\Application\CustomerAccounts\Port\CustomerAccountsUnitOfWork;
use App\Application\CustomerAccounts\Port\CustomerReceiptRepository;
use App\Application\Identity\ActorContext;
use App\Domain\CustomerAccounts\CustomerPayment;
use App\Domain\CustomerAccounts\CustomerReceipt;
use App\Domain\CustomerAccounts\Money;
use App\Domain\CustomerAccounts\PaymentInstrument;
use App\Domain\CustomerAccounts\ReceiptImputation;
use DateTimeImmutable;
use DomainException;

/**
 * Lleva un recibo al libro de cobranzas (#536 sobre #588).
 *
 * El recibo es el documento; el hecho económico es el cobro. Cada medio del
 * recibo se registra como un cobro de `CustomerPaymentLedger` en su moneda,
 * con su cotización congelada, y las imputaciones del recibo se reparten entre
 * los medios **de la misma moneda** que el documento. Así la moneda original,
 * el valor histórico, las diferencias de cambio y los contraasientos son los
 * mismos que los de un cobro suelto, y un recibo nunca compensa monedas.
 *
 * No autoriza: lo hacen los casos de uso que lo llaman, con los permisos
 * `clientes.recibos.*`. Corre dentro de la transacción de quien lo llama.
 */
final class ReceiptSettlement
{
    /** Estados de un cheque que obligan a resolverlo en tesorería antes de anular el recibo. */
    private const TREASURY_LOCKED_CHEQUE_STATES = ['DEPOSITADO', 'ENDOSADO', 'ACREDITADO', 'RECHAZADO'];

    public function __construct(
        private readonly CustomerReceiptRepository $receipts,
        private readonly CustomerPaymentLedger $ledger,
        private readonly CustomerAccountsUnitOfWork $unitOfWork,
        private readonly CustomerAccountsClock $clock,
        private readonly AuditTrail $audit,
    ) {
    }

    /**
     * Arma las imputaciones pedidas en la moneda de cada documento.
     *
     * @param list<ReceiptImputationInput> $inputs
     * @return list<ReceiptImputation>
     */
    public function imputationsFor(int $companyId, int $customerId, array $inputs): array
    {
        $inputs = array_values(array_filter($inputs, static fn (ReceiptImputationInput $input): bool => $input->chargeId > 0));
        if ($inputs === []) {
            return [];
        }
        $charges = $this->receipts->chargeCurrencies($companyId, $customerId, array_map(static fn (ReceiptImputationInput $i): int => $i->chargeId, $inputs));
        $seen = [];
        $result = [];
        foreach ($inputs as $input) {
            if (isset($seen[$input->chargeId])) {
                throw new DomainException('Un mismo documento no puede repetirse en las imputaciones.');
            }
            $seen[$input->chargeId] = true;
            $charge = $charges[$input->chargeId] ?? null;
            if ($charge === null) {
                throw new DomainException('El documento #' . $input->chargeId . ' no existe o no pertenece al cliente.');
            }
            if ($charge['estado'] !== 'VIGENTE' || $charge['sentido'] !== 'DEBE') {
                throw new DomainException('El documento #' . $input->chargeId . ' no está vigente como deuda del cliente.');
            }
            $result[] = ReceiptImputation::fromDecimal($input->chargeId, $charge['moneda'], $input->amount);
        }

        return $result;
    }

    /** Numera el recibo y registra cada medio como un cobro del libro. */
    public function confirm(ActorContext $actor, int $companyId, ?array $branchIds, int $receiptId): int
    {
        $now = $this->clock->now();

        return $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $receiptId, $now): int {
            $receipt = $this->lockReceipt($companyId, $branchIds, $receiptId);
            CustomerReceipt::assertConfirmable((string) $receipt['estado']);

            $instruments = $this->receipts->instrumentsForUpdate($companyId, $receiptId);
            $requested = array_map(
                static fn (array $row): ReceiptImputation => new ReceiptImputation($row['cargo_id'], $row['moneda'], Money::toMinor($row['importe_original'])),
                $this->receipts->pendingImputations($companyId, $receiptId),
            );

            $series = (string) $receipt['serie'];
            $number = $this->receipts->nextNumber($companyId, (int) $receipt['sucursal_id'], $series);
            $this->receipts->markConfirmed($companyId, $receiptId, $number, $now, $actor->userId());
            $visible = $series . '-' . str_pad((string) $number, 6, '0', STR_PAD_LEFT);

            $plan = $this->allocate($requested, $this->capacities($instruments, onlyLinked: false));
            $date = new DateTimeImmutable((string) $receipt['fecha_recepcion']);
            $payments = [];
            foreach ($instruments as $instrument) {
                $instrumentId = (int) $instrument['id'];
                $accredits = PaymentInstrument::accreditsOnConfirmationFor((string) $instrument['medio'], $instrument['estado_verificacion'] ?? null);
                $paymentId = $this->ledger->register($actor, $companyId, new RegisterCustomerPaymentCommand(
                    customerId: (int) $receipt['cliente_id'],
                    date: $date,
                    currency: (string) $instrument['moneda'],
                    amount: Money::format(Money::toMinor((string) $instrument['importe'])),
                    exchangeRate: strtoupper((string) $instrument['moneda']) === 'ARS' ? null : (float) $instrument['cotizacion'],
                    medium: (string) $instrument['medio'],
                    reference: null,
                    notes: mb_substr('Recibo ' . $visible . ' · ' . (PaymentInstrument::LABELS[(string) $instrument['medio']] ?? (string) $instrument['medio']), 0, 500),
                    deferred: ! $accredits,
                    imputations: $plan[$instrumentId] ?? [],
                ), $receiptId, $instrumentId);
                $this->receipts->linkInstrumentPayment($companyId, $instrumentId, $paymentId);
                $payments[] = ['medio_id' => $instrumentId, 'pago_id' => $paymentId, 'acreditado' => $accredits];
            }
            $this->receipts->markImputationsApplied($companyId, $receiptId, $now);

            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, (int) $receipt['sucursal_id'], AuditAction::CLIENTE_RECIBO_CONFIRMADO, 'cliente_recibos', $receiptId,
                ['estado' => CustomerReceipt::DRAFT],
                ['estado' => CustomerReceipt::CONFIRMED, 'serie' => $series, 'numero' => $number, 'numero_visible' => $visible, 'cobros' => $payments],
            );

            return $number;
        });
    }

    /** La transferencia se verificó o el eCheq se aceptó: el cobro diferido impacta en la cuenta corriente. */
    public function accredit(ActorContext $actor, int $companyId, ?array $branchIds, int $receiptId, int $instrumentId): void
    {
        $now = $this->clock->now();

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $receiptId, $instrumentId, $now): void {
            $receipt = $this->lockReceipt($companyId, $branchIds, $receiptId);
            if ((string) $receipt['estado'] !== CustomerReceipt::CONFIRMED) {
                throw new DomainException('Solo se acreditan medios de un recibo confirmado y vigente.');
            }
            $instrument = null;
            foreach ($this->receipts->instrumentsForUpdate($companyId, $receiptId) as $row) {
                if ((int) $row['id'] === $instrumentId) {
                    $instrument = $row;
                }
            }
            if ($instrument === null || $instrument['pago_id'] === null) {
                throw new DomainException('El medio de pago no pertenece a este recibo.');
            }
            if ((string) $instrument['pago_estado'] === CustomerPayment::VIGENTE) {
                throw new DomainException('Ese medio de pago ya impacta en la cuenta corriente.');
            }
            if ((string) $instrument['pago_estado'] !== CustomerPayment::PENDIENTE) {
                throw new DomainException('El medio de pago está anulado y no se puede acreditar.');
            }

            $this->ledger->credit($actor, $companyId, (int) $instrument['pago_id']);
            $this->receipts->markInstrumentAccredited($companyId, $instrumentId, $now);
            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, (int) $receipt['sucursal_id'], AuditAction::CLIENTE_RECIBO_MEDIO_ACREDITADO, 'cliente_recibo_medios', $instrumentId,
                ['estado' => CustomerPayment::PENDIENTE],
                ['estado' => CustomerPayment::VIGENTE, 'recibo_id' => $receiptId, 'pago_id' => (int) $instrument['pago_id'], 'medio' => (string) $instrument['medio']],
            );
        });
    }

    /**
     * Imputa lo que el recibo todavía tiene sin imputar (un anticipo). No genera
     * otro haber: se agrega a los cobros de la misma moneda que el documento.
     *
     * @param list<ReceiptImputationInput> $inputs
     */
    public function impute(ActorContext $actor, int $companyId, ?array $branchIds, int $receiptId, array $inputs): void
    {
        $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $receiptId, $inputs): void {
            $receipt = $this->lockReceipt($companyId, $branchIds, $receiptId);
            if ((string) $receipt['estado'] === CustomerReceipt::CANCELLED) {
                throw new DomainException('El recibo está anulado: no se puede imputar.');
            }
            if ((string) $receipt['estado'] !== CustomerReceipt::CONFIRMED) {
                throw new DomainException('Confirmá el recibo antes de imputar su pago.');
            }
            $imputations = $this->imputationsFor($companyId, (int) $receipt['cliente_id'], $inputs);
            if ($imputations === []) {
                throw new DomainException('Elegí al menos un documento y un importe para imputar.');
            }

            $instruments = $this->receipts->instrumentsForUpdate($companyId, $receiptId);
            $byPayment = [];
            foreach ($instruments as $instrument) {
                $byPayment[(int) $instrument['id']] = (int) $instrument['pago_id'];
            }
            foreach ($this->allocate($imputations, $this->capacities($instruments, onlyLinked: true)) as $instrumentId => $assigned) {
                $this->ledger->impute($actor, $companyId, $byPayment[$instrumentId], $assigned);
            }

            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, (int) $receipt['sucursal_id'], AuditAction::CLIENTE_RECIBO_PAGO_IMPUTADO, 'cliente_recibos', $receiptId,
                null, ['imputaciones' => array_map(static fn (ReceiptImputation $i): array => $i->snapshot(), $imputations)],
            );
        });
    }

    /** Anula el recibo: cada cobro se revierte con su contraasiento y sus diferencias de cambio. */
    public function annul(ActorContext $actor, int $companyId, ?array $branchIds, int $receiptId, string $reason): void
    {
        $now = $this->clock->now();

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $receiptId, $reason, $now): void {
            $receipt = $this->lockReceipt($companyId, $branchIds, $receiptId);
            $reason = CustomerReceipt::assertAnnulable((string) $receipt['estado'], $reason, $actor->userId());

            $instruments = $this->receipts->instrumentsForUpdate($companyId, $receiptId);
            foreach ($instruments as $instrument) {
                $chequeState = strtoupper((string) ($instrument['cheque_estado'] ?? ''));
                if ($chequeState !== '' && in_array($chequeState, self::TREASURY_LOCKED_CHEQUE_STATES, true)) {
                    throw new DomainException(
                        'El cheque ' . (string) ($instrument['cheque_numero'] ?? '') . ' ya está ' . strtolower($chequeState)
                        . ' en tesorería. Para anular el recibo, primero resolvé el cheque desde su cartera.',
                    );
                }
                if (($instrument['conciliado_at'] ?? null) !== null) {
                    throw new DomainException('La transferencia ya fue conciliada en tesorería y no se puede anular el recibo.');
                }
            }

            $visible = (string) ($receipt['numero_visible'] ?? ('#' . $receiptId));
            foreach ($instruments as $instrument) {
                if ($instrument['pago_id'] !== null && (string) $instrument['pago_estado'] !== CustomerPayment::ANULADO) {
                    $this->ledger->annul($actor, $companyId, (int) $instrument['pago_id'], mb_substr('Anulación del recibo ' . $visible . ': ' . $reason, 0, 500));
                }
            }
            $this->receipts->markAnnulled($companyId, $receiptId, $reason, $now, $actor->userId());

            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, (int) $receipt['sucursal_id'], AuditAction::CLIENTE_RECIBO_ANULADO, 'cliente_recibos', $receiptId,
                ['estado' => (string) $receipt['estado'], 'numero_visible' => $visible, 'total_ars' => (float) $receipt['total_ars']],
                ['estado' => CustomerReceipt::CANCELLED, 'motivo_anulacion' => $reason, 'anulado_at' => $now->format('Y-m-d H:i:s')],
                $reason,
            );
        });
    }

    /** @return array<string,mixed> */
    private function lockReceipt(int $companyId, ?array $branchIds, int $receiptId): array
    {
        $receipt = $this->receipts->findForUpdate($companyId, $receiptId);
        if ($receipt === null || ($branchIds !== null && ! in_array((int) $receipt['sucursal_id'], $branchIds, true))) {
            throw new DomainException('El recibo no existe o no está autorizado.');
        }

        return $receipt;
    }

    /**
     * Lo que cada medio puede recibir en imputaciones, en su moneda. Primero
     * los que ya impactan en el libro, después los diferidos (que reservan).
     *
     * @param list<array<string,mixed>> $instruments
     * @return list<array{id:int,moneda:string,disponible:int}>
     */
    private function capacities(array $instruments, bool $onlyLinked): array
    {
        $capacities = [];
        foreach ($instruments as $instrument) {
            if ($onlyLinked && ($instrument['pago_id'] === null || (string) $instrument['pago_estado'] === CustomerPayment::ANULADO)) {
                continue;
            }
            $effective = $onlyLinked
                ? (string) $instrument['pago_estado'] === CustomerPayment::VIGENTE
                : PaymentInstrument::accreditsOnConfirmationFor((string) $instrument['medio'], $instrument['estado_verificacion'] ?? null);
            $capacities[] = [
                'id' => (int) $instrument['id'],
                'moneda' => strtoupper((string) $instrument['moneda']),
                'disponible' => Money::toMinor((string) $instrument['importe']) - Money::toMinor((string) ($instrument['imputado_original'] ?? '0')),
                'orden' => ($effective ? 0 : 1_000_000) + (int) $instrument['orden'],
            ];
        }
        usort($capacities, static fn (array $a, array $b): int => $a['orden'] <=> $b['orden']);

        return $capacities;
    }

    /**
     * Reparte las imputaciones entre los medios de la misma moneda, en orden.
     * Un documento puede quedar cubierto por más de un medio.
     *
     * @param list<ReceiptImputation> $imputations
     * @param list<array{id:int,moneda:string,disponible:int}> $capacities
     * @return array<int,list<PaymentImputationInput>> por id de medio
     */
    private function allocate(array $imputations, array $capacities): array
    {
        $plan = [];
        foreach ($imputations as $imputation) {
            $remaining = $imputation->amountMinor();
            foreach ($capacities as &$capacity) {
                if ($remaining === 0) {
                    break;
                }
                if ($capacity['moneda'] !== $imputation->currency() || $capacity['disponible'] <= 0) {
                    continue;
                }
                $take = min($remaining, $capacity['disponible']);
                $plan[$capacity['id']][] = new PaymentImputationInput($imputation->chargeId(), Money::format($take));
                $capacity['disponible'] -= $take;
                $remaining -= $take;
            }
            unset($capacity);
            if ($remaining > 0) {
                throw new DomainException(
                    'El recibo no tiene suficiente en ' . $imputation->currency() . ' para imputar el documento #' . $imputation->chargeId()
                    . ': no se compensan monedas distintas.',
                );
            }
        }

        return $plan;
    }
}
