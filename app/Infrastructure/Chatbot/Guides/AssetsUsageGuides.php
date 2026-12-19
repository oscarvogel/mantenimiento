<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas de Equipos (padrón de activos).
 *
 * El contenido sale de AssetsIndexPage.vue, la ficha del equipo y las rutas
 * declaradas en app/Config/Routes.php.
 */
final class AssetsUsageGuides implements UsageGuideProvider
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
            $this->createGuide(),
            $this->recordGuide(),
        ];
    }

    private function createGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'equipos.alta',
            module: 'maintenance',
            title: 'Dar de alta un equipo nuevo',
            whenToUse: 'Cuando hay que incorporar un tractor, camión, semirremolque u otro equipo al padrón para poder operarlo, cargarle lecturas o asignarle planes. No usar para editar datos de un equipo ya cargado.',
            summary: 'El alta crea el equipo en la sucursal elegida con su código interno y queda listo para lecturas, planes y viajes; el semirremolque se engancha al tractor después, desde la ficha o el alta del viaje.',
            steps: [
                'Entrá al módulo Mantenimiento → Equipos y hacé clic en «Nuevo equipo» (solo visible con permiso de edición).',
                'Elegí la sucursal y el tipo de equipo (obligatorios): el tipo define si controla kilómetros, horas o ambos.',
                'Cargá el código interno (obligatorio) y la patente si la tiene.',
                'Completá marca y modelo (el modelo se habilita al elegir la marca), fecha de alta (obligatoria), año, chasis, motor y observaciones.',
                'Si el equipo informa combustible por telemetría, cargá la capacidad total de tanques en litros.',
                'Presioná «Crear equipo»: el equipo queda en el padrón de la sucursal y ya se le pueden cargar lecturas y asignar servicios.',
            ],
            requiredData: [
                'Sucursal',
                'Tipo de equipo',
                'Código interno',
                'Fecha de alta',
            ],
            preconditions: [
                'Tipos de equipo, marcas y modelos deben estar cargados en los maestros de equipos (Mantenimiento → Maestros de equipos); sin marca no se puede elegir modelo.',
                'Se necesita el permiso de edición de equipos para crear; sin ese permiso el botón «Nuevo equipo» no aparece.',
                'El código interno identifica al equipo en todo el sistema (lecturas, planes, viajes): conviene cargarlo igual que el de la flota física.',
            ],
            commonBlocks: [
                'Si falta la sucursal, el tipo, el código interno o la fecha de alta, el formulario no deja crear el equipo.',
                'El campo Modelo queda deshabilitado hasta elegir una Marca.',
                'Para buscar un equipo ya cargado usá los filtros por código/patente, tipo, marca, sucursal o estado antes de crear uno duplicado.',
            ],
            menuPath: 'Mantenimiento → Equipos → Nuevo equipo',
            routePath: 'mantenimiento/equipos',
            routeLabel: 'Ir a equipos',
            permission: 'equipos.ver',
            relatedKeys: ['equipos.ficha'],
            actionPermission: 'equipos.editar',
        );
    }

    private function recordGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'equipos.ficha',
            module: 'maintenance',
            title: 'Ficha del equipo: editar, chofer actual, QR y plan',
            whenToUse: 'Cuando hay que corregir datos de un equipo, ver o imprimir su QR, regenerarlo, asignarle el servicio preventivo o ver/cambiar el chofer asignado. No usar para crear un equipo nuevo.',
            summary: 'La ficha concentra identidad y estado del equipo: desde ahí se edita, se opera (lecturas y datos de uso), se asigna plan y se gestiona el QR del tablero.',
            steps: [
                'Desde Equipos, abrí la ficha con «Ficha» en la fila del equipo (o «Ver ficha» en la vista de tarjetas).',
                'Editá los datos básicos del equipo y guardá los cambios.',
                'Para el QR del tablero: «Ver QR» lo muestra; «Regenerar QR» lo reemplaza y el QR anterior deja de funcionar de inmediato (el sistema lo confirma antes).',
                'Para el preventivo: «Asignar plan» desde el menú de acciones lleva directo a asignar el servicio al equipo.',
                'El chofer actual del equipo se asigna o se desvincula desde la ficha (requiere permiso de edición de empleados).',
            ],
            requiredData: [
                'El equipo ya debe estar dado de alta en el padrón',
                'Para regenerar el QR, acceso al equipo físico para pegar el nuevo código',
            ],
            preconditions: [
                'Ver la ficha requiere permiso de visualización de equipos; editar, regenerar el QR o asignar plan requiere el permiso de edición.',
                'Asignar o desvincular el chofer actual del equipo requiere además el permiso de edición de empleados.',
                'Un equipo dado de baja conserva su historial: la baja no borra lecturas, planes ni órdenes.',
            ],
            commonBlocks: [
                'Si «Regenerar QR» no aparece, tu cuenta no puede editar equipos.',
                'Regenerar el QR invalida el anterior inmediatamente: los códigos ya impresos dejan de servir para la lectura por QR.',
                'Si el equipo no aparece en el listado, revisá los filtros de tipo, marca, sucursal y estado antes de darlo de alta de nuevo.',
            ],
            menuPath: 'Mantenimiento → Equipos → Ficha',
            routePath: 'mantenimiento/equipos/(:num)',
            routeLabel: 'Ir a la ficha del equipo',
            permission: 'equipos.ver',
            relatedKeys: ['equipos.alta', 'planes.asignar', 'lecturas.cargar'],
            actionPermission: 'equipos.editar',
        );
    }
}
