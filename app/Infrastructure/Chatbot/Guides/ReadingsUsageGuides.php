<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas de Lecturas manuales y su corrección.
 *
 * El contenido sale de QuickReadingsPage.vue, ReadingControlPage.vue y las
 * rutas declaradas en app/Config/Routes.php. La lectura por QR ya tiene su
 * guía en MeasurementUsageGuides.
 */
final class ReadingsUsageGuides implements UsageGuideProvider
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
            $this->manualGuide(),
            $this->correctGuide(),
        ];
    }

    private function manualGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'lecturas.cargar',
            module: 'maintenance',
            title: 'Cargar kilometraje u horas manualmente',
            whenToUse: 'Cuando el operario o el chofer deben registrar el km u horómetro actual de uno o varios equipos desde la pantalla (en ruta, en el taller o cargando las lecturas del día). No usar para la lectura por QR con foto ni para corregir una lectura ya guardada.',
            summary: 'La carga rápida guarda lecturas de varios equipos en una sola pasada: cada fila lista para guardar se persiste con su fecha y origen, y actualiza el uso del equipo al instante.',
            steps: [
                'Entrá al módulo Mantenimiento → Lecturas rápidas (Registrar km/horas).',
                'Buscá el equipo por código o patente y cargá el kilometraje actual, el horómetro o ambos (al menos un valor por equipo).',
                'Con Enter pasás al siguiente equipo; las filas con valores válidos quedan marcadas como listas para guardar.',
                'Presioná el botón de guardado (muestra cuántas lecturas están listas): cada fila se guarda o muestra su propio error sin bloquear al resto.',
                'Revisá las filas marcadas en rojo, corregí el valor y volvé a guardar solo las que falten.',
            ],
            requiredData: [
                'El equipo (código o patente)',
                'Al menos un valor: kilometraje actual u horómetro actual',
            ],
            preconditions: [
                'Se necesita el permiso para cargar lecturas; sin ese permiso la pantalla avisa que el perfil no puede cargarlas.',
                'El valor no puede ser menor que la última lectura válida del equipo sin una corrección formal: el sistema lo bloquea.',
                'Los equipos que controlan solo km u horas muestran solo el campo que aplica.',
            ],
            commonBlocks: [
                'Si una lectura es menor a la actual, el sistema la rechaza: «La lectura no puede ser menor que el kilometraje actual.» Para valores de tableros de 6 dígitos ya pasados el millón, ver la guía de lectura por QR.',
                'Las filas inválidas quedan marcadas para corregir («N lectura(s) para corregir») y no se guardan hasta arreglarlas.',
                'Si no hay equipos visibles, revisá la sucursal y los filtros de búsqueda.',
            ],
            menuPath: 'Mantenimiento → Lecturas → Registrar km/horas',
            routePath: 'mantenimiento/lecturas/rapidas',
            routeLabel: 'Ir a registrar lecturas',
            permission: 'equipos.ver',
            relatedKeys: ['lecturas.corregir', 'medicion.qr_sin_millon'],
            actionPermission: 'lecturas.cargar',
        );
    }

    private function correctGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'lecturas.corregir',
            module: 'maintenance',
            title: 'Corregir una lectura ya guardada',
            whenToUse: 'Cuando una lectura cargada tiene un error (por ejemplo un km mal tipeado) y hay que corregirla conservando el historial. No usar para cargar una lectura nueva.',
            summary: 'La corrección no borra la lectura original: guarda el valor corregido con motivo y observación obligatoria según el motivo, y recalcula el uso del equipo.',
            steps: [
                'Entrá al Control de lecturas de kilometraje desde Mantenimiento → Lecturas.',
                'Buscá la lectura a corregir por equipo y fecha.',
                'Abrí la acción de corrección sobre esa lectura.',
                'Elegí el motivo (obligatorio) y completá la observación: es obligatoria cuando el motivo es «Otro motivo» y opcional en el resto.',
                'Confirmá la corrección: el historial conserva el valor original, el corregido y el motivo.',
            ],
            requiredData: [
                'La lectura a corregir (equipo y fecha)',
                'El motivo de la corrección',
                'La observación, obligatoria cuando el motivo es «Otro motivo»',
            ],
            preconditions: [
                'Corregir requiere el permiso específico de corrección de lecturas, distinto del de cargar.',
                'La corrección actualiza el km/horas actual del equipo si era la última lectura válida.',
            ],
            commonBlocks: [
                'Sin motivo elegido el formulario no deja guardar la corrección.',
                'Si tu perfil solo puede cargar lecturas pero no corregirlas, la acción no está disponible: pedila a un responsable.',
                'La evidencia fotográfica de una lectura por QR se consulta desde la misma pantalla de control.',
            ],
            menuPath: 'Mantenimiento → Lecturas → Control de lecturas de kilometraje',
            routePath: 'mantenimiento/lecturas/control',
            routeLabel: 'Ir a control de lecturas',
            permission: 'equipos.ver',
            relatedKeys: ['lecturas.cargar'],
            actionPermission: 'lecturas.corregir',
        );
    }
}
