<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Platform\GetPlatformModuleCatalog;
use PHPUnit\Framework\TestCase;

final class GetPlatformModuleCatalogTest extends TestCase
{
    public function testWorkspaceNeedsCompanyFlagAndChatPermission(): void
    {
        $catalog = new GetPlatformModuleCatalog(static fn (int $id) => $id === 4);
        foreach ([[4, ['chatbot.usar'], true], [5, ['chatbot.usar'], false], [4, [], false]] as [$id, $permissions, $enabled]) {
            $actor = new ActorContext(12, $id, false, false, [], $permissions, [8]);
            $modules = $catalog->execute($actor);
            self::assertSame($enabled ? 'mantenimiento/chatbot' : null, $this->module($modules, 'ai')['landingPath']);
            self::assertNull($this->module($modules, 'maintenance')['landingPath']);
        }
    }

    /** @dataProvider maintenanceEntryPermissions */
    public function testListsMaintenanceForEachEffectiveEntryPermission(string $permission, string $landingPath): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], [$permission], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);

        self::assertSame(
            ['trips', 'maintenance', 'fuel', 'tires', 'billing', 'management', 'reports', 'automations', 'ai'],
            array_column($modules, 'key'),
        );
        $maintenance = $this->module($modules, 'maintenance');
        self::assertSame($landingPath, $maintenance['landingPath']);
        self::assertSame('available', $maintenance['state']);
        self::assertSame('Operativo', $maintenance['status']);
        $fuel = $this->module($modules, 'fuel');
        self::assertSame('Próximamente', $fuel['status']);
        self::assertSame('not_implemented', $fuel['state']);
    }

    public static function maintenanceEntryPermissions(): iterable
    {
        yield 'equipment read' => ['equipos.ver', 'dashboard'];
        yield 'preventive plan read' => ['planes.ver', 'dashboard'];
        yield 'work order read' => ['ordenes.ver', 'dashboard'];
        yield 'assigned work' => ['ordenes.mi_trabajo', 'dashboard'];
        yield 'request creation' => ['solicitudes.crear', 'mantenimiento/solicitudes'];
        yield 'request review' => ['solicitudes.revisar', 'mantenimiento/solicitudes'];
        yield 'reports read' => ['reportes.ver', 'reportes'];
    }

    public function testTripsModuleLandsOnOperationalDashboardForTripReaders(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['viajes.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $trips = array_values(array_filter($modules, static fn (array $module): bool => $module['key'] === 'trips'))[0];

        self::assertSame('viajes/operativos/dashboard', $trips['landingPath']);
        self::assertSame('available', $trips['state']);
        self::assertSame('Operativo', $trips['status']);
    }

    public function testTripsModuleLandsOnMastersWhenActorOnlyManagesCatalogs(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['viajes.maestros.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $trips = array_values(array_filter($modules, static fn (array $module): bool => $module['key'] === 'trips'))[0];

        self::assertSame('viajes/maestros', $trips['landingPath']);
    }

    public function testKeepsMaintenanceVisibleButRestrictedWithoutAnEffectiveEntryPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Administrador'], ['sucursales.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $maintenance = $this->module($modules, 'maintenance');

        self::assertSame('restricted', $maintenance['state']);
        self::assertNull($maintenance['landingPath']);
        self::assertSame('No habilitado para tu cuenta', $maintenance['status']);
        self::assertSame(9, count($modules));
    }

    public function testKeepsMaintenanceRestrictedForWriteOnlyPermissions(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Responsable'], ['equipos.editar'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $maintenance = $this->module($modules, 'maintenance');

        self::assertSame('restricted', $maintenance['state']);
        self::assertNull($maintenance['landingPath']);
    }

    public function testSuperadministratorSeesMaintenanceRestrictedWithoutTenantAccess(): void
    {
        $actor = new ActorContext(1, null, true, true, ['Superadministrador'], ['equipos.ver'], []);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $maintenance = $this->module($modules, 'maintenance');

        self::assertSame('restricted', $maintenance['state']);
        self::assertNull($maintenance['landingPath']);
    }

    public function testEnablesManagementModuleForTheoreticalCostPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Gerencial'], ['gerencial.costo_km.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $management = array_values(array_filter($modules, static fn (array $module): bool => $module['key'] === 'management'))[0];

        self::assertSame('gerencial/costo-teorico-km', $management['landingPath']);
        self::assertSame('available', $management['state']);
        self::assertSame('Operativo', $management['status']);
    }

    public function testEnablesManagementModuleOnTheFleetBoardWithOnlyItsPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Gerencial'], ['gerencial.flota.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $management = array_values(array_filter($modules, static fn (array $module): bool => $module['key'] === 'management'))[0];

        self::assertSame('gerencial/flota', $management['landingPath']);
        self::assertSame('available', $management['state']);
    }

    public function testKeepsTheTheoreticalCostAsManagementLandingWhenBothPermissionsExist(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Gerencial'], ['gerencial.flota.ver', 'gerencial.costo_km.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $management = array_values(array_filter($modules, static fn (array $module): bool => $module['key'] === 'management'))[0];

        self::assertSame('gerencial/costo-teorico-km', $management['landingPath']);
    }

    public function testEnablesManagementModuleForTheTripsResultPermissions(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Gerencial'], ['viajes.ver', 'viajes.economico.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $management = array_values(array_filter($modules, static fn (array $module): bool => $module['key'] === 'management'))[0];

        self::assertSame('gerencial/viajes', $management['landingPath']);
        self::assertSame('available', $management['state']);
        self::assertSame('Operativo', $management['status']);
    }

    public function testKeepsManagementModuleDisabledWithOnlyTripReadAndNoEconomicPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Gerencial'], ['viajes.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $management = array_values(array_filter($modules, static fn (array $module): bool => $module['key'] === 'management'))[0];

        self::assertNull($management['landingPath']);
        self::assertSame('not_implemented', $management['state']);
    }

    public function testKeepsManagementModuleDisabledWithoutItsPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['equipos.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $management = array_values(array_filter($modules, static fn (array $module): bool => $module['key'] === 'management'))[0];

        self::assertNull($management['landingPath']);
        self::assertSame('not_implemented', $management['state']);
        self::assertSame('Próximamente', $management['status']);
    }

    public function testEnablesReportsModuleOnlyForTenantReportReaders(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['reportes.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $reports = $this->module($modules, 'reports');

        self::assertSame('reportes', $reports['landingPath']);
        self::assertSame('available', $reports['state']);
        self::assertSame('Operativo', $reports['status']);
    }

    public function testKeepsReportsModuleRestrictedWithoutItsPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['equipos.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $reports = $this->module($modules, 'reports');

        self::assertNull($reports['landingPath']);
        self::assertSame('not_implemented', $reports['state']);
    }

    public function testSuperadministratorDoesNotGainTenantReportsAccess(): void
    {
        $actor = new ActorContext(1, null, true, true, ['Superadministrador'], ['reportes.ver'], []);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $reports = $this->module($modules, 'reports');

        self::assertNull($reports['landingPath']);
        self::assertSame('not_implemented', $reports['state']);
    }

    public function testEnablesAutomationsModuleOnlyForTenantReaders(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Responsable de mantenimiento'], ['automatizaciones.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $automations = $this->module($modules, 'automations');

        self::assertSame('automatizaciones', $automations['landingPath']);
        self::assertSame('available', $automations['state']);
        self::assertSame('Operativo', $automations['status']);
    }

    public function testKeepsAutomationsRestrictedWithoutItsPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['notificaciones.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $automations = $this->module($modules, 'automations');

        self::assertNull($automations['landingPath']);
        self::assertSame('not_implemented', $automations['state']);
    }

    public function testSuperadministratorDoesNotGainTenantAutomationsAccess(): void
    {
        $actor = new ActorContext(1, null, true, true, ['Superadministrador'], ['automatizaciones.ver'], []);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $automations = $this->module($modules, 'automations');

        self::assertNull($automations['landingPath']);
        self::assertSame('not_implemented', $automations['state']);
    }

    public function testEnablesFuelModuleForTripReaders(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['viajes.ver'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $fuel = $this->module($modules, 'fuel');

        self::assertSame('viajes/combustible', $fuel['landingPath']);
        self::assertSame('available', $fuel['state']);
        self::assertSame('Operativo', $fuel['status']);
    }

    public function testKeepsFuelModuleDisabledWithoutTripReadPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['viajes.operar'], [8]);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $fuel = $this->module($modules, 'fuel');

        self::assertNull($fuel['landingPath']);
        self::assertSame('not_implemented', $fuel['state']);
        self::assertSame('Próximamente', $fuel['status']);
    }

    public function testSuperadministratorDoesNotGainTenantFuelAccess(): void
    {
        $actor = new ActorContext(1, null, true, true, ['Superadministrador'], ['viajes.ver'], []);

        $modules = (new GetPlatformModuleCatalog())->execute($actor);
        $fuel = $this->module($modules, 'fuel');

        self::assertNull($fuel['landingPath']);
        self::assertSame('not_implemented', $fuel['state']);
    }

    public function testEnablesTiresModuleOnItsRegistryForTireReaders(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['neumaticos.ver'], [8]);

        $tires = $this->module((new GetPlatformModuleCatalog())->execute($actor), 'tires');

        self::assertSame('neumaticos', $tires['landingPath']);
        self::assertSame('available', $tires['state']);
        self::assertSame('Operativo', $tires['status']);
    }

    public function testKeepsTiresModuleDisabledWithoutItsPermission(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['viajes.ver'], [8]);

        $tires = $this->module((new GetPlatformModuleCatalog())->execute($actor), 'tires');

        self::assertNull($tires['landingPath']);
        self::assertSame('not_implemented', $tires['state']);
    }

    public function testSuperadministratorDoesNotGainTenantTiresAccess(): void
    {
        $actor = new ActorContext(1, null, true, true, ['Superadministrador'], ['neumaticos.ver'], []);

        $tires = $this->module((new GetPlatformModuleCatalog())->execute($actor), 'tires');

        self::assertNull($tires['landingPath']);
        self::assertSame('not_implemented', $tires['state']);
    }

    public function testEnablesBillingModuleOnTheInvoiceListForBillingReaders(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Consulta'], ['facturacion.ver'], [8]);

        $billing = $this->module((new GetPlatformModuleCatalog())->execute($actor), 'billing');

        self::assertSame('mantenimiento/facturacion', $billing['landingPath']);
        self::assertSame('available', $billing['state']);
        self::assertSame('Operativo', $billing['status']);
    }

    public function testBillingModuleLandsOnTheEmissionFormWhenOnlyEmitIsAllowed(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Operador'], ['facturacion.emitir'], [8]);

        $billing = $this->module((new GetPlatformModuleCatalog())->execute($actor), 'billing');

        self::assertSame('mantenimiento/facturacion/emitir', $billing['landingPath']);
        self::assertSame('available', $billing['state']);
    }

    public function testBillingModuleLandsOnConfigurationWhenOnlyConfigureIsAllowed(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Administrador'], ['facturacion.configurar'], [8]);

        $billing = $this->module((new GetPlatformModuleCatalog())->execute($actor), 'billing');

        self::assertSame('mantenimiento/facturacion/configuracion', $billing['landingPath']);
        self::assertSame('available', $billing['state']);
        self::assertSame('Operativo', $billing['status']);
    }

    public function testBillingLandingKeepsViewPrecedenceOverEmitAndConfigure(): void
    {
        $actor = new ActorContext(12, 4, false, false, ['Operador'], ['facturacion.configurar', 'facturacion.emitir'], [8]);

        $billing = $this->module((new GetPlatformModuleCatalog())->execute($actor), 'billing');

        self::assertSame('mantenimiento/facturacion/emitir', $billing['landingPath']);
    }

    public function testSuperadministratorDoesNotGainTenantBillingAccess(): void
    {
        $actor = new ActorContext(1, null, true, true, ['Superadministrador'], ['facturacion.ver', 'facturacion.emitir', 'facturacion.configurar'], []);

        $billing = $this->module((new GetPlatformModuleCatalog())->execute($actor), 'billing');

        self::assertNull($billing['landingPath']);
        self::assertSame('not_implemented', $billing['state']);
    }

    /**
     * @param list<array<string,mixed>> $modules
     * @return array<string,mixed>
     */
    private function module(array $modules, string $key): array
    {
        return array_values(array_filter(
            $modules,
            static fn (array $module): bool => $module['key'] === $key,
        ))[0];
    }
}
