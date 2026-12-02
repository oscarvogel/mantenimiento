<?php

declare(strict_types=1);

namespace App\Domain\CustomerAccounts;

/** Cambio que necesita el previsto vigente de un tramo para reflejar el viaje (#589). */
enum ForecastChange: string
{
    /** No había previsto y no corresponde ninguno. */
    case NONE = 'NONE';
    /** El previsto vigente ya refleja el tramo. */
    case KEEP = 'KEEP';
    /** Nace el previsto. */
    case CREATE = 'CREATE';
    /** Cambió el cliente, la moneda, el importe o la cotización: se reemplaza conservando el anterior. */
    case REPLACE = 'REPLACE';
    /** El tramo dejó de prever deuda. */
    case CANCEL = 'CANCEL';
}
