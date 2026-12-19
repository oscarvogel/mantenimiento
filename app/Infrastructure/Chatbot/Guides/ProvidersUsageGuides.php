<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas de Proveedores y talleres.
 *
 * El contenido sale de ProvidersIndexPage.vue y las rutas declaradas en
 * app/Config/Routes.php.
 */
final class ProvidersUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'maintenance';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->manageGuide(),
        ];
    }

    private function manageGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'proveedores.gestionar',
            module: 'maintenance',
            title: 'Cargar y mantener proveedores y talleres',
            whenToUse: 'Cuando hay que dar de alta un proveedor o un taller (propio o externo), corregir sus datos o reactivarlo para poder documentar servicios, repuestos y garantías. No usar para cargar el trabajo de una orden.',
            summary: 'El catálogo distingue proveedores de talleres con la misma ficha: razón social, CUIT, contacto, especialidad y si es solo proveedor, solo taller o ambos.',
            steps: [
                'Entrá al módulo Mantenimiento → Proveedores y talleres.',
                'Desplegá el formulario de alta y completá razón social, CUIT, dirección, teléfono, email y especialidad.',
                'Marcá si es proveedor, taller propio o ambas cosas.',
                'Sumá observaciones si ayudan a identificarlo (rubro, contacto habitual) y guardá.',
                'Buscá proveedores existentes con el buscador (q) antes de crear uno nuevo para no duplicar.',
            ],
            requiredData: [
                'La razón social del proveedor o taller',
            ],
            preconditions: [
                'Crear y editar requiere el permiso de edición de proveedores; sin ese permiso solo se consulta.',
                'El proveedor se usa después en órdenes (repuestos, mano de obra externa y garantías): conviene cargarlo antes de documentar el trabajo.',
            ],
            commonBlocks: [
                'Si el formulario de alta no aparece, tu cuenta no puede editar proveedores.',
                'Un proveedor inactivo no debe usarse para documentación nueva: revisá su estado en la ficha antes de cargarlo en una orden.',
            ],
            menuPath: 'Mantenimiento → Proveedores → Proveedores y talleres',
            routePath: 'mantenimiento/proveedores',
            routeLabel: 'Ir a proveedores y talleres',
            permission: 'proveedores.ver',
            relatedKeys: [],
            actionPermission: 'proveedores.editar',
        );
    }
}
