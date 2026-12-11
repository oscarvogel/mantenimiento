<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;

/**
 * Listado de comprobantes de venta con filtros por cliente/número, tipo,
 * estado y período. La lectura siempre queda acotada a la empresa del actor.
 */
final class ListComprobantes
{
    public function __construct(private readonly ComprobanteReadModel $readModel)
    {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, ComprobanteFilters $filters): array
    {
        $companyId = FacturacionAccess::view($actor);
        $page = $this->readModel->list($companyId, $filters);

        return $page + [
            'filters' => $filters->toQuery(),
            'canEmit' => $actor->hasPermission(FacturacionAccess::EMIT),
            'canPrint' => $actor->hasPermission(FacturacionAccess::PRINT),
            'statuses' => [
                ['value' => 'BORRADOR', 'label' => 'Borrador'],
                ['value' => 'AUTORIZADO', 'label' => 'Autorizado'],
                ['value' => 'RECHAZADO', 'label' => 'Rechazado'],
                ['value' => 'PENDIENTE', 'label' => 'Pendiente'],
                ['value' => 'ERROR', 'label' => 'Error'],
            ],
            'types' => $this->types(),
        ];
    }

    /** @return list<array{value:int,label:string}> */
    private function types(): array
    {
        $types = [];
        foreach (ComprobanteFilters::TIPOS as $value => $label) {
            $types[] = ['value' => $value, 'label' => $label];
        }

        return $types;
    }
}
