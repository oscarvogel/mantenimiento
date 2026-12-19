<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del módulo Automatizaciones (seguimiento).
 *
 * El contenido sale de AutomationsPage.vue y la ruta declarada en
 * app/Config/Routes.php. La pantalla es de solo lectura: no ejecuta ni
 * reintenta procesos desde ahí.
 */
final class AutomationsUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'automations';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->overviewGuide(),
        ];
    }

    private function overviewGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'automatizaciones.consultar',
            module: 'automations',
            title: 'Ver el estado de los procesos automáticos y sus entregas',
            whenToUse: 'Cuando se quiere saber si corrieron los procesos programados (avisos, resúmenes, notificaciones) y si sus entregas por correo, Web Push o WhatsApp quedaron pendientes o fallidas. No usar para ejecutar o reintentar un proceso: esta pantalla no lo hace.',
            summary: 'La pantalla de seguimiento muestra por proceso su última ejecución y resultado, y por canal (correo, Web Push, WhatsApp) las entregas pendientes o fallidas de tu alcance.',
            steps: [
                'Entrá al módulo Automatizaciones.',
                'Revisá cada proceso: su última ejecución, si está configurado o desactivado, y su resultado (sin fallas, con pendientes, requiere atención o sin ejecución registrada).',
                'Si un proceso figura «Requiere atención», mirá el detalle de entregas fallidas del canal correspondiente.',
                'Leé las limitaciones listadas: explican qué no cubre el seguimiento automático.',
                'Si una entrega quedó fallida o pendiente, el aviso queda registrado para el canal: la pantalla no reintenta ni reenvía desde acá.',
            ],
            requiredData: [
                'Ningún dato de carga: la pantalla solo muestra el estado ya registrado de los procesos.',
            ],
            preconditions: [
                'Ver el seguimiento requiere el permiso de visualización de automatizaciones.',
                'Cada proceso muestra solo la información de tu empresa/alcance.',
            ],
            commonBlocks: [
                '«Sin ejecución registrada» significa que el proceso todavía no corrió para tu alcance, no necesariamente una falla.',
                'Esta pantalla no ejecuta, reenvía ni reintenta procesos: si una entrega falló, hay que resolver la causa (por ejemplo datos de contacto) y esperar la próxima corrida.',
                'Un proceso «Depende de la configuración global» se habilita desde la configuración general, no desde esta pantalla.',
            ],
            menuPath: 'Automatizaciones',
            routePath: 'automatizaciones',
            routeLabel: 'Ir a automatizaciones',
            permission: 'automatizaciones.ver',
            relatedKeys: [],
            actionPermission: null,
        );
    }
}
