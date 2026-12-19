<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del módulo Neumáticos.
 *
 * El contenido sale de TireRegistryPage.vue, TireDetailPage.vue,
 * TireDepositPage.vue y las rutas declaradas en app/Config/Routes.php.
 * El neumático es un activo con historial propio: se lo da de alta en el
 * padrón, se coloca en un equipo y su ciclo de gomería corre como orden de
 * trabajo con origen GOMERÍA.
 */
final class TiresUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'tires';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->createGuide(),
            $this->mountGuide(),
            $this->depositGuide(),
        ];
    }

    private function createGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'neumaticos.alta',
            module: 'tires',
            title: 'Dar de alta un neumático en el padrón',
            whenToUse: 'Cuando llega una cubierta nueva (o hay que incorporar una existente) y hay que registrarla con su identidad para poder colocarla en un equipo. No usar para colocar un neumático que ya está en el padrón.',
            summary: 'El alta crea la ficha del neumático con marca, modelo y tipo de cubierta de los maestros, su número y el estado inicial; el neumático nace en depósito hasta colocarlo.',
            steps: [
                'Entrá al módulo Neumáticos y hacé clic en «Nuevo neumático».',
                'Completá marca, modelo y tipo de cubierta desde los maestros (si faltan, cargalos primero en Maestros de neumáticos).',
                'Cargá el número de serie/secuencia que identifica a esa cubierta, el año de fabricación y la sucursal.',
                'Definí el estado inicial y la fecha de alta, y presioná «Dar de alta».',
            ],
            requiredData: [
                'Marca, modelo y tipo de cubierta (de los maestros)',
                'El número que identifica a la cubierta',
                'La sucursal donde queda',
            ],
            preconditions: [
                'Se necesita el permiso de operación de neumáticos para dar de alta; sin ese permiso solo se consulta el padrón.',
                'Los maestros de marcas, modelos, tipos de cubierta y depósitos deben estar cargados antes.',
            ],
            commonBlocks: [
                'Si no ves «Nuevo neumático», tu cuenta solo puede consultar el padrón.',
                'Sin marca elegida no se puede completar el modelo igual que en los maestros de equipos.',
            ],
            menuPath: 'Neumáticos → Padrón → Nuevo neumático',
            routePath: 'neumaticos',
            routeLabel: 'Ir al padrón de neumáticos',
            permission: 'neumaticos.ver',
            relatedKeys: ['neumaticos.colocacion'],
            actionPermission: 'neumaticos.operar',
        );
    }

    private function mountGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'neumaticos.colocacion',
            module: 'tires',
            title: 'Colocar, extraer un neumático y enviarlo a gomería',
            whenToUse: 'Cuando hay que montar una cubierta en un equipo, bajarla al llegar el cambio, o mandarla a reparar a gomería. No usar para dar de alta una cubierta nueva.',
            summary: 'La ficha del neumático concentra su ciclo: se coloca con equipo, botón y km de colocación; se extrae con el km del equipo; y el envío a gomería abre una orden de trabajo con origen GOMERÍA que se cierra en Órdenes.',
            steps: [
                'Entrá al módulo Neumáticos y abrí la ficha del neumático.',
                'Para colocarlo: elegí el equipo (debe estar activo en tus sucursales), la posición/botón si aplica, y registrá el km de colocación.',
                'Para retirarlo: usá «Extraer» e informá el km del equipo al extraer; si es menor al de colocación, el rendimiento queda sin datos suficientes.',
                'Para repararlo: desde la sección Gomería de la ficha envialo a gomería; se genera su orden de trabajo (origen GOMERÍA) y el resultado de la reparación se carga al cerrarla en Órdenes.',
                'El estado del neumático se puede cambiar desde la ficha («Cambiar estado») según su situación (en depósito, colocado, en reparación, baja).',
            ],
            requiredData: [
                'El equipo destino y el botón/posición, al colocar',
                'El km del equipo al colocar y al extraer',
            ],
            preconditions: [
                'Colocar, extraer, cambiar estado y enviar a gomería requieren el permiso de operación de neumáticos.',
                'Solo se pueden colocar neumáticos disponibles y equipos activos de tus sucursales.',
                'La gomería trabaja como orden de trabajo: su cierre y el resultado de la reparación se completan en Órdenes, no en la ficha.',
            ],
            commonBlocks: [
                'Si no hay equipos activos en tus sucursales para colocar, el formulario lo avisa: primero da de alta o activa el equipo.',
                'Con un km al extraer menor que el de colocación, el rendimiento no se calcula (queda sin datos suficientes) en vez de inventar un valor.',
                'Si la ficha no muestra la acción de gomería, el neumático no está en condiciones de enviarse (revisá su estado y si ya tiene una orden abierta).',
            ],
            menuPath: 'Neumáticos → Neumático → Colocar/Extraer/Gomería',
            routePath: 'neumaticos/(:num)',
            routeLabel: 'Ir a la ficha del neumático',
            permission: 'neumaticos.ver',
            relatedKeys: ['neumaticos.alta', 'neumaticos.deposito'],
            actionPermission: 'neumaticos.operar',
        );
    }

    private function depositGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'neumaticos.deposito',
            module: 'tires',
            title: 'Consultar el depósito de neumáticos y registrar movimientos',
            whenToUse: 'Cuando hay que ver qué cubiertas hay en cada depósito y dejar asentado un ingreso, egreso o traslado entre depósitos. No usar para colocar una cubierta en un equipo.',
            summary: 'El depósito muestra las existencias por sucursal/depósito y sus movimientos; cada movimiento deja trazabilidad de entradas, salidas y traslados.',
            steps: [
                'Entrá al módulo Neumáticos → Depósito.',
                'Consultá las existencias por depósito y el estado de cada cubierta.',
                'Para registrar un movimiento, completalo con el tipo de movimiento, depósito origen/destino y la cubierta afectada, y guardalo.',
            ],
            requiredData: [
                'El tipo de movimiento y los depósitos involucrados',
                'La cubierta afectada',
            ],
            preconditions: [
                'Consultar el depósito requiere el permiso de visualización de neumáticos; registrar movimientos requiere el de operación.',
                'Los depósitos se cargan en Maestros de neumáticos.',
            ],
            commonBlocks: [
                'Un movimiento sobre una cubierta colocada en un equipo no corresponde al depósito: primero extraela desde su ficha.',
            ],
            menuPath: 'Neumáticos → Depósito',
            routePath: 'neumaticos/deposito',
            routeLabel: 'Ir al depósito de neumáticos',
            permission: 'neumaticos.ver',
            relatedKeys: ['neumaticos.colocacion'],
            actionPermission: 'neumaticos.operar',
        );
    }
}
