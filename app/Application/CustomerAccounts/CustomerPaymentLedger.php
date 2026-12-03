<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Audit\AuditAction;
use App\Application\Audit\Port\AuditTrail;
use App\Application\CustomerAccounts\Port\CustomerAccountsClock;
use App\Application\CustomerAccounts\Port\CustomerAccountsUnitOfWork;
use App\Application\CustomerAccounts\Port\CustomerPaymentRepository;
use App\Application\CustomerAccounts\Port\ExchangeRateCatalog;
use App\Application\Identity\ActorContext;
use App\Domain\CustomerAccounts\ChargeAllocation;
use App\Domain\CustomerAccounts\Currency;
use App\Domain\CustomerAccounts\CustomerPayment;
use App\Domain\CustomerAccounts\FrozenExchangeRate;
use App\Domain\CustomerAccounts\Money;
use App\Domain\CustomerAccounts\PaymentImputation;
use DateTimeImmutable;
use DomainException;

/**
 * El único camino por el que un cobro entra, se acredita, se imputa o sale del
 * libro de la cuenta corriente (#588, #536).
 *
 * Lo usan el cobro suelto (`RegisterCustomerPayment` y compañía) y el recibo:
 * cada medio de un recibo es un cobro de esta capa. Por eso acá están las
 * reglas económicas —moneda original, imputación solo en la moneda de la
 * deuda, reparto del valor histórico y diferencias de cambio— y no hay
 * chequeo de permisos: cada caso de uso que lo llama autoriza con su propio
 * permiso (`clientes.cc.cobrar` o `clientes.recibos.*`).
 *
 * Corre dentro de la transacción de quien lo llama.
 */
final class CustomerPaymentLedger
{
    public function __construct(
        private readonly CustomerPaymentRepository $payments,
        private readonly ExchangeRateCatalog $rates,
        private readonly CustomerAccountsUnitOfWork $unitOfWork,
        private readonly CustomerAccountsClock $clock,
        private readonly AuditTrail $audit,
    ) {
    }

    /**
     * Anota un cobro. Si no es diferido, asienta el haber y las diferencias de
     * cambio de sus imputaciones. `$receiptId`/`$instrumentId` lo vinculan al
     * medio del recibo que lo documenta.
     */
    public function register(
        ActorContext $actor,
        int $companyId,
        RegisterCustomerPaymentCommand $command,
        ?int $receiptId = null,
        ?int $instrumentId = null,
    ): int {
        $now = $this->clock->now();
        if ($command->date > $now) {
            throw new DomainException('La fecha del cobro no puede ser futura.');
        }

        $currency = Currency::fromCode($command->currency);
        $rate = RateResolver::resolve($this->rates, $companyId, $command->currency, $command->exchangeRate, $command->date);
        $amountMinor = Money::toMinor($command->amount);
        if ($amountMinor <= 0) {
            throw new DomainException('El importe del cobro debe ser mayor que cero.');
        }

        $payment = new CustomerPayment(
            customerId: $command->customerId,
            date: $command->date,
            currency: $currency,
            amountMinor: $amountMinor,
            rate: $rate,
            medium: $command->medium,
            state: $command->deferred ? CustomerPayment::PENDIENTE : CustomerPayment::VIGENTE,
            reference: $command->reference,
            notes: $command->notes,
        );

        return $this->unitOfWork->transactional(function () use ($actor, $command, $companyId, $payment, $now, $receiptId, $instrumentId): int {
            if (! $this->payments->customerExists($companyId, $command->customerId)) {
                throw new DomainException('El cliente no existe o no pertenece a la empresa.');
            }
            $key = $payment->activeKey();
            if ($key !== null && $this->payments->hasPaymentKey($companyId, $key)) {
                throw new DomainException('Ya hay un cobro registrado con esa referencia.');
            }

            $imputations = $this->prepareImputations($companyId, $command->customerId, $command->imputations, $payment, $payment->amountMinor());
            $paymentId = $this->payments->addPayment($companyId, $payment, $actor->userId(), $now, $receiptId, $instrumentId);
            $ids = $this->payments->addImputations($companyId, $command->customerId, $paymentId, $imputations, $actor->userId(), $now);

            $posted = [];
            foreach ($imputations as $index => $imputation) {
                $posted[] = ['id' => $ids[$index] ?? 0, 'imputacion' => $imputation];
            }
            if ($payment->isEffective()) {
                $this->payments->postPayment($companyId, $paymentId, $payment, $posted, $actor->userId(), $now);
            }

            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, null, AuditAction::CLIENTE_CC_COBRANZA_REGISTRADA, 'cliente_cc_pagos', $paymentId,
                null, $this->snapshot($payment, $imputations) + ['recibo_id' => $receiptId, 'recibo_medio_id' => $instrumentId],
            );

            return $paymentId;
        });
    }

    /**
     * Acredita un cobro diferido: revalida cada imputación contra el documento
     * y recién entonces asienta el haber y las diferencias de cambio.
     */
    public function credit(ActorContext $actor, int $companyId, int $paymentId): int
    {
        $now = $this->clock->now();

        return $this->unitOfWork->transactional(function () use ($actor, $companyId, $paymentId, $now): int {
            $record = $this->payments->findPaymentForUpdate($companyId, $paymentId);
            if ($record === null) {
                throw new DomainException('El cobro no existe o no pertenece a la empresa.');
            }
            $payment = $record['pago'];
            if ($payment->isAnnulled()) {
                throw new DomainException('El cobro está anulado.');
            }
            if ($payment->isEffective()) {
                throw new DomainException('El cobro ya impacta en la cuenta corriente.');
            }

            $imputations = [];
            foreach ($record['imputaciones'] as $entry) {
                $imputation = $entry['imputacion'];
                $charge = $this->lockedCharge($companyId, $imputation->chargeId(), $payment);
                $allocation = self::allocationOf($charge);
                if ($imputation->amountMinor() > $allocation->pendingOriginalMinor()) {
                    throw new DomainException('El cobro supera el saldo pendiente del documento.');
                }

                $updated = new PaymentImputation(
                    chargeId: $imputation->chargeId(),
                    currency: $payment->currency(),
                    amountMinor: $imputation->amountMinor(),
                    historicalArsMinor: $allocation->allocate($imputation->amountMinor()),
                    chargeRate: $imputation->chargeRate(),
                    paymentRate: $payment->rate(),
                );
                $this->payments->updateImputationAllocation($companyId, $entry['id'], $updated, $actor->userId(), $now);
                $imputations[] = ['id' => $entry['id'], 'imputacion' => $updated];
            }

            $this->payments->creditPayment($companyId, $paymentId, $actor->userId(), $now);
            $this->payments->postPayment($companyId, $paymentId, $payment->credit(), $imputations, $actor->userId(), $now);

            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, null, AuditAction::CLIENTE_CC_COBRANZA_ACREDITADA, 'cliente_cc_pagos', $paymentId,
                ['estado' => $payment->state()], ['estado' => $payment->credit()->state()],
            );

            return $paymentId;
        });
    }

    /**
     * Imputa a documentos lo que un cobro todavía tiene sin imputar (un
     * anticipo). No genera otro haber: el cobro ya está en el libro. Si ya
     * impacta, asienta solo las diferencias de cambio de las imputaciones
     * nuevas; si está diferido, se asentarán al acreditarlo.
     *
     * @param list<PaymentImputationInput> $inputs
     */
    public function impute(ActorContext $actor, int $companyId, int $paymentId, array $inputs): int
    {
        if ($inputs === []) {
            throw new DomainException('Elegí al menos un documento y un importe para imputar.');
        }
        $now = $this->clock->now();

        return $this->unitOfWork->transactional(function () use ($actor, $companyId, $paymentId, $inputs, $now): int {
            $record = $this->payments->findPaymentForUpdate($companyId, $paymentId);
            if ($record === null) {
                throw new DomainException('El cobro no existe o no pertenece a la empresa.');
            }
            $payment = $record['pago'];
            if ($payment->isAnnulled()) {
                throw new DomainException('El cobro está anulado: no se puede imputar.');
            }
            $imputed = 0;
            foreach ($record['imputaciones'] as $entry) {
                $imputed += $entry['imputacion']->amountMinor();
                foreach ($inputs as $input) {
                    if ($input->chargeId === $entry['imputacion']->chargeId()) {
                        throw new DomainException('El cobro ya está imputado a ese documento.');
                    }
                }
            }

            $imputations = $this->prepareImputations($companyId, $record['cliente_id'], $inputs, $payment, $payment->amountMinor() - $imputed);
            $ids = $this->payments->addImputations($companyId, $record['cliente_id'], $paymentId, $imputations, $actor->userId(), $now);
            $posted = [];
            foreach ($imputations as $index => $imputation) {
                $posted[] = ['id' => $ids[$index] ?? 0, 'imputacion' => $imputation];
            }
            if ($payment->isEffective()) {
                $this->payments->postImputationDifferences($companyId, $paymentId, $payment, $posted, $actor->userId(), $now);
            }

            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, null, AuditAction::CLIENTE_CC_COBRANZA_IMPUTADA, 'cliente_cc_pagos', $paymentId,
                ['imputado' => Money::format($imputed)],
                ['imputaciones' => array_map(static fn (PaymentImputation $i): array => self::imputationSnapshot($i), $imputations)],
            );

            return $paymentId;
        });
    }

    /** Anula un cobro: contraasiento del haber y reversión de sus diferencias de cambio. */
    public function annul(ActorContext $actor, int $companyId, int $paymentId, string $reason): int
    {
        $now = $this->clock->now();
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('Indicá el motivo de la anulación.');
        }

        return $this->unitOfWork->transactional(function () use ($actor, $companyId, $paymentId, $reason, $now): int {
            $record = $this->payments->findPaymentForUpdate($companyId, $paymentId);
            if ($record === null) {
                throw new DomainException('El cobro no existe o no pertenece a la empresa.');
            }
            $payment = $record['pago'];
            if ($payment->isAnnulled()) {
                throw new DomainException('El cobro ya está anulado.');
            }

            if ($payment->isEffective()) {
                $this->payments->reversePayment($companyId, $paymentId, $actor->userId(), $now);
            }
            $this->payments->annulPayment($companyId, $paymentId, $reason, $actor->userId(), $now);

            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, null, AuditAction::CLIENTE_CC_COBRANZA_ANULADA, 'cliente_cc_pagos', $paymentId,
                ['estado' => $payment->state()], ['estado' => $payment->annul()->state()], $reason,
            );

            return $paymentId;
        });
    }

    /**
     * Valida cada imputación contra el documento y calcula el reparto del valor
     * histórico que le corresponde.
     *
     * @param list<PaymentImputationInput> $inputs
     * @return list<PaymentImputation>
     */
    private function prepareImputations(int $companyId, int $customerId, array $inputs, CustomerPayment $payment, int $availableMinor): array
    {
        $imputations = [];
        $total = 0;

        foreach ($inputs as $input) {
            $charge = $this->lockedCharge($companyId, $input->chargeId, $payment);
            if ((int) $charge['cliente_id'] !== $customerId) {
                throw new DomainException('El documento pertenece a otro cliente.');
            }

            $amountMinor = Money::toMinor($input->amount);
            if ($amountMinor <= 0) {
                throw new DomainException('El importe imputado debe ser mayor que cero.');
            }

            $allocation = self::allocationOf($charge);
            $pending = $allocation->pendingOriginalMinor() - (int) ($charge['reservado_original'] ?? 0);
            if ($amountMinor > $pending) {
                throw new DomainException('El cobro supera el saldo pendiente del documento.');
            }

            $imputations[] = new PaymentImputation(
                chargeId: (int) $charge['id'],
                currency: $payment->currency(),
                amountMinor: $amountMinor,
                historicalArsMinor: $allocation->allocate($amountMinor),
                chargeRate: self::chargeRateOf($charge),
                paymentRate: $payment->rate(),
            );
            $total += $amountMinor;
        }

        if ($total > $availableMinor) {
            throw new DomainException('La suma de las imputaciones supera lo que el cobro tiene disponible.');
        }

        return $imputations;
    }

    /** @return array<string,mixed> */
    private function lockedCharge(int $companyId, int $chargeId, CustomerPayment $payment): array
    {
        $charge = $this->payments->findChargeForUpdate($companyId, $chargeId);
        if ($charge === null) {
            throw new DomainException('El documento no existe o no pertenece a la empresa.');
        }
        if ($charge['estado'] !== 'VIGENTE') {
            throw new DomainException('El documento está anulado: no admite cobros.');
        }
        if ((string) $charge['moneda'] !== $payment->currency()->code()) {
            throw new DomainException(
                'El documento está en ' . $charge['moneda'] . ' y el cobro es en ' . $payment->currency()->code()
                . ': no se compensan monedas distintas.',
            );
        }

        return $charge;
    }

    /** @param array<string,mixed> $charge */
    private static function allocationOf(array $charge): ChargeAllocation
    {
        return new ChargeAllocation(
            chargeOriginalMinor: Money::toMinor((string) $charge['importe_original']),
            chargeArsMinor: Money::toMinor((string) $charge['importe_ars']),
            allocatedOriginalMinor: Money::toMinor((string) $charge['pagado_original']),
            allocatedArsMinor: (int) ($charge['pagado_ars'] ?? 0),
        );
    }

    /** @param array<string,mixed> $charge */
    private static function chargeRateOf(array $charge): FrozenExchangeRate
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $charge['cotizacion_fecha']);
        if ($date === false) {
            $date = new DateTimeImmutable('1970-01-01');
        }

        return new FrozenExchangeRate((string) $charge['moneda'], (float) $charge['cotizacion'], $date, (string) $charge['cotizacion_fuente']);
    }

    /** @return array<string,string|int> */
    private static function imputationSnapshot(PaymentImputation $imputation): array
    {
        return [
            'cargo_id' => $imputation->chargeId(),
            'importe_original' => Money::format($imputation->amountMinor()),
            'importe_ars_cargo' => Money::format($imputation->historicalArsMinor()),
            'diferencia_cambio' => Money::format($imputation->difference()->amountMinor()),
        ];
    }

    /**
     * @param list<PaymentImputation> $imputations
     * @return array<string,mixed>
     */
    private function snapshot(CustomerPayment $payment, array $imputations): array
    {
        return [
            'cliente_id' => $payment->customerId(),
            'fecha' => $payment->date()->format('Y-m-d'),
            'moneda' => $payment->currency()->code(),
            'importe' => Money::format($payment->amountMinor()),
            'cotizacion' => $payment->rate()->rate(),
            'cotizacion_fecha' => $payment->rate()->date()->format('Y-m-d'),
            'importe_ars' => Money::format($payment->amountArsMinor()),
            'medio' => $payment->medium(),
            'estado' => $payment->state(),
            'referencia' => $payment->reference(),
            'imputaciones' => array_map(static fn (PaymentImputation $i): array => self::imputationSnapshot($i), $imputations),
        ];
    }
}
