<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas de planes preventivos.
 *
 * El contenido sale de PreventivePlansPage.vue, la ficha del equipo y las
 * rutas declaradas en app/Config/Routes.php.
 */
final class PreventiveUsageGuides implements UsageGuideProvider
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
            $this->assignGuide(),
            $this->generateOrderGuide(),
        ];
    }

    private function assignGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'planes.asignar',
            module: 'maintenance',
            title: 'Asignar un servicio preventivo a un equipo',
            whenToUse: 'Cuando hay que ponerle a un equipo su plan de mantenimiento preventivo (qué servicio, con qué base de fecha, kilómetros u horas y qué anticipación). No usar para generar la orden de un plan que ya está próximo o vencido.',
            summary: 'El plan se asigna desde el equipo: elegir el tipo de servicio y sus bases define cuándo el sistema lo va a marcar próximo o vencido según fecha, km u horas, lo que venza primero.',
            steps: [
                'Entrá a Mantenimiento → Equipos y abrí la ficha del equipo (o usá «Asignar servicios desde Equipos» en la pantalla de Planes).',
                'Desde «Más acciones» elegí «Asignar plan» / asignar servicios.',
                'Elegí el tipo de servicio a asignar (sale de Servicios / biblioteca de tareas, ya cargado).',
                'Definí las bases del plan: fecha de última realización y/o km u horas de referencia, con la anticipación en días, km u horas que prefieras.',
                'Guardá la asignación: el equipo pasa a tener ese plan en su circuito preventivo.',
            ],
            requiredData: [
                'El equipo',
                'El tipo de servicio a asignar',
                'Las bases de medición del plan (fecha, km y/u horas) y su anticipación',
            ],
            preconditions: [
                'Asignar servicios requiere el permiso de edición de planes; sin ese permiso la acción no aparece.',
                'El tipo de servicio debe existir en Servicios (biblioteca) antes de asignarlo.',
                'El equipo debe estar activo en el padrón.',
            ],
            commonBlocks: [
                'Si no encontrás el tipo de servicio, cargalo primero desde Servicios (tipos de servicio y tareas).',
                'Un plan sin bases de fecha/km/horas no puede calcular próximo vencimiento: el sistema lo muestra sin datos suficientes.',
                'El plan vence por el primer criterio alcanzado entre fecha, kilómetros u horas según sus bases.',
            ],
            menuPath: 'Mantenimiento → Equipos → Asignar plan',
            routePath: 'mantenimiento/planes',
            routeLabel: 'Ir a planes preventivos',
            permission: 'planes.ver',
            relatedKeys: ['planes.generar_ot', 'equipos.ficha'],
            actionPermission: 'planes.editar',
        );
    }

    private function generateOrderGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'planes.generar_ot',
            module: 'maintenance',
            title: 'Generar la orden de trabajo de un plan preventivo',
            whenToUse: 'Cuando un plan preventivo está próximo a vencer o ya venció y hay que abrir su orden de trabajo en el taller. No usar para crear una orden correctiva sin plan.',
            summary: 'Desde Planes se genera la OT del servicio en un clic; la orden nace para ejecutarla en Órdenes de trabajo y al cerrarla actualiza la base del plan.',
            steps: [
                'Entrá a Mantenimiento → Planes y filtrá por equipo, sucursal o estado.',
                'Ubicá el plan próximo o vencido y presioná «Generar OT».',
                'La orden queda creada en Órdenes de trabajo: asignala, iniciarla y ejecutá las tareas del servicio.',
                'Al cerrar la OT, las bases del plan se actualizan con la realización (fecha y lectura) y el próximo vencimiento se recalcula.',
                'Si el servicio ya se hizo por fuera, usá «Actualizar» en el plan y «Guardar última realización» con la fecha.',
            ],
            requiredData: [
                'El plan preventivo próximo o vencido',
                'Al cerrar la OT: las tareas con su detalle/trabajo realizado y la lectura del equipo',
            ],
            preconditions: [
                'Generar la OT requiere permiso de edición de órdenes; ver los planes requiere el permiso de visualización de planes.',
                'El cierre de la OT preventiva actualiza las bases del plan dentro de la misma operación: sin cerrar, el plan sigue figurando pendiente.',
            ],
            commonBlocks: [
                'Si un plan no tiene datos para calcular vencimiento (sin bases cargadas), no hay próximo a generar: primero asigná o completá sus bases.',
                'El botón «Generar OT» no aparece si tu cuenta no puede editar órdenes.',
                'Cerrar una OT sin los datos requeridos (tareas, lectura) no actualiza el plan: el sistema lo bloquea.',
            ],
            menuPath: 'Mantenimiento → Planes → Generar OT',
            routePath: 'mantenimiento/planes',
            routeLabel: 'Ir a planes preventivos',
            permission: 'planes.ver',
            relatedKeys: ['planes.asignar', 'ordenes.ciclo'],
            actionPermission: 'ordenes.editar',
        );
    }
}
