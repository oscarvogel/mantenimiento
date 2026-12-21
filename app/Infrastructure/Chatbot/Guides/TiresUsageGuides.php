<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del módulo Neumáticos.
 *
 * El contenido sale de TireRegistryPage.vue, TireDetailPage.vue,
 * TireDepositPage.vue, TireAssemblyPage.vue y las rutas declaradas en
 * app/Config/Routes.php.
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
            $this->assemblyGuide(),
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
            relatedKeys: ['neumaticos.alta', 'neumaticos.deposito', 'neumaticos.armado'],
            actionPermission: 'neumaticos.operar',
        );
    }

    private function assemblyGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'neumaticos.armado',
            module: 'tires',
            title: 'Armar el camión con sus neumáticos por posición',
            whenToUse: 'Cuando hay que ver qué neumático ocupa cada eje, lado y rueda del camión o de sus semis vigentes y asignar una cubierta a una posición libre. No usar para extraer o reemplazar en la ficha, ni para dar de alta una cubierta nueva.',
            summary: 'La pantalla de Armado dibuja el camión y cada semirremolque vigente como un esquema visto desde arriba, con el frente hacia arriba: el chasis al centro, los ejes numerados y las ruedas a ambos lados (izquierdo y derecho son los del vehículo). Cada rueda libre se toca para asignarle un neumático disponible; cada rueda ocupada muestra el número de fuego y lleva a la ficha. Permite configurar por unidad la cantidad de ejes y si cada eje es simple o doble, y registra la lectura de km en la unidad o, si el semi no controla km, en el camión.',
            steps: [
                'Entrá a Neumáticos → Armado, elegí el camión y presioná «Ver armado».',
                'Revisá la tarjeta del camión y, debajo, la de cada semi vigente enganchado; si no hay semi, la pantalla lo avisa. En cada una, el esquema se ve desde arriba con el frente (o el enganche, en el semi) hacia arriba y el lado izquierdo y derecho del vehículo a los costados.',
                'Interpretá cada eje simple con una rueda por lado y cada eje doble con dos ruedas por lado (exterior e interior). Si hace falta, configurá los ejes de la unidad: cantidad de ejes (1 a 10) y si cada uno es simple o doble. Sin configuración guardada se muestra una sugerida.',
                'Cargá el km de la unidad —o el km del camión si el semi no controla km— (viene con su último km conocido) y tocá una rueda libre (muestra «Libre» y «Asignar»), elegí el neumático disponible por su número y confirmá. Las ruedas ocupadas muestran el número de fuego y el enlace «Ver ficha»; no se asignan desde ahí.',
                'Las posiciones fuera de la configuración de ejes se listan debajo del esquema y no permiten asignar. Para extraer, reemplazar o ver el ciclo completo, abrí la ficha del neumático con «Ver ficha».',
            ],
            requiredData: [
                'El camión a revisar',
                'El km de la unidad al asignar (o el km del camión si el semirremolque no controla km)',
                'El neumático disponible (por su número) y la posición libre elegida',
            ],
            preconditions: [
                'Ver el armado requiere el permiso de visualización de neumáticos; configurar ejes y asignar requieren el permiso de operación.',
                'El camión debe ser un tractor activo de tus sucursales y la relación tractor-acoplado debe estar vigente para mostrar sus semis.',
                'Solo se asigna en ruedas libres de la configuración de ejes del equipo; las ocupadas muestran el número de su neumático y enlazan a la ficha.',
            ],
            commonBlocks: [
                'Si el semi no controla km, se pide el km del camión y la lectura se registra en el camión; solo se bloquea si ni la unidad ni el camión controlan km: el sistema no inventa la lectura.',
                'Una posición ocupada fuera de la configuración guardada se lista debajo del esquema como «Fuera de la configuración de ejes», con su enlace a la ficha, y no permite asignar en ella.',
                'Si al guardar la configuración alguna posición ocupada quedaría fuera, el sistema rechaza el cambio nombrando el neumático y la posición.',
                'Al asignar se registra una lectura de km con origen neumático en la unidad, o en el camión cuando el semi no controla km; si la cubierta estaba en depósito se registra su salida y si es de otra sucursal pasa a la del equipo destino.',
            ],
            menuPath: 'Neumáticos → Armado',
            routePath: 'neumaticos/armado',
            routeLabel: 'Ir al armado del camión',
            permission: 'neumaticos.ver',
            relatedKeys: ['neumaticos.colocacion'],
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
