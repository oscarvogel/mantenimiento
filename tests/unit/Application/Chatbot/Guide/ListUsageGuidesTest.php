<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot\Guide;

use App\Application\Chatbot\Guide\ListUsageGuides;
use App\Application\Chatbot\Guide\Port\UsageGuideCatalog;
use App\Application\Chatbot\Guide\UsageGuideAccess;
use App\Application\Identity\ActorContext;
use App\Application\Platform\GetPlatformModuleCatalog;
use App\Infrastructure\Chatbot\Guides\StaticUsageGuideCatalog;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

final class ListUsageGuidesTest extends TestCase
{
    private function lister(): ListUsageGuides
    {
        return new ListUsageGuides(new StaticUsageGuideCatalog());
    }

    private function operator(): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => 1,
            'company_id' => 1,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['operador'],
            'permissions' => ['chatbot.usar', 'viajes.ver', 'viajes.operar', 'viajes.liquidar', 'viajes.liquidacion_chofer.ver'],
            'branch_ids' => [1],
        ]);
    }

    private function readOnlyTrips(): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => 1,
            'company_id' => 1,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['consulta'],
            'permissions' => ['chatbot.usar', 'viajes.ver'],
            'branch_ids' => [1],
        ]);
    }

    private function withoutTrips(): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => 1,
            'company_id' => 1,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['tecnico'],
            'permissions' => ['chatbot.usar', 'equipos.ver'],
            'branch_ids' => [1],
        ]);
    }

    private function superAdmin(): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => 99,
            'company_id' => null,
            'super_admin' => true,
            'all_company_branches' => false,
            'roles' => ['superadmin'],
            'permissions' => ['chatbot.usar', 'viajes.ver', 'viajes.operar'],
            'branch_ids' => [],
        ]);
    }

    public function testIndexListsGuidesWithoutStepsOrLinks(): void
    {
        $result = $this->lister()->execute($this->operator());

        $keys = array_column($result['guides'], 'key');
        self::assertSame(
            [
                'viajes.crear', 'viajes.cargar_datos', 'viajes.finalizar', 'viajes.pagar_liquidacion', 'viajes.cuenta_chofer',
                'medicion.qr_sin_millon',
                'empleados.alta', 'empleados.gestion',
                'equipos.alta', 'equipos.ficha',
                'lecturas.cargar', 'lecturas.corregir',
                'planes.asignar', 'planes.generar_ot',
                'ordenes.registrar_correctivo', 'ordenes.ciclo', 'ordenes.importar_documento',
                'proveedores.gestionar',
                'importaciones.general', 'importaciones.choferes',
                'admin.usuarios', 'admin.sucursales',
                'neumaticos.alta', 'neumaticos.colocacion', 'neumaticos.armado', 'neumaticos.deposito',
                'facturacion.emitir', 'facturacion.consultar',
                'automatizaciones.consultar',
                'gerencial.tablero_flota', 'gerencial.costo_teorico',
                'reportes.consultar', 'reportes.telemetria',
                'combustible.consultar', 'combustible.precios_faltantes',
            ],
            $keys,
        );

        foreach ($result['guides'] as $item) {
            self::assertSame(['key', 'module', 'title', 'when_to_use', 'available'], array_keys($item));
            self::assertNotSame('', trim((string) $item['module']));
            self::assertNotSame('', trim((string) $item['title']));
            self::assertNotSame('', trim((string) $item['when_to_use']));
            if ($item['module'] === 'trips') {
                self::assertTrue($item['available']);
            }
            self::assertArrayNotHasKey('steps', $item);
            self::assertArrayNotHasKey('links', $item);
        }
        self::assertArrayNotHasKey('links', $result);
    }

    public function testCatalogIncludesMeasurementSixDigitsGuide(): void
    {
        $guides = (new StaticUsageGuideCatalog())->all();
        $keys = array_column(array_map(static fn ($guide): array => $guide->toArray(), $guides), 'key');

        self::assertContains('medicion.qr_sin_millon', $keys);
    }

    public function testOperatorWithTripsPermissionsSeesAllGuidesAvailable(): void
    {
        $result = $this->lister()->execute($this->operator());

        foreach ($result['guides'] as $item) {
            if ($item['module'] === 'trips') {
                self::assertTrue($item['available'], $item['key']);
            }
        }
    }

    public function testReadOnlyTripsActorSeesAllGuidesUnavailable(): void
    {
        $result = $this->lister()->execute($this->readOnlyTrips());

        self::assertCount(count((new StaticUsageGuideCatalog())->all()), $result['guides']);
        foreach ($result['guides'] as $item) {
            self::assertFalse($item['available'], $item['key']);
        }
        self::assertArrayNotHasKey('links', $result);
    }

    public function testActorWithoutTripsPermissionsSeesAllGuidesUnavailable(): void
    {
        $result = $this->lister()->execute($this->withoutTrips());

        foreach ($result['guides'] as $item) {
            self::assertFalse($item['available'], $item['key']);
        }
    }

    public function testSuperAdminSeesAllGuidesUnavailable(): void
    {
        $result = $this->lister()->execute($this->superAdmin());

        foreach ($result['guides'] as $item) {
            self::assertFalse($item['available'], $item['key']);
        }
    }

    public function testModuleFilterLimitsTheIndex(): void
    {
        $result = $this->lister()->execute($this->operator(), 'trips');
        self::assertCount(5, $result['guides']);

        $empty = $this->lister()->execute($this->operator(), 'inexistente');
        self::assertSame([], $empty['guides']);
    }

    public function testUseCaseOnlyDependsOnReadCatalogAndAccessPolicy(): void
    {
        $this->assertConstructorOnlyDependsOn(ListUsageGuides::class, [
            UsageGuideCatalog::class,
            UsageGuideAccess::class,
        ]);
        $this->assertConstructorOnlyDependsOn(UsageGuideAccess::class, [
            GetPlatformModuleCatalog::class,
        ]);
    }

    /**
     * @param class-string $class
     * @param list<class-string> $expected
     */
    private function assertConstructorOnlyDependsOn(string $class, array $expected): void
    {
        $constructor = (new ReflectionClass($class))->getConstructor();
        self::assertNotNull($constructor);

        $types = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            $types[] = $type->getName();
        }
        sort($types);
        sort($expected);

        self::assertSame($expected, $types);
    }
}
