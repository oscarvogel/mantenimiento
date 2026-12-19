<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas de Empleados / choferes.
 *
 * El contenido sale de EmployeesIndexPage.vue, EmployeeFormModal.vue y las
 * rutas declaradas en app/Config/Routes.php. Si una pantalla o un mensaje
 * cambia, se actualiza acá y queda cubierto por el test de consistencia de rutas.
 */
final class EmployeesUsageGuides implements UsageGuideProvider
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
            $this->manageGuide(),
        ];
    }

    private function createGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'empleados.alta',
            module: 'maintenance',
            title: 'Dar de alta un empleado o chofer nuevo',
            whenToUse: 'Cuando el operario necesita crear un chofer o empleado nuevo que todavía no existe en el sistema, por ejemplo para poder asignarlo a un viaje. No usar si la persona ya está cargada y solo hay que editar sus datos o darle de baja.',
            summary: 'Los choferes se dan de alta como empleados: el alta es el registro de personal de la empresa, y recién después el chofer activo aparece seleccionable en el alta de un viaje.',
            steps: [
                'Entrá al módulo Mantenimiento → Empleados / choferes.',
                'Hacé clic en «Nuevo empleado» (solo visible con permiso de edición de empleados).',
                'Completá el nombre (obligatorio), apellido, documento, CUIL, legajo y fecha de ingreso.',
                'Cargá el celular/WhatsApp: se usa para los avisos de vencimientos cuando el empleado está asignado como chofer a un equipo.',
                'Sumá el email, observaciones y foto si aplica, y guardá.',
                'Verificá que quede en estado Activo: solo los choferes activos se pueden elegir al crear un viaje.',
            ],
            requiredData: [
                'Nombre (único dato marcado obligatorio en el formulario)',
                'Documento, CUIL y legajo, si se conocen',
                'Celular/WhatsApp para los avisos de vencimiento como chofer',
            ],
            preconditions: [
                'Se necesita el permiso de edición de empleados para crear; sin ese permiso el botón «Nuevo empleado» no aparece.',
                'El empleado se crea dentro de la empresa del usuario: no se puede dar de alta en otra empresa.',
                'Para asignarlo a un viaje, el chofer debe existir y estar activo (el alta de viaje lo bloquea si no).',
            ],
            commonBlocks: [
                'Si no ves «Nuevo empleado», tu cuenta no tiene permiso para crear empleados: pedilo a un administrador.',
                'Si el chofer quedó en estado Baja, no aparece como opción válida al crear un viaje: hay que reactivarlo desde la ficha.',
                'El buscador filtra por nombre, documento o legajo y por estado (Activos o Dados de baja): si no lo encontrás, cambiá el filtro de estado.',
            ],
            menuPath: 'Mantenimiento → Empleados / choferes → Nuevo empleado',
            routePath: 'mantenimiento/empleados',
            routeLabel: 'Ir a empleados y choferes',
            permission: 'empleados.ver',
            relatedKeys: ['empleados.gestion', 'viajes.crear'],
            actionPermission: 'empleados.editar',
        );
    }

    private function manageGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'empleados.gestion',
            module: 'maintenance',
            title: 'Editar, buscar o dar de baja a un empleado',
            whenToUse: 'Cuando hay que corregir datos de un empleado o chofer ya cargado, cambiar su foto, consultar su historial de asignaciones o darlo de baja. No usar para crear una persona nueva (eso es el alta).',
            summary: 'La ficha del empleado concentra sus datos, su foto y su historial de asignaciones a equipos; la baja lo retira de las asignaciones sin borrar el historial.',
            steps: [
                'Entrá al módulo Mantenimiento → Empleados / choferes y buscá por nombre, documento o legajo.',
                'Filtrá por estado: Activos por defecto, o Dados de baja para ver a quienes ya no están.',
                'Con el botón Editar (lápiz) abrís el mismo formulario del alta: corregí los datos, cambiá la foto si hace falta y guardá.',
                'Desde la ficha podés revisar vencimientos del empleado (acciones Guardar/Retirar) y su historial de asignaciones como chofer.',
                'Para dar de baja, usá la acción de baja de la ficha y confirmala: el empleado deja de estar Activo y ya no se ofrece para asignar a viajes ni equipos.',
            ],
            requiredData: [
                'El nombre, documento o legajo para ubicarlo en el buscador',
                'El motivo operativo de la baja, si corresponde informarlo al equipo',
            ],
            preconditions: [
                'Ver y buscar requiere permiso de visualización de empleados; editar, dar de baja y tocar vencimientos requiere el permiso de edición.',
                'Un empleado dado de baja conserva su historial de asignaciones: la baja no borra registros.',
            ],
            commonBlocks: [
                'Si el botón Editar no aparece, tu cuenta solo puede consultar empleados sin modificarlos.',
                'Un chofer en estado Baja no se puede asignar a un viaje nuevo aunque aparezca en el buscador con el filtro de dados de baja.',
                'Si buscás y no aparece, probá con el documento o el legajo, o cambiá el filtro de estado a Dados de baja.',
            ],
            menuPath: 'Mantenimiento → Empleados / choferes → Editar',
            routePath: 'mantenimiento/empleados',
            routeLabel: 'Ir a empleados y choferes',
            permission: 'empleados.ver',
            relatedKeys: ['empleados.alta'],
            actionPermission: 'empleados.editar',
        );
    }
}
