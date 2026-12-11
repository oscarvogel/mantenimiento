<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;

/**
 * Prepara el formulario de emisión: catálogo de alícuotas de la empresa,
 * tipos de comprobante, conceptos, monedas y la referencia externa de
 * idempotencia.
 *
 * La referencia se genera una sola vez al abrir el formulario y se reutiliza
 * en el reintento. Si el operador recarga la pantalla, se genera otra: lo que
 * no puede pasar es reemitir con una referencia distinta después de un
 * resultado incierto.
 */
final class GetComprobanteForm
{
    public function __construct(private readonly ComprobanteReadModel $readModel)
    {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor): array
    {
        $companyId = FacturacionAccess::emit($actor);

        return [
            'today' => date('Y-m-d'),
            'referenciaExterna' => $this->referencia(),
            'defaultTipo' => 11,
            'defaultPuntoVenta' => 1,
            'tipos' => $this->types(),
            'conceptos' => [
                ['value' => 1, 'label' => 'Productos'],
                ['value' => 2, 'label' => 'Servicios'],
                ['value' => 3, 'label' => 'Productos y servicios'],
            ],
            'monedas' => [
                ['value' => 'PES', 'label' => 'Pesos'],
                ['value' => 'DOL', 'label' => 'Dólares'],
                ['value' => 'EUR', 'label' => 'Euros'],
            ],
            'alicuotas' => $this->readModel->alicuotas($companyId),
        ];
    }

    /**
     * Referencia opaca y única por formulario. El índice único por empresa es
     * la garantía final: dos envíos con la misma referencia producen un solo
     * comprobante.
     */
    private function referencia(): string
    {
        return 'fact-' . bin2hex(random_bytes(16));
    }

    /** @return list<array{value:int,label:string}> */
    private function types(): array
    {
        $types = [];
        foreach (ComprobanteFilters::TIPOS_EMITIBLES as $value) {
            $types[] = ['value' => $value, 'label' => ComprobanteFilters::TIPOS[$value]];
        }

        return $types;
    }
}
