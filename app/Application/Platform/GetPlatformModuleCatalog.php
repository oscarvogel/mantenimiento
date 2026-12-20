<?php

declare(strict_types=1);

namespace App\Application\Platform;

use App\Application\Identity\ActorContext;

/**
 * Builds the visible platform catalog while keeping entry access permission-scoped.
 * Disabled catalog entries are informational and never grant a route.
 */
final class GetPlatformModuleCatalog
{
    public function __construct(private readonly ?\Closure $companyHasWorkspace = null) {}

    public function canOpenWorkspace(ActorContext $actor): bool
    {
        return ! $actor->isSuperAdmin() && $actor->companyId() !== null
            && $actor->hasPermission('chatbot.usar') && $this->companyHasWorkspace !== null
            && ($this->companyHasWorkspace)($actor->companyId());
    }

    private const MAINTENANCE_ENTRY_PATHS = [
        'equipos.ver' => 'dashboard',
        'planes.ver' => 'dashboard',
        'ordenes.ver' => 'dashboard',
        'ordenes.mi_trabajo' => 'dashboard',
        'solicitudes.revisar' => 'mantenimiento/solicitudes',
        'solicitudes.crear' => 'mantenimiento/solicitudes',
        'empleados.ver' => 'mantenimiento/empleados',
        'proveedores.ver' => 'mantenimiento/proveedores',
        'importaciones.ver' => 'mantenimiento/importaciones',
        'reportes.ver' => 'reportes',
        'notificaciones.ver' => 'notificaciones',
    ];

    private const FUTURE_MODULES = [
        [
            'key' => 'trips',
            'label' => 'Viajes',
            'description' => 'Planificación y seguimiento de viajes, actividad, kilometraje, combustible y maestros.',
            'icon' => 'truck',
        ],
        [
            'key' => 'fuel',
            'label' => 'Combustible',
            'description' => 'Combustible cargado por viaje, consumo y carga de lo que falta.',
            'icon' => 'fuel',
        ],
        [
            'key' => 'tires',
            'label' => 'Neumáticos',
            'description' => 'Vida útil, rotaciones y costos por kilómetro.',
            'icon' => 'tires',
        ],
        [
            'key' => 'billing',
            'label' => 'Facturación',
            'description' => 'Emisión, control y seguimiento de facturas.',
            'icon' => 'billing',
        ],
        [
            'key' => 'management',
            'label' => 'Gerencial',
            'description' => 'Análisis, indicadores y visión estratégica.',
            'icon' => 'management',
        ],
        [
            'key' => 'reports',
            'label' => 'Reportes',
            'description' => 'Información consolidada para entender la operación.',
            'icon' => 'reports',
        ],
        [
            'key' => 'automations',
            'label' => 'Automatizaciones',
            'description' => 'Procesos programados para ahorrar tareas repetitivas.',
            'icon' => 'automations',
        ],
        [
            'key' => 'ai',
            'label' => 'Inteligencia Artificial',
            'description' => 'Asistencia inteligente conectada a tus procesos.',
            'icon' => 'ai',
        ],
    ];

    /** @return list<array{key:string,label:string,description:string,icon:string,landingPath:?string,status:string,state:string}> */
    public function execute(ActorContext $actor): array
    {
        $maintenancePath = $actor->isSuperAdmin() ? null : $this->maintenanceLandingPath($actor);
        $maintenanceAvailable = $maintenancePath !== null;

        $futureModules = [];
        $tripsModule = null;
        foreach (self::FUTURE_MODULES as $module) {
            $tripsEnabled = $module['key'] === 'trips'
                && ! $actor->isSuperAdmin()
                && ($actor->hasPermission('viajes.ver') || $actor->hasPermission('viajes.maestros.ver'));
            $tripsPath = $actor->hasPermission('viajes.ver') ? 'viajes/operativos/dashboard' : 'viajes/maestros';
            // El modulo de Combustible muestra la tabla de cargas del viaje: la
            // misma que usa la conciliacion. No hay tabla propia: una sola
            // fuente de verdad.
            $fuelEnabled = $module['key'] === 'fuel'
                && ! $actor->isSuperAdmin()
                && $actor->companyId() !== null
                && $actor->hasPermission('viajes.ver');
            // Neumaticos entra por su padron.
            $tiresEnabled = $module['key'] === 'tires'
                && ! $actor->isSuperAdmin()
                && $actor->companyId() !== null
                && $actor->hasPermission('neumaticos.ver');
            // Facturacion entra por su listado de comprobantes; quien solo
            // tiene permiso de emision entra directo al formulario y quien
            // solo puede configurar, a la configuracion.
            $billingEnabled = $module['key'] === 'billing'
                && ! $actor->isSuperAdmin()
                && $actor->companyId() !== null
                && ($actor->hasPermission('facturacion.ver') || $actor->hasPermission('facturacion.emitir') || $actor->hasPermission('facturacion.configurar'));
            $billingPath = match (true) {
                $actor->hasPermission('facturacion.ver') => 'mantenimiento/facturacion',
                $actor->hasPermission('facturacion.emitir') => 'mantenimiento/facturacion/emitir',
                default => 'mantenimiento/facturacion/configuracion',
            };
            $canTheoreticalCost = $actor->hasPermission('gerencial.costo_km.ver');
            $canFleetBoard = ! $actor->isSuperAdmin() && $actor->companyId() !== null && $actor->hasPermission('gerencial.flota.ver');
            // El resultado de viajes es una pantalla de Gerencial. Sin esta
            // condición el módulo quedaba en «Próximamente» aunque el usuario
            // tuviera acceso a la pantalla (#630).
            $canTripsResult = ! $actor->isSuperAdmin() && $actor->companyId() !== null
                && $actor->hasPermission('viajes.ver')
                && $actor->hasPermission('viajes.economico.ver');
            $managementEnabled = $module['key'] === 'management'
                && ($canTheoreticalCost || $canFleetBoard || $canTripsResult);
            $reportsEnabled = $module['key'] === 'reports'
                && ! $actor->isSuperAdmin()
                && $actor->companyId() !== null
                && $actor->hasPermission('reportes.ver');
            $automationsEnabled = $module['key'] === 'automations'
                && ! $actor->isSuperAdmin()
                && $actor->companyId() !== null
                && $actor->hasPermission('automatizaciones.ver');
            $aiEnabled = $module['key'] === 'ai' && $this->canOpenWorkspace($actor);
            $enabled = $aiEnabled || $tripsEnabled || $fuelEnabled || $tiresEnabled || $billingEnabled || $managementEnabled || $reportsEnabled || $automationsEnabled;
            $landingPath = match (true) {
                $aiEnabled => 'mantenimiento/chatbot',
                $tripsEnabled => $tripsPath,
                $fuelEnabled => 'viajes/combustible',
                $tiresEnabled => 'neumaticos',
                $billingEnabled => $billingPath,
                $managementEnabled => $canTheoreticalCost
                    ? 'gerencial/costo-teorico-km'
                    : ($canFleetBoard ? 'gerencial/flota' : 'gerencial/viajes'),
                $reportsEnabled => 'reportes',
                $automationsEnabled => 'automatizaciones',
                default => null,
            };
            $entry = [
                ...$module,
                'landingPath' => $landingPath,
                'status' => $enabled ? 'Operativo' : 'Próximamente',
                'state' => $enabled ? 'available' : 'not_implemented',
            ];
            if ($module['key'] === 'trips') {
                $tripsModule = $entry;
            } else {
                $futureModules[] = $entry;
            }
        }

        $maintenanceModule = [
            'key' => 'maintenance',
            'label' => 'Mantenimiento',
            'description' => 'Control de servicios, repuestos y disponibilidad de flota.',
            'icon' => 'wrench',
            'landingPath' => $maintenancePath,
            'status' => $maintenanceAvailable ? 'Operativo' : 'No habilitado para tu cuenta',
            'state' => $maintenanceAvailable ? 'available' : 'restricted',
        ];

        $modules = [];
        if ($tripsModule !== null) {
            $modules[] = $tripsModule;
        }
        $modules[] = $maintenanceModule;
        foreach ($futureModules as $module) {
            $modules[] = $module;
        }

        return $modules;
    }

    private function maintenanceLandingPath(ActorContext $actor): ?string
    {
        foreach (self::MAINTENANCE_ENTRY_PATHS as $permission => $landingPath) {
            if ($actor->hasPermission($permission)) {
                return $landingPath;
            }
        }

        return null;
    }
}
