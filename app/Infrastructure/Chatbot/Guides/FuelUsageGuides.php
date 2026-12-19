<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del módulo Combustible.
 *
 * El contenido sale de FuelModulePage.vue, TripFuelPendingPage.vue y las
 * rutas declaradas en app/Config/Routes.php. La tabla de cargas es la misma
 * que usa la conciliación de viajes: una sola fuente de verdad.
 */
final class FuelUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'fuel';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->moduleGuide(),
            $this->pendingPricesGuide(),
        ];
    }

    private function moduleGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'combustible.consultar',
            module: 'fuel',
            title: 'Consultar cargas de combustible y conciliación por viaje',
            whenToUse: 'Cuando hay que ver cuánto combustible se cargó por viaje o equipo, detectar viajes sin combustible cargado, o conciliar cargas contra el viaje. No usar para crear un viaje nuevo (eso está en Viajes operativos).',
            summary: 'El módulo Combustible trabaja sobre la misma tabla de cargas del viaje: la pestaña de combustible lista las cargas y la de conciliación cruza viajes contra cargas, con indicadores de viajes sin combustible.',
            steps: [
                'Entrá al módulo Combustible.',
                'En la pestaña de combustible revisá las cargas registradas por viaje/equipo y los indicadores (por ejemplo viajes sin combustible).',
                'En la pestaña de conciliación cruzá cada viaje contra sus cargas; si filtrás por camión, el filtro se aplica en el navegador sobre lo ya cargado.',
                'Si un viaje figura sin combustible, cargá la carga desde el propio viaje en Viajes operativos.',
            ],
            requiredData: [
                'Ningún dato de carga: es una pantalla de consulta sobre cargas ya registradas en los viajes.',
            ],
            preconditions: [
                'Ver el módulo requiere el permiso de visualización de viajes.',
                'Las cargas se registran en el viaje (Viajes operativos): este módulo no es una carga aislada de combustible.',
            ],
            commonBlocks: [
                'Un viaje sin combustible cargado aparece en los indicadores: se completa desde el viaje, no desde este módulo.',
                'Sin cargas registradas en el período, la conciliación muestra los viajes sin combustible en vez de valores inventados.',
            ],
            menuPath: 'Combustible',
            routePath: 'viajes/combustible',
            routeLabel: 'Ir a combustible',
            permission: 'viajes.ver',
            relatedKeys: ['combustible.precios_faltantes', 'viajes.cargar_datos'],
            actionPermission: 'viajes.operar',
        );
    }

    private function pendingPricesGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'combustible.precios_faltantes',
            module: 'fuel',
            title: 'Completar el precio de cargas de combustible sin precio',
            whenToUse: 'Cuando hay cargas de combustible registradas sin precio y por eso no entran al costo del viaje: hay que completarles el precio para que la liquidación y la rentabilidad queden bien calculadas.',
            summary: 'La pantalla de precios faltantes lista solo las cargas sin precio de tu alcance para completarlas en una pasada, sin abrir viaje por viaje.',
            steps: [
                'Entrá desde Combustible a las cargas sin precio (o directo a la pantalla de precios faltantes de viajes operativos).',
                'Revisá cada carga pendiente con su viaje, equipo y litros.',
                'Completá el precio por litro que corresponda a cada carga y guardá.',
                'Verificá que la carga salga del listado de pendientes y que el costo del viaje ya la tome.',
            ],
            requiredData: [
                'El precio por litro de cada carga pendiente',
            ],
            preconditions: [
                'Completar precios requiere el permiso de operación de viajes (el mismo para cargar datos del viaje).',
                'La carga debe existir primero en el viaje: esta pantalla completa el precio, no crea la carga.',
            ],
            commonBlocks: [
                'Una carga sin precio no suma al costo del viaje: por eso figura en pendientes aunque los litros sí estén cargados.',
                'Sin el permiso de operación de viajes la pantalla es de consulta y no deja guardar precios.',
            ],
            menuPath: 'Combustible → Cargas sin precio',
            routePath: 'viajes/operativos/combustible-sin-precio',
            routeLabel: 'Ir a cargas sin precio',
            permission: 'viajes.operar',
            relatedKeys: ['combustible.consultar'],
            actionPermission: null,
        );
    }
}
