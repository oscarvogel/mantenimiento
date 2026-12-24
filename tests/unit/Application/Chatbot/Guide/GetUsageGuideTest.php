<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot\Guide;

use App\Application\Chatbot\Guide\GetUsageGuide;
use App\Application\Chatbot\Guide\Port\UsageGuideCatalog;
use App\Application\Chatbot\Guide\Port\UsageGuideLinkBuilder;
use App\Application\Chatbot\Guide\UsageGuideAccess;
use App\Application\Identity\ActorContext;
use App\Application\Platform\GetPlatformModuleCatalog;
use App\Infrastructure\Chatbot\Guides\StaticUsageGuideCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

final class GetUsageGuideTest extends TestCase
{
    private function getter(): GetUsageGuide
    {
        return new GetUsageGuide(
            new StaticUsageGuideCatalog(),
            new class implements UsageGuideLinkBuilder {
                public function build(string $routePath): string
                {
                    return 'built:' . ltrim($routePath, '/');
                }
            },
        );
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

    /** @return array<string, array{string, string}> */
    public static function foundCases(): array
    {
        return [
            'crear' => ['viajes.crear', 'viajes/operativos/nuevo'],
            'cargar datos' => ['viajes.cargar_datos', 'viajes/operativos'],
            'finalizar' => ['viajes.finalizar', 'viajes/operativos'],
            'pagar liquidacion' => ['viajes.pagar_liquidacion', 'viajes/operativos'],
            'cuenta chofer' => ['viajes.cuenta_chofer', 'viajes/cuentas-choferes'],
        ];
    }

    #[DataProvider('foundCases')]
    public function testOperatorGetsGuideAndLinkWhenAllowed(string $key, string $routePath): void
    {
        $result = $this->getter()->execute($this->operator(), $key);

        self::assertSame('found', $result['status']);
        self::assertSame($key, $result['guide']['key']);
        self::assertSame($routePath, $result['guide']['route_path']);
        self::assertNotSame('', trim((string) $result['guide']['when_to_use']));
        self::assertNotEmpty($result['guide']['steps']);
        self::assertSame(['guide' => 'built:' . $routePath], $result['links']);
    }

    /** @return array<string, array{string}> */
    public static function forbiddenActorKeys(): array
    {
        return [
            'crear' => ['viajes.crear'],
            'cargar datos' => ['viajes.cargar_datos'],
            'finalizar' => ['viajes.finalizar'],
            'pagar liquidacion' => ['viajes.pagar_liquidacion'],
            'cuenta chofer' => ['viajes.cuenta_chofer'],
        ];
    }

    #[DataProvider('forbiddenActorKeys')]
    public function testReadOnlyActorGetsForbiddenWithoutLinkOrSteps(string $key): void
    {
        $result = $this->getter()->execute($this->readOnlyTrips(), $key);

        self::assertSame('forbidden', $result['status']);
        self::assertArrayNotHasKey('links', $result);
        self::assertArrayNotHasKey('guide', $result);
        self::assertArrayNotHasKey('steps', $result);
        self::assertNotSame('', trim((string) $result['title']));
        self::assertStringContainsString('no tiene permiso', (string) $result['message']);
        self::assertStringContainsString('pedí acceso a un administrador', (string) $result['message']);
    }

    public function testActorWithoutTripsPermissionsGetsForbiddenWithoutLink(): void
    {
        $result = $this->getter()->execute($this->withoutTrips(), 'viajes.crear');

        self::assertSame('forbidden', $result['status']);
        self::assertArrayNotHasKey('links', $result);
        self::assertArrayNotHasKey('guide', $result);
        self::assertArrayNotHasKey('steps', $result);
    }

    public function testSuperAdminGetsForbiddenWithoutLink(): void
    {
        $result = $this->getter()->execute($this->superAdmin(), 'viajes.crear');

        self::assertSame('forbidden', $result['status']);
        self::assertArrayNotHasKey('links', $result);
        self::assertArrayNotHasKey('guide', $result);
        self::assertArrayNotHasKey('steps', $result);
    }

    /** @return array<string, array{string}> */
    public static function missingKeys(): array
    {
        return [
            'inexistente' => ['viajes.inexistente'],
            'otro modulo' => ['ordenes.crear'],
            'vacia' => [''],
            'espacios' => ['   '],
        ];
    }

    #[DataProvider('missingKeys')]
    public function testUnknownOrEmptyKeyReturnsNotFound(string $key): void
    {
        $result = $this->getter()->execute($this->operator(), $key);

        self::assertSame('not_found', $result['status']);
        self::assertArrayNotHasKey('links', $result);
        self::assertArrayNotHasKey('guide', $result);
        self::assertArrayNotHasKey('steps', $result);
        self::assertNotSame('', trim((string) $result['message']));
    }

    public function testUseCaseOnlyDependsOnReadPortsAndAccessPolicy(): void
    {
        $constructor = (new ReflectionClass(GetUsageGuide::class))->getConstructor();
        self::assertNotNull($constructor);

        $types = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            $types[] = $type->getName();
        }
        sort($types);
        $expected = [
            UsageGuideCatalog::class,
            UsageGuideLinkBuilder::class,
            UsageGuideAccess::class,
        ];
        sort($expected);
        self::assertSame($expected, $types);

        $accessConstructor = (new ReflectionClass(UsageGuideAccess::class))->getConstructor();
        self::assertNotNull($accessConstructor);
        $accessTypes = [];
        foreach ($accessConstructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            $accessTypes[] = $type->getName();
        }
        self::assertSame([GetPlatformModuleCatalog::class], $accessTypes);
    }
}
