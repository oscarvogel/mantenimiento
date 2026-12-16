<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot\Guide;

use App\Infrastructure\Chatbot\Guides\StaticUsageGuideCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Verifica que cada guía apunte a una ruta GET declarada en app/Config/Routes.php
 * y que el permiso de la guía coincida con el filtro de esa ruta.
 */
final class UsageGuideRouteConsistencyTest extends TestCase
{
    public function testEveryGuideRoutePathExistsAsGetRouteWithMatchingPermission(): void
    {
        $routesFile = dirname(__DIR__, 5) . '/app/Config/Routes.php';
        $contents = (string) file_get_contents($routesFile);

        preg_match_all(
            "/\\\$routes->get\\(\\s*'([^']+)'[^;]*?permission:([a-zA-Z0-9_.]+)/s",
            $contents,
            $matches,
            PREG_SET_ORDER,
        );

        $routes = [];
        foreach ($matches as $match) {
            $routes[$match[1]] = $match[2];
        }

        $guides = (new StaticUsageGuideCatalog())->all();
        self::assertNotEmpty($guides);

        foreach ($guides as $guide) {
            self::assertArrayHasKey(
                $guide->routePath,
                $routes,
                sprintf('La guía "%s" apunta a "%s", que no es una ruta GET con permiso declarada.', $guide->key, $guide->routePath),
            );
            self::assertSame(
                $guide->permission,
                $routes[$guide->routePath],
                sprintf('La guía "%s" declara permiso "%s" pero la ruta "%s" filtra por "%s".', $guide->key, $guide->permission, $guide->routePath, $routes[$guide->routePath]),
            );
            self::assertNotSame('', trim($guide->routeLabel));
            self::assertNotSame('', trim($guide->whenToUse));
            self::assertNotSame('', trim($guide->summary));
            self::assertNotEmpty($guide->steps);
            self::assertNotEmpty($guide->requiredData);
            self::assertNotEmpty($guide->preconditions);
            self::assertNotEmpty($guide->commonBlocks);
            self::assertNotSame('', trim($guide->menuPath));
        }
    }
}
