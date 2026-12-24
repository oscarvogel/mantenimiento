<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;

/**
 * Regla única de Viajes para saber si un tramo ya está comprometido con
 * Facturación: solo un comprobante AUTORIZADO o PENDIENTE lo compromete.
 * Un rechazo o un comprobante liberado deja el tramo editable y anulable.
 */
final readonly class TramoComprometido
{
    public const AUTORIZADO = 'AUTORIZADO';
    public const PENDIENTE = 'PENDIENTE';

    public function __construct(private EstadoFacturacionDeViaje $estadoFacturacion)
    {
    }

    /**
     * @param list<int> $tramoIds
     */
    public function primero(int $companyId, array $tramoIds): ?EstadoTramoFacturado
    {
        if ($companyId <= 0 || $tramoIds === []) {
            return null;
        }

        $estados = $this->estadoFacturacion->porTramos($companyId, $tramoIds);
        foreach ($tramoIds as $tramoId) {
            $estado = $estados[$tramoId] ?? null;
            if ($estado !== null && in_array($estado->estado, [self::AUTORIZADO, self::PENDIENTE], true)) {
                return $estado;
            }
        }

        return null;
    }

    public function deTramo(int $companyId, int $tramoId): ?EstadoTramoFacturado
    {
        return $this->primero($companyId, [$tramoId]);
    }

    public static function esPendiente(EstadoTramoFacturado $estado): bool
    {
        return $estado->estado === self::PENDIENTE;
    }

    /**
     * Frase para nombrar el comprobante que impide la operación, con su número
     * cuando ya lo tiene.
     */
    public static function comprobante(EstadoTramoFacturado $estado): string
    {
        $numero = trim((string) ($estado->numeroVisible ?? ''));
        if ($numero === '' && $estado->numero !== null) {
            $numero = (string) $estado->numero;
        }

        if (self::esPendiente($estado)) {
            return $numero === ''
                ? 'un comprobante pendiente de autorización en ARCA'
                : 'un comprobante pendiente de autorización en ARCA N.º ' . $numero;
        }

        return $numero === '' ? 'un comprobante autorizado' : 'el comprobante N.º ' . $numero;
    }
}
