<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\Port\ComprobanteViajeRepository;
use App\Application\Facturacion\TramoFacturable;
use DomainException;

/**
 * Repositorio en memoria del vínculo comprobante ↔ tramo. Reproduce el único
 * (`empresa_id`, `tramo_id`) y la idempotencia del mismo comprobante.
 */
final class InMemoryComprobanteViajeRepository implements ComprobanteViajeRepository
{
    /** @var array<string, array{comprobante_id:int,viaje_id:int,tramo_id:int,cliente_id:int,importe_facturado:string}> */
    private array $links = [];

    /** @var array<int, EstadoTramoFacturado> */
    private array $estados = [];

    public int $liberaciones = 0;

    public function vincular(int $companyId, int $comprobanteId, array $tramos, string $monedaComprobante): void
    {
        foreach ($tramos as $tramo) {
            $clave = $companyId . ':' . $tramo->tramoId;
            if (isset($this->links[$clave]) && $this->links[$clave]['comprobante_id'] !== $comprobanteId) {
                throw new DomainException('El tramo ' . $tramo->orden . ' ya se está facturando en otro comprobante. No se factura dos veces.');
            }

            $this->links[$clave] = [
                'comprobante_id' => $comprobanteId,
                'viaje_id' => $tramo->viajeId,
                'tramo_id' => $tramo->tramoId,
                'cliente_id' => (int) $tramo->clienteId,
                'importe_facturado' => $tramo->importeNeto($monedaComprobante),
            ];
        }
    }

    public function liberarPorComprobante(int $companyId, int $comprobanteId): int
    {
        $borrados = 0;
        foreach ($this->links as $clave => $link) {
            if (str_starts_with((string) $clave, $companyId . ':') && $link['comprobante_id'] === $comprobanteId) {
                unset($this->links[$clave]);
                unset($this->estados[$link['tramo_id']]);
                $borrados++;
            }
        }

        if ($borrados > 0) {
            $this->liberaciones++;
        }

        return $borrados;
    }

    public function estadoPorTramos(int $companyId, array $tramoIds): array
    {
        return array_filter(
            $this->estados,
            static fn (int $tramoId): bool => in_array($tramoId, $tramoIds, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    public function porComprobante(int $companyId, int $comprobanteId): array
    {
        $resultado = [];
        foreach ($this->links as $link) {
            if ($link['comprobante_id'] === $comprobanteId) {
                $resultado[] = [
                    'viaje_id' => $link['viaje_id'],
                    'tramo_id' => $link['tramo_id'],
                    'cliente_id' => $link['cliente_id'],
                    'importe_facturado' => $link['importe_facturado'],
                ];
            }
        }

        return $resultado;
    }

    /** @return array<string, array<string,mixed>> */
    public function links(): array
    {
        return $this->links;
    }

    public function registrarEstado(EstadoTramoFacturado $estado): void
    {
        $this->estados[$estado->tramoId] = $estado;
    }

    public function vincularTramo(
        TramoFacturable $tramo,
        int $comprobanteId,
        int $companyId = 7,
        string $monedaComprobante = 'PES',
    ): void {
        $this->links[$companyId . ':' . $tramo->tramoId] = [
            'comprobante_id' => $comprobanteId,
            'viaje_id' => $tramo->viajeId,
            'tramo_id' => $tramo->tramoId,
            'cliente_id' => (int) $tramo->clienteId,
            'importe_facturado' => $tramo->importeNeto($monedaComprobante),
        ];
    }

    public function sembrar(int $companyId, int $comprobanteId, int $tramoId, int $viajeId = 1, int $clienteId = 5): void
    {
        $this->links[$companyId . ':' . $tramoId] = [
            'comprobante_id' => $comprobanteId,
            'viaje_id' => $viajeId,
            'tramo_id' => $tramoId,
            'cliente_id' => $clienteId,
            'importe_facturado' => '1000.00',
        ];
    }
}
