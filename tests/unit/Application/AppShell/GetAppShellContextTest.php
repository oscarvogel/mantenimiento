<?php

declare(strict_types=1);

use App\Application\AppShell\GetAppShellContext;
use App\Application\AppShell\Port\AppShellReadModel;
use App\Application\Identity\ActorContext;
use App\Application\Platform\GetPlatformModuleCatalog;
use App\Application\Platform\PresentationProfiles\FrontendProfileCatalog;
use App\Presentation\AppShellPayload;
use PHPUnit\Framework\TestCase;

final class GetAppShellContextTest extends TestCase
{
    public function testBuildsTenantIdentityAndScopedBranches(): void
    {
        $actor = new ActorContext(7, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);
        $result = (new GetAppShellContext(new AppShellReadModelFake()))->execute($actor);

        self::assertSame('tenant', $result['mode']);
        self::assertSame('Transportes Demo', $result['company']['name']);
        self::assertSame([['id' => 9, 'name' => 'Central']], $result['company']['branches']);
        self::assertSame(['Consulta'], $result['user']['roles']);
        self::assertSame(7, $result['user']['id']);
        self::assertFalse($result['user']['isSuperAdmin']);
        self::assertSame('base', $result['presentation']['profile']);
    }

    public function testBuildsGlobalContextWithoutTenantData(): void
    {
        $actor = new ActorContext(1, null, true, true, ['Superadministrador'], [], []);
        $result = (new GetAppShellContext(new AppShellReadModelFake()))->execute($actor);

        self::assertSame('global', $result['mode']);
        self::assertSame('Administración global', $result['company']['name']);
        self::assertSame([], $result['company']['branches']);
        self::assertTrue($result['user']['isSuperAdmin']);
        self::assertSame('platform', $result['presentation']['profile']);
    }

    public function testUsesTheRegisteredProfileForTheActorsCompany(): void
    {
        $readModel = new AppShellReadModelFake();
        $readModel->presentationProfile = 'vogel';

        $actor = new ActorContext(7, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);
        $context = new GetAppShellContext($readModel, new FrontendProfileCatalog());
        $result = $context->execute($actor);
        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'dashboard');

        self::assertSame('vogel', $result['presentation']['profile']);
        self::assertSame('vogel', $payload['presentation']['profile']);
    }

    public function testMissingOrUnknownProfileFallsBackToBase(): void
    {
        foreach ([null, 'unknown-profile'] as $profile) {
            $readModel = new AppShellReadModelFake();
            $readModel->presentationProfile = $profile;

            $result = (new GetAppShellContext($readModel, new FrontendProfileCatalog()))
                ->execute(new ActorContext(7, 5, false, false, ['Consulta'], ['equipos.ver'], [9]));

            self::assertSame('base', $result['presentation']['profile']);
        }
    }

    public function testShowsPreventivePlansNavigationOnlyWithReadPermission(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $withPlans = new ActorContext(7, 5, false, false, ['Responsable'], ['planes.ver'], [9]);
        $withoutPlans = new ActorContext(8, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);

        $visible = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($withPlans, 'plans');
        $hidden = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($withoutPlans, 'equipment');

        $plansItem = array_values(array_filter(
            $visible['navigation'],
            static fn (array $item): bool => $item['key'] === 'plans',
        ));

        self::assertCount(1, $plansItem);
        self::assertSame('Planes preventivos', $plansItem[0]['label']);
        self::assertStringEndsWith('/mantenimiento/planes', $plansItem[0]['href']);
        self::assertTrue($plansItem[0]['active']);
        self::assertNotContains('plans', array_column($hidden['navigation'], 'key'));
    }

    public function testShowsMaintenanceServicesAsDirectNavigationItem(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Responsable'], ['planes.ver'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'services');
        $servicesItem = array_values(array_filter(
            $payload['navigation'],
            static fn (array $item): bool => $item['key'] === 'services',
        ));

        self::assertCount(1, $servicesItem);
        self::assertSame('Servicios de mantenimiento', $servicesItem[0]['label']);
        self::assertStringEndsWith('/mantenimiento/servicios', $servicesItem[0]['href']);
        self::assertTrue($servicesItem[0]['active']);
    }

    public function testShowsRegisterKmHoursOnlyWithReadingLoadPermission(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $reader = new ActorContext(7, 5, false, false, ['Operador'], ['lecturas.cargar'], [9]);
        $equipmentOnly = new ActorContext(8, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);

        $visible = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($reader, 'quick-readings');
        $hidden = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($equipmentOnly, 'equipment');

        $readingItem = array_values(array_filter(
            $visible['navigation'],
            static fn (array $item): bool => $item['key'] === 'quick-readings',
        ));

        self::assertCount(1, $readingItem);
        self::assertSame('Registrar km/horas', $readingItem[0]['label']);
        self::assertStringEndsWith('/mantenimiento/lecturas/rapidas', $readingItem[0]['href']);
        self::assertTrue($readingItem[0]['active']);
        self::assertNotContains('quick-readings', array_column($hidden['navigation'], 'key'));
    }

    public function testShowsFleetTelemetryForEquipmentReaders(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $reader = new ActorContext(7, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);
        $withoutEquipmentRead = new ActorContext(8, 5, false, false, ['Solicitante'], ['solicitudes.crear'], [9]);

        $visible = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($reader, 'fleet-telemetry');
        $hidden = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($withoutEquipmentRead, 'equipment');
        $item = array_values(array_filter($visible['navigation'], static fn (array $entry): bool => $entry['key'] === 'fleet-telemetry'));

        self::assertCount(1, $item);
        self::assertSame('Telemetría de flota', $item[0]['label']);
        self::assertStringEndsWith('/mantenimiento/telemetria', $item[0]['href']);
        self::assertTrue($item[0]['active']);
        $consumption = array_values(array_filter($visible['navigation'], static fn (array $entry): bool => $entry['key'] === 'fleet-consumption'));
        self::assertCount(1, $consumption);
        self::assertSame('Consumo por viaje', $consumption[0]['label']);
        self::assertStringEndsWith('/mantenimiento/telemetria/consumo', $consumption[0]['href']);
        self::assertFalse($consumption[0]['active']);
        self::assertNotContains('fleet-telemetry', array_column($hidden['navigation'], 'key'));
        self::assertNotContains('fleet-consumption', array_column($hidden['navigation'], 'key'));
    }

    public function testMarksFleetConsumptionAsTheActiveTelemetryNavigationEntry(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $reader = new ActorContext(7, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);
        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($reader, 'fleet-consumption');
        $item = array_values(array_filter($payload['navigation'], static fn (array $entry): bool => $entry['key'] === 'fleet-consumption'));

        self::assertCount(1, $item);
        self::assertTrue($item[0]['active']);
    }

    /**
     * #353: la entrada del centro de Maestros se llama "Maestros" y no se
     * duplica con la entrada independiente de Tipos de vencimiento.
     */
    public function testMastersCenterHasOneCoherentEntryAlongsideExpirationTypes(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Responsable'], ['equipos.editar'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'masters-equipment');
        $keys = array_column($payload['navigation'], 'key');

        self::assertCount(1, array_keys($keys, 'masters-equipment', true), 'No puede haber dos entradas al centro de Maestros.');
        self::assertCount(1, array_keys($keys, 'masters-expirations', true), 'Tipos de vencimiento conserva su entrada propia.');

        $center = array_values(array_filter(
            $payload['navigation'],
            static fn (array $item): bool => $item['key'] === 'masters-equipment',
        ));
        self::assertSame('Maestros', $center[0]['label']);
        self::assertStringEndsWith('/mantenimiento/maestros/equipos', $center[0]['href']);

        $expirations = array_values(array_filter(
            $payload['navigation'],
            static fn (array $item): bool => $item['key'] === 'masters-expirations',
        ));
        self::assertSame('Tipos de vencimiento', $expirations[0]['label']);
        self::assertStringEndsWith('/mantenimiento/maestros/vencimientos', $expirations[0]['href']);
    }

    /**
     * #353: empleados.editar sin equipos.editar debe conservar el acceso a
     * Tipos de vencimiento. La ruta maestros/equipos exige equipos.editar, asi
     * que sacar esta entrada del sidebar le dejaria sin ninguna via.
     */
    public function testEmployeeEditorWithoutEquipmentEditorKeepsExpirationTypesAccess(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(9, 5, false, false, ['RRHH'], ['empleados.editar'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'masters-expirations');
        $keys = array_column($payload['navigation'], 'key');

        self::assertContains('masters-expirations', $keys, 'Sin equipos.editar, esta es la unica via a Tipos de vencimiento.');
        self::assertNotContains('masters-equipment', $keys, 'El centro de Maestros exige equipos.editar.');
    }

    public function testMaintenanceUsersReceiveTheOptionalPortalReturnLink(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Consulta'], ['planes.ver'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'plans');

        self::assertStringEndsWith('/inicio', $payload['homeUrl']);
    }

    public function testCommandCenterGetsPlatformNavigationInsteadOfMaintenanceNavigation(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'command-center');

        self::assertSame(
            ['platform-home', 'module-trips', 'module-maintenance', 'module-fuel', 'module-tires', 'module-billing', 'module-management', 'module-reports', 'module-automations', 'module-ai'],
            array_column($payload['navigation'], 'key'),
        );
        self::assertTrue($payload['navigation'][0]['active']);
        self::assertTrue($payload['navigation'][1]['disabled']);
        self::assertNull($payload['navigation'][1]['href']);
        self::assertSame('Próximamente', $payload['navigation'][1]['status']);
        self::assertNull($payload['navigation'][1]['badge']);
        self::assertFalse($payload['navigation'][2]['disabled']);
        self::assertStringEndsWith('/dashboard', $payload['navigation'][2]['href']);
        self::assertNull($payload['homeUrl']);
    }

    public function testPlatformNavigationCarriesModuleDescriptions(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);
        $catalog = new GetPlatformModuleCatalog();

        $navigation = (new AppShellPayload($context, $catalog))->for($actor, 'command-center')['navigation'];

        self::assertSame('Lo que pasa hoy en la flota', $navigation[0]['description']);
        $descriptions = array_column($catalog->execute($actor), 'description', 'key');
        foreach (array_slice($navigation, 1) as $item) {
            self::assertSame($descriptions[substr($item['key'], strlen('module-'))], $item['description']);
        }
    }

    public function testEquipmentSearchIsOfferedOnlyToEquipmentReadersOfACompany(): void
    {
        $payload = new AppShellPayload(new GetAppShellContext(new AppShellReadModelFake()), new GetPlatformModuleCatalog());

        $reader = $payload->for(new ActorContext(7, 5, false, false, ['Consulta'], ['equipos.ver'], [9]), 'command-center');
        $withoutPermission = $payload->for(new ActorContext(8, 5, false, false, ['Consulta'], ['ordenes.ver'], [9]), 'command-center');
        $superAdmin = $payload->for(new ActorContext(1, null, true, true, ['Superadministrador'], ['equipos.ver'], []), 'command-center');

        self::assertStringEndsWith('/mantenimiento/equipos/buscar', $reader['equipmentSearchUrl']);
        self::assertNull($withoutPermission['equipmentSearchUrl']);
        self::assertNull($superAdmin['equipmentSearchUrl']);
    }

    public function testUserWithoutMaintenanceEntryPermissionDoesNotGetModuleOrReturnAccess(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(10, 5, false, false, ['Administrador'], ['sucursales.ver'], [9]);

        $portal = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'command-center');
        $maintenancePage = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'plans');

        self::assertTrue($portal['navigation'][2]['disabled']);
        self::assertNull($portal['navigation'][2]['href']);
        self::assertNull($maintenancePage['homeUrl']);
    }

    public function testPortalReturnLinkIsNotGrantedToSuperadministratorAsTenantAccess(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(1, null, true, true, ['Superadministrador'], [], []);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'superadmin');

        self::assertNull($payload['homeUrl']);
    }

    public function testMaintenanceShellGetsServerAuthorizedPlatformQuickNavigation(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Responsable de mantenimiento'], ['equipos.ver', 'planes.ver'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'dashboard');

        self::assertSame(
            ['platform-home', 'module-trips', 'module-maintenance', 'module-fuel', 'module-tires', 'module-billing', 'module-management', 'module-reports', 'module-automations', 'module-ai'],
            array_column($payload['moduleNavigation'], 'key'),
        );
        self::assertFalse($payload['moduleNavigation'][0]['active']);
        self::assertTrue($payload['moduleNavigation'][2]['active']);
        self::assertStringEndsWith('/dashboard', $payload['moduleNavigation'][2]['href']);
        self::assertTrue($payload['moduleNavigation'][1]['disabled']);
        self::assertNull($payload['moduleNavigation'][1]['href']);
        self::assertSame('Próximamente', $payload['moduleNavigation'][1]['status']);
    }

    public function testManagerialShellGetsItsOwnNavigationInsteadOfMaintenanceLinks(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Administrador', 'Gerencial'], [
            'gerencial.costo_km.ver',
            'equipos.ver',
            'planes.ver',
            'ordenes.ver',
        ], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'theoretical-cost-km');

        self::assertSame(['managerial-cost-km'], array_column($payload['navigation'], 'key'));
        self::assertSame('Costo teórico por km', $payload['navigation'][0]['label']);
        self::assertTrue($payload['navigation'][0]['active']);
        self::assertStringEndsWith('/gerencial/costo-teorico-km', $payload['navigation'][0]['href']);
        $managementModule = array_values(array_filter(
            $payload['moduleNavigation'],
            static fn (array $item): bool => $item['key'] === 'module-management',
        ));
        self::assertCount(1, $managementModule);
        self::assertTrue($managementModule[0]['active']);
    }

    public function testTripsResultPermissionsGetTheManagerialNavigationAndAnEnabledModule(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Administrador'], [
            'viajes.ver',
            'viajes.economico.ver',
        ], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'trips-result');

        self::assertSame(['managerial-trips-result'], array_column($payload['navigation'], 'key'));
        self::assertTrue($payload['navigation'][0]['active']);
        $managementModule = array_values(array_filter(
            $payload['moduleNavigation'],
            static fn (array $item): bool => $item['key'] === 'module-management',
        ));
        self::assertTrue($managementModule[0]['active']);
        self::assertFalse($managementModule[0]['disabled']);
    }

    public function testFleetBoardSharesTheManagerialNavigationWithTheTheoreticalCost(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Gerencial'], ['gerencial.costo_km.ver', 'gerencial.flota.ver'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'fleet-board');

        self::assertSame(['managerial-cost-km', 'managerial-fleet-board'], array_column($payload['navigation'], 'key'));
        self::assertSame([false, true], array_column($payload['navigation'], 'active'));
        self::assertStringEndsWith('/gerencial/flota', $payload['navigation'][1]['href']);
        $managementModule = array_values(array_filter(
            $payload['moduleNavigation'],
            static fn (array $item): bool => $item['key'] === 'module-management',
        ));
        self::assertTrue($managementModule[0]['active']);
    }

    public function testMaintenanceMenuLeavesOtherPortalModulesToThePortal(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Administrador'], [
            'equipos.ver', 'planes.ver', 'ordenes.ver', 'reportes.ver', 'automatizaciones.ver',
            'gerencial.costo_km.ver', 'gerencial.flota.ver',
        ], [9]);
        $shell = new AppShellPayload($context, new GetPlatformModuleCatalog());

        $maintenance = $shell->for($actor, 'work-orders');
        $keys = array_column($maintenance['navigation'], 'key');
        foreach (['reports', 'automations', 'fleet-board', 'theoretical-cost-km'] as $moduleKey) {
            self::assertNotContains($moduleKey, $keys);
        }
        $circuit = array_values(array_filter($maintenance['navigation'], static fn (array $item): bool => $item['key'] === 'maintenance'));
        self::assertSame('Circuito de mantenimiento', $circuit[0]['label']);

        $reports = $shell->for($actor, 'reports');
        self::assertSame(['reports'], array_column($reports['navigation'], 'key'));
        $active = array_values(array_filter($reports['moduleNavigation'], static fn (array $item): bool => $item['active'] === true));
        self::assertSame('module-reports', $active[0]['key']);

        self::assertSame(['automations'], array_column($shell->for($actor, 'automations')['navigation'], 'key'));
    }

    public function testFleetBoardNavigationOnlyListsWhatTheActorCanOpen(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(7, 5, false, false, ['Gerencial'], ['gerencial.flota.ver'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'fleet-board');

        self::assertSame(['managerial-fleet-board'], array_column($payload['navigation'], 'key'));
    }

    public function testTyresNavigationShowsAssemblyForViewersAndMarksItActive(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $viewer = new ActorContext(7, 5, false, false, ['Consulta'], ['neumaticos.ver'], [9]);
        $withoutTires = new ActorContext(8, 5, false, false, ['Consulta'], ['equipos.ver'], [9]);
        $shell = new AppShellPayload($context, new GetPlatformModuleCatalog());

        $payload = $shell->for($viewer, 'tire-assembly');
        $keys = array_column($payload['navigation'], 'key');
        self::assertSame(['tire-registry', 'tire-assembly', 'tire-deposit', 'tire-masters'], $keys);
        $assembly = array_values(array_filter($payload['navigation'], static fn (array $item): bool => $item['key'] === 'tire-assembly'));
        self::assertSame('Armado', $assembly[0]['label']);
        self::assertStringEndsWith('/neumaticos/armado', $assembly[0]['href']);
        self::assertTrue($assembly[0]['active']);
        $registry = array_values(array_filter($payload['navigation'], static fn (array $item): bool => $item['key'] === 'tire-registry'));
        self::assertFalse($registry[0]['active']);

        $hidden = $shell->for($withoutTires, 'tire-assembly');
        self::assertNotContains('tire-assembly', array_column($hidden['navigation'], 'key'));
    }

    public function testQuickNavigationDoesNotGrantMaintenanceToAnActorWithoutAnEntryPermission(): void
    {
        $context = new GetAppShellContext(new AppShellReadModelFake());
        $actor = new ActorContext(10, 5, false, false, ['Administrador'], ['sucursales.ver'], [9]);

        $payload = (new AppShellPayload($context, new GetPlatformModuleCatalog()))->for($actor, 'dashboard');

        self::assertTrue($payload['moduleNavigation'][1]['disabled']);
        self::assertNull($payload['moduleNavigation'][1]['href']);
    }
}

final class AppShellReadModelFake implements AppShellReadModel
{
    public ?string $presentationProfile = null;

    public function fetch(ActorContext $actor): array
    {
        if ($actor->isSuperAdmin()) {
            return [
                'user' => ['nombre' => 'Super Admin', 'email' => 'super@example.test'],
                'company' => null,
                'branches' => [],
                'presentationProfile' => $this->presentationProfile,
            ];
        }

        return [
            'user' => ['nombre' => 'Usuario Demo', 'email' => 'user@example.test'],
            'company' => ['razon_social' => 'Transportes Demo SA', 'nombre_fantasia' => 'Transportes Demo'],
            'branches' => [['id' => 9, 'nombre' => 'Central']],
            'presentationProfile' => $this->presentationProfile,
        ];
    }
}
