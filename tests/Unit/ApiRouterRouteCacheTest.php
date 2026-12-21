<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit;

use FastRoute\Dispatcher;
use Grav\Common\Config\Config;
use Grav\Plugin\Api\ApiRouter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\Event\Event;

/**
 * Right after a cache clear several requests build the route table at once (admin2 sends them in parallel). A request
 * that finds the cache file while another one is still writing it must not fail: the file only ever appears complete,
 * and a file that is empty or cut short anyway is rebuilt instead of failing every request (#83).
 */
#[CoversClass(ApiRouter::class)]
final class ApiRouterRouteCacheTest extends TestCase
{
    private string $cacheDir = '';

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/api-route-cache-' . bin2hex(random_bytes(4));
        mkdir($this->cacheDir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->cacheDir . '/*') ?: []);
        rmdir($this->cacheDir);
    }

    #[Test]
    public function the_table_is_cached_complete_with_no_temporary_file_left_behind(): void
    {
        self::assertSame(Dispatcher::FOUND, $this->router()->table()->dispatch('GET', '/shop/orders/7')[0]);

        $files = glob($this->cacheDir . '/*') ?: [];
        self::assertCount(1, $files, 'Only the cache file belongs in cache://api: ' . implode(', ', $files));
        self::assertMatchesRegularExpression('#/route\.[0-9a-f]{16}\.cache$#', $files[0]);
        self::assertIsArray(include $files[0]);
    }

    #[Test]
    public function an_empty_cache_file_from_a_write_in_progress_is_rebuilt(): void
    {
        $file = $this->cacheFile();
        file_put_contents($file, '');

        $info = $this->router()->table()->dispatch('GET', '/shop/orders/7');

        self::assertSame(Dispatcher::FOUND, $info[0]);
        self::assertSame(['Shop', 'order'], $info[1]);
        self::assertIsArray(include $file, 'The empty file was not replaced by the complete table.');
    }

    #[Test]
    public function a_half_written_cache_file_is_rebuilt(): void
    {
        $file = $this->cacheFile();
        $complete = (string) file_get_contents($file);
        file_put_contents($file, substr($complete, 0, intdiv(strlen($complete), 2)));

        $info = $this->router()->table()->dispatch('GET', '/shop/orders/7');

        self::assertSame(Dispatcher::FOUND, $info[0]);
        self::assertSame($complete, file_get_contents($file), 'The half-written file was not replaced.');
    }

    /** Build the table once and return the cache file it was written to. */
    private function cacheFile(): string
    {
        $this->router()->table();
        $files = glob($this->cacheDir . '/route.*.cache') ?: [];
        self::assertCount(1, $files);

        return $files[0];
    }

    private function router(): object
    {
        $config = new Config(['plugins' => ['shop' => ['enabled' => true]]]);
        $locator = new class ($this->cacheDir) {
            public function __construct(private readonly string $dir) {}

            public function findResource(string $uri, bool $absolute = true, bool $first = false): string|false
            {
                return str_starts_with($uri, 'cache://api') ? $this->dir : false;
            }
        };
        $grav = TestHelper::createMockGrav(['config' => $config, 'locator' => $locator]);
        $grav->addListener('onApiRegisterRoutes', static function (Event $event): void {
            $event['routes']->get('/shop/orders/{id}', ['Shop', 'order']);
        });

        return new class ($grav, $config) extends ApiRouter {
            public function table(): Dispatcher
            {
                return $this->createDispatcher();
            }
        };
    }
}
