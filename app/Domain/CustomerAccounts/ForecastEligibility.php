<?php

declare(strict_types=1);

namespace App\Domain\CustomerAccounts;

/**
 * ¿El tramo prevé deuda, y cuál? (#589)
 *
 * La política vigente es una sola para todos los clientes: el previsto nace
 * cuando el tramo tiene cliente y flete de facturación, y se mantiene al día
 * con los cambios del viaje. Deja de existir cuando el tramo se formaliza, se
 * cierra como no cobrable, se anula, se cancela el viaje, se le quita el
 * cliente o el flete, o el viaje queda exceptuado con motivo.
 *
 * Un tramo con cliente y sin flete no prevé deuda: queda «sin valorizar». Nunca
 * se inventa un importe.
 */
final readonly class ForecastEligibility
{
    public const TRAMO_ANULADO = 'TRAMO_ANULADO';
    public const VIAJE_CANCELADO = 'VIAJE_CANCELADO';
    public const SIN_CLIENTE = 'SIN_CLIENTE';
    public const SIN_VALORIZAR = 'SIN_VALORIZAR';
    public const FORMALIZADO = 'FORMALIZADO';
    public const NO_COBRABLE = 'NO_COBRABLE';
    public const EXCEPTUADO = 'EXCEPTUADO';

    public const LABELS = [
        self::TRAMO_ANULADO => 'Se anuló el tramo',
        self::VIAJE_CANCELADO => 'Se canceló el viaje',
        self::SIN_CLIENTE => 'Se quitó el cliente del tramo',
        self::SIN_VALORIZAR => 'Se quitó el flete de facturación',
        self::FORMALIZADO => 'Se formalizó el cobro del tramo',
        self::NO_COBRABLE => 'El tramo se cerró como no cobrable',
        self::EXCEPTUADO => 'El viaje quedó exceptuado de la deuda prevista',
    ];

    private function __construct(
        private ?LegForecast $forecast,
        private ?string $reason,
    ) {
    }

    public static function evaluate(
        ?BillableLeg $leg,
        bool $hasActiveCharge,
        bool $nonCollectible,
        bool $tripExcepted,
    ): self {
        return match (true) {
            $leg === null => new self(null, self::TRAMO_ANULADO),
            $leg->tripCancelled() => new self(null, self::VIAJE_CANCELADO),
            $hasActiveCharge => new self(null, self::FORMALIZADO),
            $nonCollectible => new self(null, self::NO_COBRABLE),
            $tripExcepted => new self(null, self::EXCEPTUADO),
            $leg->customerId() === null => new self(null, self::SIN_CLIENTE),
            $leg->estimatedAmount() === null || $leg->estimatedAmount() <= 0 => new self(null, self::SIN_VALORIZAR),
            default => new self(LegForecast::fromLeg($leg), null),
        };
    }

    /** El previsto que corresponde, o `null` si el tramo no prevé deuda. */
    public function forecast(): ?LegForecast
    {
        return $this->forecast;
    }

    /** Por qué el tramo no prevé deuda; `null` si la prevé. */
    public function reason(): ?string
    {
        return $this->reason;
    }

    /**
     * Qué hay que hacer con el previsto vigente para que refleje el tramo.
     * Repetir la misma evaluación siempre da `KEEP` o `NONE`: es idempotente.
     */
    public function changeFrom(?LegForecast $current): ForecastChange
    {
        if ($this->forecast === null) {
            return $current === null ? ForecastChange::NONE : ForecastChange::CANCEL;
        }
        if ($current === null) {
            return ForecastChange::CREATE;
        }

        return $current->sameTermsAs($this->forecast) ? ForecastChange::KEEP : ForecastChange::REPLACE;
    }
}
