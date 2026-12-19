<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del módulo Gerencial.
 *
 * El contenido sale de FleetBoardPage.vue, TheoreticalCosts (rutas de
 * gerencial/costo-teorico-km) y las rutas declaradas en app/Config/Routes.php.
 */
final class ManagementUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'management';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->fleetBoardGuide(),
            $this->theoreticalCostGuide(),
        ];
    }

    private function fleetBoardGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'gerencial.tablero_flota',
            module: 'management',
            title: 'Consultar el tablero de flota gerencial',
            whenToUse: 'Cuando gerencia quiere ver el panorama de uso de la flota (actividad, combustible y servicios) de los últimos días con filtros por período y sucursal. Es solo lectura: no carga ni modifica datos.',
            summary: 'El tablero resume uso, combustible y servicios de la flota en tarjetas y gráficos por vista, con ventanas de 7, 15 o 30 días.',
            steps: [
                'Entrá al módulo Gerencial → Tablero de flota.',
                'Elegí la vista: uso, combustible o servicios.',
                'Ajustá la ventana de días (7, 15 o 30) y la sucursal si querés acotar.',
                'Leé las tarjetas y gráficos: rankings y cortes muestran dónde concentrar la atención.',
                'Si un dato figura sin información suficiente, es porque no hay lecturas/cargas en ese período para esos equipos.',
            ],
            requiredData: [
                'Ningún dato de carga: es una pantalla de consulta sobre datos ya registrados.',
            ],
            preconditions: [
                'El tablero requiere el permiso de visualización del tablero de flota (o el de costo teórico / resultado de viajes para entrar al módulo).',
                'Los valores salen de lecturas, viajes y servicios ya registrados: sin datos en el período, el tablero muestra sin datos suficientes en vez de inventar números.',
            ],
            commonBlocks: [
                'Sin lecturas recientes, las vistas muestran «sin datos suficientes» para esos equipos.',
                'El tablero no edita datos: cualquier corrección se hace en su pantalla de origen (lecturas, viajes u órdenes).',
            ],
            menuPath: 'Gerencial → Tablero de flota',
            routePath: 'gerencial/flota',
            routeLabel: 'Ir al tablero de flota',
            permission: 'gerencial.flota.ver',
            relatedKeys: ['gerencial.costo_teorico'],
            actionPermission: null,
        );
    }

    private function theoreticalCostGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'gerencial.costo_teorico',
            module: 'management',
            title: 'Calcular el costo teórico por kilómetro con escenarios',
            whenToUse: 'Cuando gerencia quiere simular el costo por km de la flota con distintos escenarios de costos (combustible, mano de obra, repuestos) y guardar versiones para comparar. No usar para el costo real de un viaje puntual (eso está en Viajes).',
            summary: 'El costo teórico trabaja por escenarios versionados: se calcula con la cotización vigente y se pueden guardar versiones numeradas y exportarlas a Excel para comparar.',
            steps: [
                'Entrá al módulo Gerencial → Costo teórico por km.',
                'Creá o elegí un escenario y cargá sus supuestos de costo.',
                'Revisá la cotización de BCRA del día y recalculá («Calcular») para ver el costo por km resultante.',
                'Guardá el escenario: cada guardado crea una versión numerada.',
                'Compará versiones y exportá la que necesités a Excel desde el detalle de la versión.',
            ],
            requiredData: [
                'Los supuestos de costo del escenario (combustible y demás conceptos que pida la pantalla)',
                'La cotización vigente para la moneda del escenario',
            ],
            preconditions: [
                'Consultar requiere el permiso de visualización de costo teórico; calcular y guardar escenarios requiere además el de edición.',
                'Los escenarios son simulaciones gerenciales: no modifican costos reales de viajes ni de órdenes.',
            ],
            commonBlocks: [
                'Sin supuestos cargados el cálculo no produce resultado válido.',
                'Guardar un escenario crea una versión nueva: la anterior queda consultable para comparar.',
                'Si la cotización no está vigente al día, el resultado puede quedar desactualizado: revisala antes de comparar.',
            ],
            menuPath: 'Gerencial → Costo teórico por km',
            routePath: 'gerencial/costo-teorico-km',
            routeLabel: 'Ir a costo teórico por km',
            permission: 'gerencial.costo_km.ver',
            relatedKeys: ['gerencial.tablero_flota'],
            actionPermission: 'gerencial.costo_km.editar',
        );
    }
}
