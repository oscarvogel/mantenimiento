<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DomainException;

/**
 * Servicio de dominio puro para el cálculo de netos de un comprobante.
 *
 * Regla de redondeo: los importes de cada renglón se acumulan a cuatro
 * decimales y el resultado (neto, IVA por alícuota y total) se redondea una
 * sola vez a dos decimales con redondeo half-up. Redondear cada renglón antes
 * de sumar produciría diferencias de centavos frente a ARCA.
 *
 * No usa base, framework, reloj ni `float`.
 */
final class CalculoDeNetos
{
    /**
     * @param list<DetalleComprobante> $renglones
     */
    public function calcular(array $renglones): ResultadoNetos
    {
        if ($renglones === []) {
            throw new DomainException('El comprobante necesita al menos un renglón.');
        }

        /** @var array<string, array{id:?int, porcentaje:string, base:int}> $porAlicuota */
        $porAlicuota = [];
        /** @var array<int, string> $porcentajePorId */
        $porcentajePorId = [];
        $netoCuatro = 0;

        foreach ($renglones as $renglon) {
            if (! $renglon instanceof DetalleComprobante) {
                throw new DomainException('El comprobante solo admite renglones de detalle válidos.');
            }

            $importeCuatro = $renglon->importeCuatroDecimales();
            $netoCuatro = Decimal::sum($netoCuatro, $importeCuatro);
            $clave = $renglon->alicuotaClave();
            $id = $renglon->alicuotaIvaId();
            $porcentaje = $renglon->alicuotaPorcentaje();

            if ($id !== null) {
                if (isset($porcentajePorId[$id]) && $porcentajePorId[$id] !== $porcentaje) {
                    throw new DomainException(
                        'La alícuota de IVA #' . $id . ' aparece con porcentajes distintos en el mismo comprobante.'
                    );
                }

                $porcentajePorId[$id] = $porcentaje;
            }

            if (! isset($porAlicuota[$clave])) {
                $porAlicuota[$clave] = [
                    'id' => $id,
                    'porcentaje' => $porcentaje,
                    'base' => 0,
                ];
            }

            $porAlicuota[$clave]['base'] = Decimal::sum($porAlicuota[$clave]['base'], $importeCuatro);
        }

        $neto = Importe::desdeCentavos(Decimal::rescale($netoCuatro, 4, 2));
        $ivaTotal = 0;
        $alicuotas = [];

        foreach ($porAlicuota as $grupo) {
            $ivaCuatro = Decimal::percentage($grupo['base'], 4, $grupo['porcentaje'], 4);
            $ivaDos = Decimal::rescale($ivaCuatro, 4, 2);
            $ivaTotal = Decimal::sum($ivaTotal, $ivaDos);

            $alicuotas[] = new AlicuotaCalculada(
                $grupo['id'],
                $grupo['porcentaje'],
                Importe::desdeCentavos(Decimal::rescale($grupo['base'], 4, 2)),
                Importe::desdeCentavos($ivaDos),
            );
        }

        $iva = Importe::desdeCentavos($ivaTotal);
        $total = Importe::desdeCentavos(Decimal::sum($neto->centavos(), $iva->centavos()));

        return new ResultadoNetos($neto, $iva, $total, $alicuotas);
    }
}
