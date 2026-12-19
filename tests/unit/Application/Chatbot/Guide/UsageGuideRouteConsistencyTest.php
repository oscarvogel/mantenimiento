<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot\Guide;

use App\Infrastructure\Chatbot\Guides\StaticUsageGuideCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Verifica que cada guía apunte a una ruta GET declarada en app/Config/Routes.php
 * y que el permiso de la guía coincida con el filtro de esa ruta.
 *
 * El parser resuelve los grupos de rutas: el path completo lleva los prefijos
 * de los grupos contenedores y el permiso puede heredarse del filtro del grupo
 * cuando la ruta no declara uno propio.
 */
final class UsageGuideRouteConsistencyTest extends TestCase
{
    public function testEveryGuideRoutePathExistsAsGetRouteWithMatchingPermission(): void
    {
        $routesFile = dirname(__DIR__, 5) . '/app/Config/Routes.php';
        $routes = $this->declaredGetRoutes((string) file_get_contents($routesFile));

        $guides = (new StaticUsageGuideCatalog())->all();
        self::assertNotEmpty($guides);

        $keys = array_map(static fn ($g) => $g->key, $guides);
        self::assertSame($keys, array_unique($keys), 'Hay claves de guía duplicadas.');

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

    /**
     * Mapa path completo => permiso de cada ruta GET declarada.
     *
     * @return array<string, string>
     */
    private function declaredGetRoutes(string $contents): array
    {
        $lines = explode("\n", $contents);
        $routes = [];
        $stack = [];
        $pending = null;
        $depth = 0;

        foreach ($lines as $i => $raw) {
            if (preg_match("/\\\$routes->get\\(\\s*'([^']*)'/", $raw, $m) === 1) {
                $permission = $this->permissionIn($this->statement($lines, $i));
                if ($permission === null) {
                    for ($s = count($stack) - 1; $s >= 0; $s--) {
                        if ($stack[$s]['permission'] !== null) {
                            $permission = $stack[$s]['permission'];
                            break;
                        }
                    }
                }
                if ($permission !== null) {
                    $parts = array_column($stack, 'prefix');
                    $parts[] = $m[1];
                    $full = trim(implode('/', array_filter($parts, static fn ($p) => $p !== '')), '/');
                    if ($full !== '') {
                        $routes[$full] = $permission;
                    }
                }
            }

            if (preg_match("/\\\$routes->group\\(\\s*'([^']*)'/", $raw, $g) === 1) {
                $pending = ['prefix' => $g[1], 'permission' => $this->permissionIn($raw)];
            } elseif ($pending !== null && $pending['permission'] === null) {
                $pending['permission'] = $this->permissionIn($raw);
            }

            $stripped = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"/", "''", $raw);
            $depth += substr_count($stripped, '{') - substr_count($stripped, '}');

            if ($pending !== null && str_contains($stripped, '{')) {
                $stack[] = ['prefix' => $pending['prefix'], 'permission' => $pending['permission'], 'bodyDepth' => $depth];
                $pending = null;
            }
            while ($stack !== [] && end($stack)['bodyDepth'] > $depth) {
                array_pop($stack);
            }
        }

        return $routes;
    }

    /**
     * Desde la línea $i, concatena hasta el primer ';' (máx. 5 líneas).
     *
     * @param list<string> $lines
     */
    private function statement(array $lines, int $i): string
    {
        $stmt = '';
        for ($j = $i; $j < count($lines) && $j < $i + 5; $j++) {
            $stmt .= $lines[$j] . "\n";
            if (str_contains($lines[$j], ';')) {
                break;
            }
        }

        return $stmt;
    }

    private function permissionIn(string $text): ?string
    {
        return preg_match("/permission:([a-zA-Z0-9_.]+)/", $text, $m) === 1 ? $m[1] : null;
    }
}
