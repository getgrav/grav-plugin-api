<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit;

use FastRoute\Dispatcher;
use Grav\Common\Config\Config;
use Grav\Plugin\Api\ApiRouter;
use Grav\Plugin\Api\RouteRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\Event\Event;

/**
 * The route cache's identity is the route table itself, so whatever changes the routes (installing, enabling,
 * disabling or upgrading a plugin) gets a fresh table without a manual cache clear, and a table built while the web
 * server still ran an upgraded plugin's old code is never reused once the new code runs (flex-objects#247).
 */
#[CoversClass(ApiRouter::class)]
#[CoversClass(RouteRecorder::class)]
final class ApiRouterFingerprintTest extends TestCase
{
    private string $cacheDir = '';

    protected function tearDown(): void
    {
        if ($this->cacheDir !== '' && is_dir($this->cacheDir)) {
            array_map('unlink', glob($this->cacheDir . '/*') ?: []);
            rmdir($this->cacheDir);
        }
    }

    #[Test]
    public function the_same_routes_give_the_same_identity(): void
    {
        $first = new RouteRecorder();
        $first->addRoute('GET', '/shop', ['Shop', 'index']);
        $again = new RouteRecorder();
        $again->addRoute('GET', '/shop', ['Shop', 'index']);

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $first->fingerprint());
        self::assertSame($first->fingerprint(), $again->fingerprint());
    }

    #[Test]
    public function a_changed_route_or_handler_moves_the_identity(): void
    {
        $base = new RouteRecorder();
        $base->addRoute('GET', '/shop', ['Shop', 'index']);
        $route = new RouteRecorder();
        $route->addRoute('GET', '/shop/{id}', ['Shop', 'index']);
        $handler = new RouteRecorder();
        $handler->addRoute('GET', '/shop', ['Shop', 'list']);

        self::assertNotSame($base->fingerprint(), $route->fingerprint());
        self::assertNotSame($base->fingerprint(), $handler->fingerprint());
    }

    #[Test]
    public function a_plugin_whose_code_registers_a_new_route_gets_it_without_a_cache_clear(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/api-route-cache-' . bin2hex(random_bytes(4));
        mkdir($this->cacheDir);
        $config = new Config(['plugins' => ['shop' => ['enabled' => true]]]);
        $locator = new class ($this->cacheDir) {
            public function __construct(private readonly string $dir) {}

            public function findResource(string $uri, bool $absolute = true, bool $first = false): string|false
            {
                // No blueprints.yaml: the plugin set and its files look the same on both builds.
                return str_starts_with($uri, 'cache://api') ? $this->dir : false;
            }
        };
        $grav = TestHelper::createMockGrav(['config' => $config, 'locator' => $locator]);

        $routes = [['/shop/orders', ['Shop', 'orders']]];
        $grav->addListener('onApiRegisterRoutes', static function (Event $event) use (&$routes): void {
            foreach ($routes as [$path, $handler]) {
                $event['routes']->get($path, $handler);
            }
        });
        $router = new class ($grav, $config) extends ApiRouter {
            public function table(): Dispatcher
            {
                return $this->createDispatcher();
            }
        };

        self::assertSame(Dispatcher::FOUND, $router->table()->dispatch('GET', '/shop/orders')[0]);

        // The upgraded plugin's code now runs and adds a route; nothing else the old identity looked at moved.
        $routes[] = ['/shop/palette', ['Shop', 'palette']];
        $info = $router->table()->dispatch('GET', '/shop/palette');

        self::assertSame(Dispatcher::FOUND, $info[0], 'The route table built from the old code was reused.');
        self::assertSame(['Shop', 'palette'], $info[1]);
    }
}
