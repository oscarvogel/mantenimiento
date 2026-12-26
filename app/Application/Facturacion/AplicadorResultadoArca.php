<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Domain\Facturacion\Comprobante;
use DateTimeImmutable;
use DomainException;
use RuntimeException;

/**
 * Traduce el resultado de ARCA al agregado y arma el resumen que devuelven
 * los casos de uso.
 *
 * Es el único lugar donde un `AutorizacionResult` se convierte en una
 * transición de dominio. Un rechazo o un error del portal se guardan como
 * resultado, nunca se lanzan como excepción. Un comprobante ya autorizado,
 * rechazado o con error confirmado no cambia de estado.
 */
final class AplicadorResultadoArca
{
    public function aplicar(Comprobante $comprobante, AutorizacionResult $resultado, DateTimeImmutable $ahora): bool
    {
        $actual = $comprobante->estado();

        if (in_array($actual, [Comprobante::AUTORIZADO, Comprobante::RECHAZADO, Comprobante::ERROR], true)) {
            return false;
        }

        $codigo = $this->codigo($resultado);
        $detalle = $this->detalle($resultado);

        switch ($resultado->estado) {
            case AutorizacionResult::ESTADO_AUTORIZADO:
                if ($resultado->numero === null || $resultado->numero <= 0 || trim((string) $resultado->cae) === '') {
                    $comprobante->marcarError(
                        'RESULTADO_INVALIDO',
                        'El portal informó una autorización sin CAE ni número de comprobante.',
                        $ahora,
                    );

                    return true;
                }

                $comprobante->autorizar(
                    $resultado->numero,
                    (string) $resultado->cae,
                    $resultado->caeVencimiento,
                    $ahora,
                    $codigo,
                    $detalle,
                );

                return true;

            case AutorizacionResult::ESTADO_RECHAZADO:
                $comprobante->rechazar($codigo, $detalle, $ahora);

                return true;

            case AutorizacionResult::ESTADO_PENDIENTE:
                if ($actual === Comprobante::PENDIENTE) {
                    // PENDIENTE sobre PENDIENTE solo agrega una novedad cuando
                    // cambia el código conocido. El barrido automático no debe
                    // llenar el historial con repeticiones iguales.
                    $ultimoCodigo = $comprobante->ultimoEstado()?->codigo();
                    if ($codigo === null || $codigo === $ultimoCodigo) {
                        return false;
                    }

                    $comprobante->registrarNovedadPendiente($codigo, $detalle, $ahora);

                    return true;
                }

                $comprobante->marcarPendiente($codigo, $detalle, $ahora);

                return true;

            case AutorizacionResult::ESTADO_ERROR:
                $comprobante->marcarError($codigo, $detalle, $ahora);

                return true;
        }

        throw new DomainException('El resultado de ARCA tiene un estado desconocido.');
    }

    public function resumen(Comprobante $comprobante, bool $existente = false): ComprobanteEmitido
    {
        $id = $comprobante->id();
        if ($id === null) {
            throw new RuntimeException('El comprobante no tiene identidad persistida.');
        }

        $ultimo = $comprobante->ultimoEstado();

        return new ComprobanteEmitido(
            comprobanteId: $id,
            estado: $comprobante->estado(),
            referenciaExterna: $comprobante->referenciaExterna()->valor(),
            numero: $comprobante->numero(),
            cae: $comprobante->cae(),
            caeVencimiento: $comprobante->caeVencimiento(),
            codigo: $ultimo?->codigo(),
            mensaje: $ultimo?->detalle(),
            existente: $existente,
        );
    }

    private function codigo(AutorizacionResult $resultado): ?string
    {
        $codigo = $resultado->codigo === null ? null : trim($resultado->codigo);

        return $codigo === null || $codigo === '' ? null : mb_substr($codigo, 0, 20);
    }

    private function detalle(AutorizacionResult $resultado): ?string
    {
        $partes = [];

        if ($resultado->mensaje !== null && trim($resultado->mensaje) !== '') {
            $partes[] = trim($resultado->mensaje);
        }

        foreach ($resultado->observaciones as $observacion) {
            $observacion = trim((string) $observacion);
            if ($observacion !== '') {
                $partes[] = $observacion;
            }
        }

        $partes = array_values(array_unique($partes));

        return $partes === [] ? null : implode("\n", $partes);
    }
}
