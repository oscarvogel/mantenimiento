<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del módulo Reportes.
 *
 * El contenido sale de ReportsPage.vue, TelemetryReliabilityPage.vue y las
 * rutas declaradas en app/Config/Routes.php (grupo reportes).
 */
final class ReportsUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'reports';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->reportsGuide(),
            $this->telemetryGuide(),
        ];
    }

    private function reportsGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'reportes.consultar',
            module: 'reports',
            title: 'Consultar y exportar reportes operativos',
            whenToUse: 'Cuando hay que ver indicadores consolidados de la operación (mantenimiento, lecturas, tiempos de respuesta, detenciones) en un período, o exportarlos. No usar para el tablero gerencial de flota ni para datos de un solo equipo.',
            summary: 'El catálogo de reportes muestra cada informe con sus métricas del período; se puede exportar el resultado para trabajar en planilla.',
            steps: [
                'Entrá al módulo Reportes.',
                'Elegí el reporte del catálogo según el tema que necesitás (mantenimiento, lecturas, respuesta, detenciones o calidad de datos).',
                'Definí el período y, si aplica, la sucursal o el equipo.',
                'Leé las métricas: si faltan datos mínimos, el reporte lo indica en vez de inventar valores.',
                'Exportá el resultado si necesitás trabajar los números fuera del sistema.',
            ],
            requiredData: [
                'El período a consultar',
            ],
            preconditions: [
                'Ver y exportar reportes requiere el permiso de reportes.',
                'Los reportes respetan empresa, sucursal y permisos del usuario: solo se ve lo del propio alcance.',
            ],
            commonBlocks: [
                '«Sin datos suficientes» significa que en ese período no hay registros mínimos para calcular la métrica.',
                'Un reporte vacío suele ser un problema de período sin movimientos, no una falla de la pantalla.',
            ],
            menuPath: 'Reportes',
            routePath: 'reportes',
            routeLabel: 'Ir a reportes',
            permission: 'reportes.ver',
            relatedKeys: ['reportes.telemetria'],
            actionPermission: null,
        );
    }

    private function telemetryGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'reportes.telemetria',
            module: 'reports',
            title: 'Consultar la confiabilidad de la telemetría',
            whenToUse: 'Cuando hay sospechas de que los datos de telemetría (posición, combustible, km de proveedores externos) vienen incompletos o inconsistentes y se quiere ver la calidad del dato por equipo o proveedor. No usar para ver la ubicación actual de un móvil.',
            summary: 'El reporte de confiabilidad resume la calidad del dato telemétrico recibido (cobertura, vacíos y problemas por unidad) y permite exportar el detalle.',
            steps: [
                'Entrá al módulo Reportes → Confiabilidad de telemetría.',
                'Elegí el período (y el proveedor o equipo si hace falta acotar).',
                'Revisá las unidades con peor calidad de dato y los motivos (sin señal, sensor con problemas, datos viejos).',
                'Exportá el detalle si necesitás reclamar al proveedor o cruzar con las lecturas manuales.',
            ],
            requiredData: [
                'El período a evaluar',
            ],
            preconditions: [
                'El reporte requiere el permiso de reportes y datos telemétricos ya recibidos en ese período.',
                'La confiabilidad se mide sobre lo recibido: si un proveedor no envió datos, la unidad figura sin información en vez de inventar posiciones.',
            ],
            commonBlocks: [
                'Unidades sin señal registrada o con datos viejos aparecen marcadas: cruzalas con las lecturas manuales antes de decidir.',
                'Sin integraciones telemétricas cargadas, el reporte no tiene datos para mostrar.',
            ],
            menuPath: 'Reportes → Confiabilidad de telemetría',
            routePath: 'reportes/telemetria',
            routeLabel: 'Ir a confiabilidad de telemetría',
            permission: 'reportes.ver',
            relatedKeys: ['reportes.consultar'],
            actionPermission: null,
        );
    }
}
