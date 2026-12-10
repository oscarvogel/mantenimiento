<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\CostConcepts\CostConceptScope;
use App\Application\WorkOrders\CostConcepts\ListCostConcepts;
use App\Application\WorkOrders\CostConcepts\SaveCostConcept;
use App\Application\WorkOrders\CostConcepts\SaveServiceTypeCostTemplate;
use App\Application\WorkOrders\CostConcepts\SetCostConceptActive;
use App\Infrastructure\Identity\SessionActorContext;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterMaintenanceServiceCatalog;
use App\Infrastructure\WorkOrders\CodeIgniterCostConceptCatalog;
use CodeIgniter\HTTP\RedirectResponse;
use DomainException;
use Throwable;

/**
 * Catálogo de conceptos de costo y plantillas por tipo de servicio.
 *
 * Todo el circuito exige `costos_conceptos.ver`; las escrituras, `costos_conceptos.editar`.
 * Los permisos se crean sin asignar a ningún rol, así que la pantalla no existe para nadie
 * hasta que el administrador la habilite.
 */
final class CostConcepts extends BaseController
{
    public function index(): string
    {
        $actor = $this->actor();
        $catalog = $this->catalog();
        $companyId = CostConceptScope::companyId($actor);
        $canEdit = $actor->hasPermission('costos_conceptos.editar');

        $concepts = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['nombre'],
            'category' => (string) $row['categoria'],
            'unit' => (string) $row['unidad'],
            'unitPrice' => (string) $row['importe_unitario'],
            'editable' => (bool) $row['permite_editar_importe'],
            'active' => (bool) $row['activo'],
            'updateUrl' => base_url('mantenimiento/conceptos-costo/' . (int) $row['id']),
            'statusUrl' => base_url('mantenimiento/conceptos-costo/' . (int) $row['id'] . '/estado'),
        ], (new ListCostConcepts($catalog))->execute($actor, false));

        $services = [];
        foreach ((new CodeIgniterMaintenanceServiceCatalog(db_connect()))->listForCompany($companyId) as $service) {
            $serviceId = (int) $service['id'];
            $services[] = [
                'id' => $serviceId,
                'name' => (string) $service['nombre'],
                'active' => (int) ($service['activo'] ?? 1) === 1,
                'template' => array_map(static fn (array $line): array => [
                    'conceptId' => (int) $line['concepto_id'],
                    'name' => (string) $line['nombre'],
                    'category' => (string) $line['categoria'],
                    'unitPrice' => (string) $line['importe_unitario'],
                    'quantity' => (string) $line['cantidad'],
                ], $catalog->template($companyId, $serviceId)),
            ];
        }

        return $this->renderApp($actor, 'cost-concepts', 'cost-concepts', 'Conceptos de costo', [
            'concepts' => $concepts,
            'services' => $services,
            'canEdit' => $canEdit,
            'categories' => ['MANO_OBRA', 'REPUESTO', 'OTRO'],
            'urls' => [
                'index' => base_url('mantenimiento/conceptos-costo'),
                'create' => base_url('mantenimiento/conceptos-costo'),
                'template' => base_url('mantenimiento/conceptos-costo/plantilla'),
            ],
            'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
        ]);
    }

    public function create(): RedirectResponse
    {
        try {
            $id = $this->save()->execute($this->actor(), null, $this->payload());

            return redirect()->to('/mantenimiento/conceptos-costo')->with('success', 'Concepto #' . $id . ' creado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo crear el concepto de costo.');
        }
    }

    public function update(int $conceptId): RedirectResponse
    {
        try {
            $this->save()->execute($this->actor(), $conceptId, $this->payload());

            return redirect()->to('/mantenimiento/conceptos-costo')->with('success', 'Concepto actualizado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo actualizar el concepto de costo.');
        }
    }

    public function status(int $conceptId): RedirectResponse
    {
        try {
            $active = filter_var($this->request->getPost('activo'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($active === null) {
                throw new DomainException('El estado indicado no es válido.');
            }
            (new SetCostConceptActive($this->catalog()))->execute($this->actor(), $conceptId, $active);

            return redirect()->to('/mantenimiento/conceptos-costo')->with('success', $active ? 'Concepto activado.' : 'Concepto inactivado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cambiar el estado del concepto.');
        }
    }

    public function template(): RedirectResponse
    {
        try {
            $serviceTypeId = (int) $this->request->getPost('tipo_servicio_id');
            $rows = $this->request->getPost('conceptos');
            if (! is_array($rows)) {
                throw new DomainException('La plantilla enviada no es válida.');
            }

            (new SaveServiceTypeCostTemplate($this->catalog()))->execute($this->actor(), $serviceTypeId, array_values($rows));

            return redirect()->to('/mantenimiento/conceptos-costo')->with('success', 'Plantilla del servicio actualizada.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo guardar la plantilla del servicio.');
        }
    }

    /** @return array<string,mixed> */
    private function payload(): array
    {
        return [
            'nombre' => $this->request->getPost('nombre'),
            'categoria' => $this->request->getPost('categoria'),
            'unidad' => $this->request->getPost('unidad'),
            'importe_unitario' => $this->request->getPost('importe_unitario'),
            'permite_editar_importe' => $this->request->getPost('permite_editar_importe'),
        ];
    }

    private function actor(): ActorContext
    {
        $actor = (new SessionActorContext())->current();
        if ($actor === null) {
            throw new DomainException('No existe un contexto autenticado válido.');
        }

        return $actor;
    }

    private function catalog(): CodeIgniterCostConceptCatalog
    {
        return new CodeIgniterCostConceptCatalog(db_connect());
    }

    private function save(): SaveCostConcept
    {
        return new SaveCostConcept($this->catalog());
    }

    private function failure(Throwable $exception, string $fallback): RedirectResponse
    {
        if (! $exception instanceof DomainException) {
            log_message('error', 'Falló el catálogo de conceptos de costo: {message}', ['message' => $exception->getMessage()]);
        }

        return redirect()->to('/mantenimiento/conceptos-costo')->withInput()->with(
            'error',
            $exception instanceof DomainException ? $exception->getMessage() : $fallback,
        );
    }
}
