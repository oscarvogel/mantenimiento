<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;
use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Domain\Trips\Trip;
use DomainException;

final class ListOperationalTrips
{
    /** Tamaño de página por defecto del listado (#532). */
    public const DEFAULT_PER_PAGE = 25;

    /** Tamaños de página que el operador puede elegir. Cualquier otro valor se rechaza. */
    public const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    private const STATUS_LABELS = [
        Trip::PLANIFICADO => 'Planificado',
        Trip::EN_CURSO => 'En curso',
        Trip::FINALIZADO => 'Finalizado',
        Trip::CANCELADO => 'Cancelado',
    ];

    /**
     * Estado derivado que el listado ofrece como filtro: el recorrido terminó
     * pero el viaje sigue en curso porque todavía no se lo cerró.
     */
    private const DERIVED_STATUS_LABELS = [
        OperationalTripFilters::PENDIENTE_CIERRE => 'Recorrido cerrado, falta cerrar el viaje',
    ];

    public function __construct(
        private readonly OperationalTripReadModel $readModel,
        private readonly ?EstadoFacturacionDeViaje $estadoFacturacion = null,
        private readonly ?TramoFacturableReader $tramosFacturables = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, OperationalTripFilters $filters, int $page = 1, int $perPage = self::DEFAULT_PER_PAGE): array
    {
        if ($actor->isSuperAdmin() || $actor->companyId() === null || ! $actor->hasPermission('viajes.ver')) {
            throw new DomainException('No tenés permiso para consultar viajes.');
        }
        if ($page < 1) {
            throw new DomainException('La página de viajes solicitada no es válida.');
        }
        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            throw new DomainException('La cantidad de viajes por página no es válida.');
        }

        $companyId = $actor->companyId();
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        $canOperate = $actor->hasPermission('viajes.operar');
        $canMarkSettlementPaid = $actor->hasPermission(MarkTripSettlementPaid::PERMISSION);
        if ($branchIds === []) {
            return $this->payload($filters, [], [], [], [], 0, 1, $perPage, $canOperate, $canMarkSettlementPaid);
        }

        $branches = $this->readModel->branches($companyId, $branchIds);
        $equipment = $this->readModel->equipmentOptions($companyId, $branchIds);
        $drivers = $this->readModel->driverOptions($companyId, $branchIds);
        $result = $this->readModel->list($companyId, $branchIds, $filters, $page, $perPage);

        // Una página posterior a la última (por ejemplo, un enlace guardado
        // cuando había más viajes) muestra la última página con datos en lugar
        // de una grilla vacía que contradice el total.
        $lastPage = max(1, (int) ceil($result['total'] / $perPage));
        if ($page > $lastPage) {
            $page = $lastPage;
            $result = $this->readModel->list($companyId, $branchIds, $filters, $page, $perPage);
        }

        $result['items'] = $this->conFacturacion($companyId, $branchIds, $result['items']);

        return $this->payload($filters, $branches, $equipment, $drivers, $result['items'], $result['total'], $page, $perPage, $canOperate, $canMarkSettlementPaid);
    }

    /**
     * Indicador de facturación para los viajes visibles. En esta versión es
     * solo un indicador: no se filtra por estado de facturación.
     *
     * Usa la misma regla que la ficha: cada tramo activo se evalúa con
     * `TramoFacturableReader` (¿puede facturarse?) y los vínculos con
     * `EstadoFacturacionDeViaje`, y el agregado lo decide
     * `EstadoFacturacionDeViajeResumen::porTramos()`. Se consulta la página
     * visible (acotada a 25 viajes por defecto y 100 como máximo); los tramos
     * se leen por viaje con el contrato existente de Facturación y los estados
     * de todos los tramos de la página en una sola llamada. Si no se inyecta
     * el lector de tramos se conserva el cálculo viejo por conteos, para no
     * romper llamadores previos.
     *
     * @param list<int>|null $branchIds
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function conFacturacion(int $companyId, ?array $branchIds, array $items): array
    {
        if ($this->estadoFacturacion === null || $items === []) {
            return $items;
        }

        if ($this->tramosFacturables === null) {
            return $this->conFacturacionPorConteos($companyId, $items);
        }

        $tramosPorViaje = [];
        $tramoIds = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $tramos = $this->tramosFacturables->tramosDeViaje($companyId, $id, $branchIds);
            $tramosPorViaje[$id] = $tramos;
            foreach (array_keys($tramos) as $tramoId) {
                $tramoIds[(int) $tramoId] = true;
            }
        }
        $estados = $this->estadoFacturacion->porTramos($companyId, array_keys($tramoIds));

        foreach ($items as &$item) {
            $id = (int) $item['id'];
            $resumenTramos = [];
            foreach ($tramosPorViaje[$id] ?? [] as $tramoId => $tramo) {
                $resumenTramos[] = [
                    'facturable' => $tramo->puedeFacturar,
                    'estado' => ($estados[(int) $tramoId] ?? null)?->estado,
                ];
            }
            $estado = EstadoFacturacionDeViajeResumen::porTramos(
                (string) ($item['estado'] ?? '') === Trip::CANCELADO,
                $resumenTramos,
            );
            $item['facturacion_estado'] = $estado;
            $item['facturacion_label'] = EstadoFacturacionDeViajeResumen::label($estado);
        }
        unset($item);

        return $items;
    }

    /**
     * Cálculo anterior por conteos, conservado solo para llamadores que no
     * inyectan `TramoFacturableReader`.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function conFacturacionPorConteos(int $companyId, array $items): array
    {
        $viajeIds = array_map(static fn (array $item): int => (int) $item['id'], $items);
        $resumen = $this->estadoFacturacion->resumenPorViajes($companyId, $viajeIds);

        foreach ($items as &$item) {
            $id = (int) $item['id'];
            $conteos = $resumen[$id] ?? ['autorizados' => 0, 'pendientes' => 0];
            $estado = EstadoFacturacionDeViajeResumen::porConteos(
                (string) ($item['estado'] ?? '') === Trip::CANCELADO,
                (int) ($item['tramos'] ?? 0),
                (int) $conteos['autorizados'],
                (int) $conteos['pendientes'],
            );
            $item['facturacion_estado'] = $estado;
            $item['facturacion_label'] = EstadoFacturacionDeViajeResumen::label($estado);
        }
        unset($item);

        return $items;
    }

    /**
     * @param list<array{id:int,code:string,name:string}> $branches
     * @param list<array{value:string,label:string,hint:string}> $equipment
     * @param list<array{id:int,label:string}> $drivers
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function payload(
        OperationalTripFilters $filters,
        array $branches,
        array $equipment,
        array $drivers,
        array $rows,
        int $total,
        int $page,
        int $perPage,
        bool $canOperate,
        bool $canMarkSettlementPaid = false,
    ): array {
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $from = $total === 0 ? 0 : (($page - 1) * $perPage) + 1;
        $to = $total === 0 ? 0 : min($total, $page * $perPage);

        return [
            'filters' => $filters->toArray() + ['branchName' => $this->branchName($branches, $filters->branchId)],
            'options' => [
                'branches' => $branches,
                'equipment' => $equipment,
                'drivers' => $drivers,
                'statuses' => array_map(
                    static fn (string $key, string $label): array => ['value' => $key, 'label' => $label],
                    array_keys(self::STATUS_LABELS + self::DERIVED_STATUS_LABELS),
                    array_values(self::STATUS_LABELS + self::DERIVED_STATUS_LABELS),
                ),
                // El pago de la liquidación del chofer es un filtro aparte del
                // estado del viaje: un viaje finalizado puede estar pagado o no.
                'settlements' => [
                    ['value' => '', 'label' => 'Todos'],
                    ['value' => OperationalTripFilters::LIQUIDACION_PENDIENTE, 'label' => 'Pendiente de pago'],
                    ['value' => OperationalTripFilters::LIQUIDACION_PAGADA, 'label' => 'Liquidación pagada'],
                ],
            ],
            'statusLabels' => self::STATUS_LABELS,
            'trips' => $rows,
            'pagination' => [
                'page' => $page,
                'perPage' => $perPage,
                'perPageOptions' => self::PER_PAGE_OPTIONS,
                'total' => $total,
                'pages' => $pages,
                'from' => $from,
                'to' => $to,
            ],
            // Distingue «todavía no hay viajes» de «ningún viaje cumple los filtros».
            'hasActiveFilters' => $filters->hasActiveFilters(),
            'links' => [
                'index' => base_url('viajes/operativos'),
                'dashboard' => base_url('viajes/operativos/dashboard'),
                'create' => base_url('viajes/operativos/nuevo'),
                'history' => base_url('viajes'),
            ],
            'canOperate' => $canOperate,
            'canMarkSettlementPaid' => $canMarkSettlementPaid,
        ];
    }

    /** @param list<array{id:int,code:string,name:string}> $branches */
    private function branchName(array $branches, ?int $branchId): ?string
    {
        if ($branchId === null) {
            return null;
        }
        foreach ($branches as $branch) {
            if ($branch['id'] === $branchId) {
                return $branch['name'];
            }
        }

        return null;
    }
}
