<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas de Órdenes de trabajo.
 *
 * El contenido sale de WorkOrdersIndexPage.vue,
 * CorrectiveWorkRegistrationModal.vue, WorkOrderClosureModal.vue,
 * WorkOrderDocumentImportPage.vue y las rutas de app/Config/Routes.php.
 */
final class WorkOrdersUsageGuides implements UsageGuideProvider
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
            $this->correctiveGuide(),
            $this->lifecycleGuide(),
            $this->importDocumentGuide(),
        ];
    }

    private function correctiveGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'ordenes.registrar_correctivo',
            module: 'maintenance',
            title: 'Registrar un trabajo correctivo ya realizado',
            whenToUse: 'Cuando un trabajo correctivo ya se hizo (por ejemplo una reparación de urgencia) y todavía no figura como orden en el sistema. No usar para abrir una orden de trabajo que recién va a ejecutarse desde una solicitud o un plan.',
            summary: 'El registro rápido de correctivo carga equipo, fecha, problema, trabajo realizado, costos y evidencia en un solo formulario pensado para lo ya hecho.',
            steps: [
                'Entrá al módulo Mantenimiento → Órdenes de trabajo y hacé clic en «Registrar correctivo».',
                'Buscá y elegí el equipo (obligatorio).',
                'Cargá la fecha del trabajo (obligatoria), la prioridad, el problema o motivo (obligatorio) y el trabajo realizado (obligatorio).',
                'Si querés, asigná un responsable y completá observaciones.',
                'Informá la lectura al realizar el trabajo (km y/u horas, según el equipo) y los costos: mano de obra, repuestos y otros costos.',
                'Si colocaste repuestos, cargalos en la sección de repuestos (descripción, código, cantidad, precio, marca y garantía en fecha/km).',
                'Adjuntá la evidencia opcional (PDF, JPG, PNG o WEBP: remito, foto o comprobante) y guardá.',
            ],
            requiredData: [
                'Equipo',
                'Fecha del trabajo',
                'Problema / motivo',
                'Trabajo realizado',
            ],
            preconditions: [
                'Crear la correctiva requiere el permiso de edición de órdenes.',
                'El equipo debe existir en el padrón y estar activo en tu sucursal.',
            ],
            commonBlocks: [
                'Sin equipo, fecha, problema o trabajo realizado el formulario no deja guardar.',
                'Si el equipo controla km u horas, la lectura al realizar el trabajo ayuda a que el rendimiento y el preventivo queden consistentes.',
                'Si el trabajo todavía no se hizo, no uses este registro: primero creá la orden desde la solicitud o el plan y ejecutala desde Órdenes.',
            ],
            menuPath: 'Mantenimiento → Órdenes de trabajo → Registrar correctivo',
            routePath: 'mantenimiento/ordenes',
            routeLabel: 'Ir a órdenes de trabajo',
            permission: 'ordenes.ver',
            relatedKeys: ['ordenes.ciclo'],
            actionPermission: 'ordenes.editar',
        );
    }

    private function lifecycleGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'ordenes.ciclo',
            module: 'maintenance',
            title: 'Ejecutar y cerrar una orden de trabajo',
            whenToUse: 'Cuando hay que trabajar sobre una orden ya creada: iniciarla, esperar repuestos, completarla y cerrarla, o anularla. No usar para registrar un trabajo ya terminado que nunca tuvo orden (eso es el registro rápido de correctivo).',
            summary: 'La orden avanza por estados: Emitida → En proceso (Iniciar) → Esperando repuestos/Reanudar → Cierre con tareas, lectura y costos. El cierre de una preventiva actualiza el plan; el de una correctiva exige causa, acción y resultado.',
            steps: [
                'En Órdenes de trabajo buscá la orden por número, equipo o patente.',
                'Con la orden en estado Emitida, presioná «Iniciar» para pasarla a En proceso.',
                'Si falta un repuesto, usá «Esperar repuestos» (queda en Espera) y «Reanudar» cuando llegue.',
                'Completá cada tarea con su detalle y el trabajo realizado (mínimo 5 caracteres: qué se reparó o reemplazó).',
                'Cerrá la orden desde «Cerrar»: informá la lectura del equipo, los costos por concepto (concepto, cantidad e importe unitario), mano de obra, repuestos/otros costos y, si aplica, los repuestos colocados con su garantía.',
                'Una correctiva no cierra sin causa, acción y resultado; una preventiva actualiza las bases del plan al cerrar.',
                'La orden cerrada se puede imprimir desde el listado. Si hay que anularla, usá la anulación con motivo (mínimo 5 caracteres) en vez de borrarla.',
            ],
            requiredData: [
                'El trabajo realizado por tarea (mínimo 5 caracteres)',
                'La lectura del equipo al cerrar (km y/u horas, según controle)',
                'Los costos aplicados por concepto cuando correspondan',
                'El motivo de anulación, solo si se anula la orden',
            ],
            preconditions: [
                'Iniciar, esperar, reanudar y anular requieren el permiso de edición de órdenes; cerrar requiere además el permiso de cierre.',
                'Con solo el permiso de «Mi trabajo» ves únicamente las órdenes asignadas a vos.',
                'Una orden no finaliza sin los datos requeridos por el cierre.',
            ],
            commonBlocks: [
                'Si el botón Cerrar no aparece, tu cuenta no tiene permiso de cierre de órdenes.',
                'El detalle/trabajo de cada tarea exige mínimo 5 caracteres: el sistema lo indica en el propio campo.',
                'Sin lectura cargada al cerrar, el km/horas del equipo no se actualiza y el preventivo puede quedar desfasado.',
                'La anulación pide un motivo de entre 5 y 255 caracteres (por ejemplo «Orden duplicada»).',
            ],
            menuPath: 'Mantenimiento → Órdenes de trabajo → Iniciar/Cerrar',
            routePath: 'mantenimiento/ordenes',
            routeLabel: 'Ir a órdenes de trabajo',
            permission: 'ordenes.ver',
            relatedKeys: ['ordenes.registrar_correctivo', 'ordenes.importar_documento'],
            actionPermission: 'ordenes.cerrar',
        );
    }

    private function importDocumentGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'ordenes.importar_documento',
            module: 'maintenance',
            title: 'Importar una orden de taller desde un documento',
            whenToUse: 'Cuando el trabajo ya está en un documento del taller (remito, parte u orden en papel/PDF) y hay que cargarlo al sistema revisando lo que la IA propone antes de crear la orden. No usar para cargar el trabajo a mano en el registro rápido.',
            summary: 'El documento se analiza y propone los datos (equipo, lectura, trabajo, costos); nada se crea hasta revisar la propuesta y confirmar, y la lectura propuesta solo se registra si el perfil puede cargar lecturas.',
            steps: [
                'Entrá a Órdenes de trabajo → Importar y subí el documento (foto o PDF del parte/remito).',
                'Presioná «Subir y analizar» y esperá la propuesta.',
                'Revisá los datos a confirmar contra el documento original («Ver original»): equipo, fecha, lectura, trabajo y costos.',
                'Si hay conversión histórica, completá tipo de cambio, fecha y origen antes de confirmar.',
                'Confirmá la creación: recién ahí se crea la orden (y la lectura, si tu perfil puede cargarla).',
            ],
            requiredData: [
                'El documento del taller legible (foto o PDF)',
                'La confirmación de los datos propuestos contra el original',
                'Tipo de cambio, fecha y origen, cuando hay conversión histórica',
            ],
            preconditions: [
                'Importar requiere el permiso de edición de órdenes.',
                'La lectura propuesta solo se registra si tu perfil tiene permiso para cargar lecturas; si no, el sistema lo avisa en la revisión.',
                'El botón de confirmar permanece deshabilitado hasta que la asignación del equipo y los datos de cambio son válidos.',
            ],
            commonBlocks: [
                '«Completá tipo de cambio, fecha y origen antes de confirmar» cuando la conversión histórica está incompleta.',
                'Si la IA no reconoce el equipo o la lectura, corregí la propuesta contra el documento antes de confirmar: no se crea nada sin tu revisión.',
                'Un documento borroso o incompleto genera una propuesta floja: subí una foto nítida o el PDF original.',
            ],
            menuPath: 'Mantenimiento → Órdenes de trabajo → Importar',
            routePath: 'mantenimiento/ordenes/importar',
            routeLabel: 'Ir a importar orden de taller',
            permission: 'ordenes.editar',
            relatedKeys: ['ordenes.ciclo'],
            actionPermission: null,
        );
    }
}
