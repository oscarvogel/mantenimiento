<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas de Importaciones (planillas).
 *
 * El contenido sale de ImportsIndexPage.vue y las rutas declaradas en
 * app/Config/Routes.php.
 */
final class ImportsUsageGuides implements UsageGuideProvider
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
            $this->generalGuide(),
            $this->driversGuide(),
        ];
    }

    private function generalGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'importaciones.general',
            module: 'maintenance',
            title: 'Importar equipos, lecturas o vencimientos desde una planilla',
            whenToUse: 'Cuando hay que cargar datos masivos desde un CSV o XLSX (unidades TSA, vencimientos TSA o biblioteca preventiva) validando antes de guardar. No usar para importar el documento de una orden de taller puntual.',
            summary: 'Toda importación valida el archivo completo antes de persistir: se revisan los errores por fila en la vista previa y recién al confirmar se escriben los datos válidos.',
            steps: [
                'Entrá al módulo Mantenimiento → Importaciones.',
                'Elegí el tipo de importación (por ejemplo Unidades TSA, Vencimientos TSA o Biblioteca preventiva) y descargá la plantilla si la necesitás.',
                'Subí el archivo CSV o XLSX (la pantalla muestra el máximo de MB y de filas admitido).',
                'Revisá la vista previa fila por fila: corregí el archivo y volvé a subir las filas con error.',
                'Confirmá solo cuando las filas estén validadas; el resultado queda en el historial de importaciones.',
            ],
            requiredData: [
                'El archivo CSV o XLSX armado con la plantilla del tipo elegido',
            ],
            preconditions: [
                'Subir y confirmar requiere el permiso de carga de importaciones; sin ese permiso solo se consulta el historial.',
                'Nada se guarda en la validación: los datos persisten recién al confirmar explícitamente.',
            ],
            commonBlocks: [
                'Las filas con problema se muestran en la revisión y no se importan: corregí el archivo y volvé a subir.',
                'Si el tipo no coincide con el contenido del archivo, la validación lo marca fila a fila: usá la plantilla del tipo correcto.',
                'El historial guarda cada importación con su resultado, incluso las rechazadas en la revisión.',
            ],
            menuPath: 'Mantenimiento → Importaciones → Nueva importación',
            routePath: 'mantenimiento/importaciones',
            routeLabel: 'Ir a importaciones',
            permission: 'importaciones.ver',
            relatedKeys: ['importaciones.choferes'],
            actionPermission: 'importaciones.cargar',
        );
    }

    private function driversGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'importaciones.choferes',
            module: 'maintenance',
            title: 'Asignar choferes a móviles desde una planilla',
            whenToUse: 'Cuando hay que asignar o reasignar choferes a sus móviles en forma masiva desde un XLSX, en vez de hacerlo móvil por móvil desde la ficha del equipo.',
            summary: 'La importación de choferes por móvil revisa cada asignación en una vista previa antes de aplicar los cambios de titularidad.',
            steps: [
                'Entrá al módulo Mantenimiento → Importaciones, sección «Choferes por móvil».',
                'Subí el XLSX con la asignación chofer/móvil y presioná «Revisar choferes».',
                'Revisá la vista previa: cada fila muestra el chofer y el móvil propuestos y sus advertencias.',
                'Confirmá la aplicación solo cuando las asignaciones sean correctas.',
            ],
            requiredData: [
                'El archivo XLSX con chofer y móvil por fila',
            ],
            preconditions: [
                'La revisión y confirmación requieren permisos de carga de importaciones y de edición de empleados.',
                'Los choferes y móviles del archivo deben existir y estar activos para poder asignarse.',
            ],
            commonBlocks: [
                'Las filas con chofer o móvil inexistente se marcan en la revisión y no se aplican.',
                'Reasignar un chofer a otro móvil deja asentado el cambio en el historial de asignaciones del equipo.',
            ],
            menuPath: 'Mantenimiento → Importaciones → Choferes por móvil',
            routePath: 'mantenimiento/importaciones',
            routeLabel: 'Ir a importaciones',
            permission: 'importaciones.ver',
            relatedKeys: ['importaciones.general'],
            actionPermission: 'importaciones.cargar',
        );
    }
}
