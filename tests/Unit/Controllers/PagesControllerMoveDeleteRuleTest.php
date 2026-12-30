<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Plugin\Api\Controllers\PagesController;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A page that inherits a rule denying `delete` can't be moved to a parent where
 * it would no longer inherit that rule. Moves that end under the same rule, and
 * moves of a page that carries the rule itself, work as before.
 *
 *     /team            defaults: crul-d
 *     /team/contract
 *     /team/archive
 *     /open
 *     /open/pinned     defaults: -d
 *     /closed          defaults: -c
 */
#[CoversClass(PagesController::class)]
class PagesControllerMoveDeleteRuleTest extends TestCase
{
    private const RULES = ['/team' => 'crul-d', '/open/pinned' => '-d', '/closed' => '-c'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/grav-api-move-rule-' . bin2hex(random_bytes(6));
        foreach (['team/contract', 'team/archive', 'open/pinned', 'closed'] as $folder) {
            mkdir($this->dir . '/' . $folder, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
        Grav::resetInstance();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, ?string}> route, new parent, the action named in the refusal */
    public static function moves(): iterable
    {
        yield 'out of the rule' => ['/team/contract', '/open', 'delete'];
        yield 'out of the rule, to the top level' => ['/team/contract', '/', 'delete'];
        yield 'inside the section' => ['/team/contract', '/team/archive', null];
        yield 'with a rule of its own' => ['/open/pinned', '/', null];
        yield 'no delete rule' => ['/open', '/team', null];
        yield 'to a parent that denies create' => ['/open', '/closed', 'create'];
    }

    #[Test]
    #[DataProvider('moves')]
    public function move_and_reorganize_agree(string $route, string $parent, ?string $denied): void
    {
        $body = ['operations' => [['route' => $route, 'parent' => $parent]]];
        $this->assertOutcome($denied, $route, $parent, 'reorganize', $body, []);

        if ($denied === null) {
            rename($this->dir . rtrim($parent, '/') . '/' . basename($route), $this->dir . $route);
        }
        $this->assertOutcome($denied, $route, $parent, 'move', ['parent' => $parent], ['route' => ltrim($route, '/')]);
    }

    #[Test]
    public function the_top_level_can_deny_create_to_a_reorganize(): void
    {
        $body = ['operations' => [['route' => '/open/pinned', 'parent' => '/']]];
        $this->assertOutcome('create', '/open/pinned', '/', 'reorganize', $body, [], ['/' => '-c'] + self::RULES);
    }

    #[Test]
    public function a_rule_for_authors_is_about_the_page_that_moves(): void
    {
        $body = ['operations' => [['route' => '/team/contract', 'parent' => '/open']]];
        $rules = ['/team' => ['groups' => ['authors' => 'crul-d']], '/team/contract' => ['authors' => ['editor']]];
        $this->assertOutcome('delete', '/team/contract', '/open', 'reorganize', $body, [], $rules);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $params
     * @param array<string, string|array<string, mixed>> $rules
     */
    private function assertOutcome(?string $denied, string $route, string $parent, string $method, array $body, array $params, array $rules = self::RULES): void
    {
        $request = TestHelper::createMockRequest(
            method: 'POST',
            path: '/api/v1/pages',
            headers: ['Content-Type' => 'application/json'],
            body: json_encode($body),
            attributes: [
                'api_user' => TestHelper::createMockUser('editor', [
                    'access' => ['api' => ['access' => true, 'pages' => ['read' => true, 'write' => true]]],
                ]),
                'json_body' => $body,
                'route_params' => $params,
            ],
        );

        $message = null;
        try {
            $this->controller($rules)->{$method}($request);
        } catch (ForbiddenException $e) {
            $message = $e->getMessage();
        }

        $target = $this->dir . rtrim($parent, '/') . '/' . basename($route);
        if ($denied === null) {
            self::assertNull($message, $method);
            self::assertDirectoryExists($target, $method);
        } else {
            self::assertStringContainsString("deny '{$denied}'", (string) $message, $method);
            self::assertDirectoryExists($this->dir . $route, $method);
        }
    }

    /** @param array<string, string|array<string, mixed>> $rules */
    private function controller(array $rules): PagesController
    {
        $known = [];
        foreach (['/', '/team', '/team/contract', '/team/archive', '/open', '/open/pinned', '/closed'] as $route) {
            $parent = $route === '/' ? null : $known[rtrim(dirname($route), '/') ?: '/'];
            $header = ['title' => $route] + (isset($rules[$route]) ? ['permissions' => is_array($rules[$route]) ? $rules[$route] : ['groups' => ['defaults' => $rules[$route]]]] : []);
            $page = $this->createMock(PageInterface::class);
            $page->method('route')->willReturn($route);
            $page->method('rawRoute')->willReturn($route);
            $page->method('slug')->willReturn(basename($route));
            $page->method('path')->willReturn(rtrim($this->dir . $route, '/'));
            $page->method('order')->willReturn(null);
            $page->method('root')->willReturn($route === '/');
            $page->method('header')->willReturn(json_decode((string) json_encode($header)));
            $page->method('children')->willReturn(new \ArrayIterator([]));
            $page->method('parent')->willReturn($parent);
            $known[$route] = $page;
        }

        $pages = new class ($known) {
            /** @param array<string, PageInterface> $known */
            public function __construct(private readonly array $known) {}

            public function root(): PageInterface { return $this->known['/']; }

            public function enablePages(): void {}

            public function reset(): void {}

            public function markChanged(): void {}

            /** @return array<string, PageInterface> */
            public function instances(): array { return $this->known; }

            public function find(string $route): ?PageInterface { return $this->known[$route] ?? null; }
        };
        $language = new class {
            public function getActive(): ?string { return null; }

            public function enabled(): bool { return false; }

            public function resetFallbackPageExtensions(): void {}
        };
        $locator = new class ($this->dir) {
            public function __construct(private readonly string $base) {}

            public function findResource(string $uri, bool $absolute = false): string
            {
                return str_starts_with($uri, 'page://') ? $this->base : $this->base . '/cache';
            }
        };
        $config = new Config(['plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']]]);

        return new PagesController(
            TestHelper::createMockGrav(['config' => $config, 'pages' => $pages, 'language' => $language, 'locator' => $locator]),
            $config,
        );
    }
}
