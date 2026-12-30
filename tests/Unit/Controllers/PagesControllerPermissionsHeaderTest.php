<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Plugin\Api\Controllers\PagesController;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A page's own rules (`header.permissions`) can only be changed by a caller who
 * may manage page permissions: super within the API-key scope cap, or
 * `api.config`. That is the gate on the Page Permissions section of the
 * blueprint, and every page write applies it too: PATCH in both header modes,
 * POST /pages, translate and sync.
 */
class PagesControllerPermissionsHeaderTest extends TestCase
{
    private const RULES = ['groups' => ['editors' => 'ru-d']];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/grav_api_perm_header_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/acl', 0777, true);
        file_put_contents($this->root . '/acl/default.md', "---\ntitle: ACL\n---\nBody\n");
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
        Grav::resetInstance();
    }

    /** Site-wide page editor, no configuration access. */
    private function editor(): UserInterface
    {
        return TestHelper::createMockUser('ed', [
            'username' => 'ed',
            'groups' => ['editors'],
            'access' => ['api' => ['access' => true, 'pages' => ['read' => true, 'write' => true]]],
        ]);
    }

    /** No site-wide page write: may only update pages whose rules grant it. */
    private function pageLevelEditor(): UserInterface
    {
        return TestHelper::createMockUser('lim', [
            'username' => 'lim',
            'groups' => ['editors'],
            'access' => ['api' => ['access' => true, 'pages' => ['read' => true]]],
        ]);
    }

    private function configUser(): UserInterface
    {
        return TestHelper::createMockUser('cfg', [
            'username' => 'cfg',
            'access' => ['api' => ['access' => true, 'config' => true, 'pages' => ['read' => true, 'write' => true]]],
        ]);
    }

    private function superUser(): UserInterface
    {
        return TestHelper::createMockUser('root', [
            'username' => 'root',
            'access' => ['api' => ['access' => true, 'super' => true]],
        ]);
    }

    /**
     * A page whose header() keeps what is set on it, and whose save() records
     * the header it was saved with.
     *
     * @param array<string, mixed> $header
     * @param list<array<string, mixed>> $saved
     */
    private function page(string $route, array $header, array &$saved, array $languages = []): PageInterface
    {
        $state = json_decode((string) json_encode($header));
        $name = 'default.md';
        $path = $this->root . '/acl';

        $page = $this->createMock(PermissionsHeaderTestPage::class);
        $page->method('header')->willReturnCallback(static function ($var = null) use (&$state) {
            if ($var !== null) {
                $state = $var;
            }

            return $state;
        });
        $page->method('save')->willReturnCallback(static function () use (&$state, &$saved): void {
            $saved[] = json_decode((string) json_encode($state), true);
        });
        $page->method('rawRoute')->willReturn($route);
        $page->method('route')->willReturn($route);
        $page->method('slug')->willReturn(basename($route));
        $page->method('path')->willReturn($path);
        $page->method('parent')->willReturn(null);
        $page->method('children')->willReturn(new \ArrayIterator([]));
        $page->method('language')->willReturn(null);
        $page->method('template')->willReturn('default');
        $page->method('title')->willReturn((string) ($header['title'] ?? ''));
        $page->method('rawMarkdown')->willReturn('Body');
        $page->method('media')->willReturn(new class {
            public function all(): array { return []; }
        });
        $page->method('translatedLanguages')->willReturn($languages);
        $page->method('untranslatedLanguages')->willReturn([]);
        $page->method('name')->willReturnCallback(static function ($var = null) use (&$name) {
            if ($var !== null) {
                $name = $var;
            }

            return $name;
        });
        $page->method('filePath')->willReturnCallback(static function () use (&$name, $path) {
            return $path . '/' . $name;
        });

        return $page;
    }

    /**
     * @param array<string, PageInterface|array<string, PageInterface>> $routes route => page, or route => [lang => page]
     */
    private function controller(array $routes, bool $multilang = false): PagesController
    {
        $config = new Config([
            'plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']],
        ]);

        $language = new class ($multilang) {
            public ?string $active = null;
            public function __construct(private bool $multilang)
            {
                $this->active = $multilang ? 'en' : null;
            }
            public function getActive(): ?string { return $this->active; }
            public function setActive($lang): void { $this->active = $lang; }
            public function resetFallbackPageExtensions(): void {}
            public function enabled(): bool { return $this->multilang; }
            public function validate($lang): bool { return in_array($lang, ['en', 'fr'], true); }
            public function getLanguages(): array { return $this->multilang ? ['en', 'fr'] : []; }
            public function getDefault(): string { return 'en'; }
        };

        $pages = new class ($routes, $language) {
            public function __construct(private array $routes, private object $language) {}
            public function reset(): void {}
            public function enablePages(): void {}
            public function markChanged(): void {}
            public function root(): ?PageInterface { return null; }
            public function find(string $route): ?PageInterface
            {
                $entry = $this->routes[$route] ?? null;

                return is_array($entry) ? ($entry[$this->language->getActive()] ?? null) : $entry;
            }
        };

        $locator = new class ($this->root) {
            public function __construct(private string $root) {}
            public function findResource(string $uri, bool $absolute = false): string
            {
                return str_starts_with($uri, 'page://') ? $this->root : $this->root . '/cache';
            }
        };

        return new PagesController(TestHelper::createMockGrav([
            'config' => $config,
            'language' => $language,
            'pages' => $pages,
            'locator' => $locator,
            'events' => new class {
                public function dispatch(object $event, ?string $eventName = null): object { return $event; }
            },
            'debugger' => new class {
                public function enabled(): bool { return false; }
            },
        ]), $config);
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string>|null $scopes API-key scopes, null for a session/JWT request
     */
    private function request(UserInterface $user, array $body, string $route = '', string $method = 'PATCH', ?array $scopes = null): ServerRequestInterface
    {
        $attributes = ['api_user' => $user, 'json_body' => $body, 'route_params' => ['route' => $route]];
        if ($scopes !== null) {
            $attributes['api_key_scopes'] = $scopes;
        }

        return TestHelper::createMockRequest(method: $method, attributes: $attributes);
    }

    /**
     * Stop a write at the event fired just before the page is written, and
     * keep the header it would have been written with.
     *
     * @param array<string, mixed>|null $header
     */
    private function stopBeforeWrite(string $event, ?array &$header): void
    {
        Grav::instance()->addListener($event, static function ($e) use (&$header): void {
            $header = $e['header'];
            throw new \LogicException('written');
        });
    }

    private function refused(callable $do): void
    {
        try {
            $do();
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('page permissions', $e->getMessage());

            return;
        } catch (\LogicException $e) {
            self::assertSame('written', $e->getMessage());
        }

        self::fail('The request was accepted.');
    }

    // -------------------------------------------------------
    // PATCH /pages/{route}
    // -------------------------------------------------------

    #[Test]
    public function an_editor_cannot_change_the_rules_of_a_page(): void
    {
        $saved = [];
        $controller = $this->controller(['/acl' => $this->page('/acl', ['title' => 'ACL', 'permissions' => self::RULES], $saved)]);

        $this->refused(fn () => $controller->update($this->request(
            $this->editor(),
            ['header' => ['permissions' => ['groups' => ['editors' => 'crud']]]],
            'acl',
        )));
        self::assertSame([], $saved);
    }

    #[Test]
    public function an_editor_cannot_remove_the_rules_of_a_page(): void
    {
        $saved = [];
        $controller = $this->controller(['/acl' => $this->page('/acl', ['title' => 'ACL', 'permissions' => self::RULES], $saved)]);

        $this->refused(fn () => $controller->update($this->request(
            $this->editor(),
            ['header' => ['permissions' => null]],
            'acl',
        )));
        $this->refused(fn () => $controller->update($this->request(
            $this->editor(),
            ['header' => ['title' => 'ACL'], 'header_mode' => 'replace'],
            'acl',
        )));
        self::assertSame([], $saved);
    }

    #[Test]
    public function an_editor_cannot_add_rules_to_a_page_that_has_none(): void
    {
        $saved = [];
        $controller = $this->controller(['/acl' => $this->page('/acl', ['title' => 'ACL'], $saved)]);

        $this->refused(fn () => $controller->update($this->request(
            $this->editor(),
            ['header' => ['permissions' => ['groups' => ['editors' => 'crud']]]],
            'acl',
        )));
        self::assertSame([], $saved);
    }

    #[Test]
    public function a_page_level_update_grant_cannot_widen_itself(): void
    {
        // The page grants `editors` read + update, which is all that lets this
        // account (no api.pages.write) edit it at all.
        $saved = [];
        $controller = $this->controller(['/acl' => $this->page('/acl', ['title' => 'ACL', 'permissions' => ['groups' => ['editors' => 'ru']]], $saved)]);

        $this->refused(fn () => $controller->update($this->request(
            $this->pageLevelEditor(),
            ['header' => ['permissions' => ['groups' => ['editors' => 'crud']]]],
            'acl',
        )));
        self::assertSame([], $saved);
    }

    #[Test]
    public function a_key_scoped_to_page_writes_cannot_change_rules_even_on_a_super_account(): void
    {
        $saved = [];
        $controller = $this->controller(['/acl' => $this->page('/acl', ['title' => 'ACL', 'permissions' => self::RULES], $saved)]);

        $this->refused(fn () => $controller->update($this->request(
            $this->superUser(),
            ['header' => ['permissions' => ['groups' => ['editors' => 'crud']]]],
            'acl',
            scopes: ['api.pages.write'],
        )));
        self::assertSame([], $saved);
    }

    #[Test]
    public function an_editor_still_saves_a_page_that_has_rules(): void
    {
        $saved = [];
        $controller = $this->controller(['/acl' => $this->page('/acl', ['title' => 'ACL', 'permissions' => self::RULES], $saved)]);

        // Normal mode: a delta without the rules.
        $controller->update($this->request($this->editor(), ['header' => ['menu' => 'Edited']], 'acl'));
        // Expert mode: the whole header back, rules unchanged.
        $controller->update($this->request(
            $this->editor(),
            ['header' => ['title' => 'Edited', 'menu' => 'Edited', 'permissions' => self::RULES], 'header_mode' => 'replace'],
            'acl',
        ));

        self::assertCount(2, $saved);
        self::assertSame('Edited', $saved[1]['title']);
        self::assertSame(self::RULES, $saved[0]['permissions']);
        self::assertSame(self::RULES, $saved[1]['permissions']);
    }

    #[Test]
    public function config_and_super_callers_change_rules(): void
    {
        foreach ([$this->configUser(), $this->superUser()] as $user) {
            $saved = [];
            $controller = $this->controller(['/acl' => $this->page('/acl', ['title' => 'ACL', 'permissions' => self::RULES], $saved)]);

            $controller->update($this->request($user, ['header' => ['permissions' => ['groups' => ['editors' => 'crud']]]], 'acl'));

            self::assertSame(['groups' => ['editors' => 'crud']], $saved[0]['permissions'], $user->username);
        }
    }

    // -------------------------------------------------------
    // POST /pages
    // -------------------------------------------------------

    #[Test]
    public function an_editor_cannot_create_a_page_with_rules(): void
    {
        $controller = $this->controller([]);
        $header = null;
        $this->stopBeforeWrite('onApiBeforePageCreate', $header);

        $this->refused(fn () => $controller->create($this->request(
            $this->editor(),
            ['route' => '/fresh', 'title' => 'Fresh', 'header' => ['permissions' => ['inherit' => false, 'groups' => ['editors' => 'crudp']]]],
            method: 'POST',
        )));
        self::assertNull($header);
    }

    // -------------------------------------------------------
    // POST /pages/{route}/translate and /sync
    // -------------------------------------------------------

    #[Test]
    public function a_new_translation_keeps_the_rules_of_its_source(): void
    {
        $saved = [];
        $source = $this->page('/acl', ['title' => 'ACL', 'permissions' => self::RULES], $saved, ['en' => '/acl']);
        $controller = $this->controller(['/acl' => ['en' => $source]], true);
        $header = null;
        $this->stopBeforeWrite('onApiBeforePageTranslate', $header);

        $this->refused(fn () => $controller->translate($this->request(
            $this->editor(),
            ['lang' => 'fr', 'header' => ['title' => 'ACL FR', 'permissions' => ['groups' => ['editors' => 'crud']]]],
            'acl',
            'POST',
        )));

        // A header sent without the rules gets the source's.
        try {
            $controller->translate($this->request($this->editor(), ['lang' => 'fr', 'header' => ['title' => 'ACL FR']], 'acl', 'POST'));
        } catch (\LogicException) {
        }
        self::assertSame('ACL FR', $header['title'] ?? null);
        self::assertSame(self::RULES, $header['permissions'] ?? null);
    }

    #[Test]
    public function a_new_translation_uses_the_title_sent_without_a_header(): void
    {
        // getgrav/grav-plugin-api#84
        foreach (['About us' => ['lang' => 'fr', 'title' => 'About us'], 'ACL' => ['lang' => 'fr']] as $title => $body) {
            $saved = [];
            $source = $this->page('/acl', ['title' => 'ACL', 'menu' => 'Menu'], $saved, ['en' => '/acl']);
            $controller = $this->controller(['/acl' => ['en' => $source]], true);
            $header = null;
            $this->stopBeforeWrite('onApiBeforePageTranslate', $header);
            try {
                $controller->translate($this->request($this->editor(), $body, 'acl', 'POST'));
            } catch (\LogicException) {
            }
            self::assertSame($title, $header['title'] ?? null);
            self::assertSame('Menu', $header['menu'] ?? null);
        }
    }

    #[Test]
    public function sync_leaves_the_target_translation_its_own_rules(): void
    {
        $saved = [];
        $sourceSaved = [];
        $source = $this->page('/acl', ['title' => 'ACL', 'permissions' => ['groups' => ['editors' => 'crud']]], $sourceSaved, ['en' => '/acl', 'fr' => '/acl']);
        $target = $this->page('/acl', ['title' => 'ACL FR', 'permissions' => ['groups' => ['editors' => 'ru']]], $saved, ['en' => '/acl', 'fr' => '/acl']);
        $controller = $this->controller(['/acl' => ['en' => $source, 'fr' => $target]], true);

        $controller->sync($this->request($this->editor(), ['source_lang' => 'en', 'target_lang' => 'fr'], 'acl', 'POST'));

        self::assertSame(['groups' => ['editors' => 'ru']], $saved[0]['permissions']);
        self::assertSame('ACL', $saved[0]['title']);
    }
}

/**
 * PageInterface plus the methods the controller calls on a real page.
 */
abstract class PermissionsHeaderTestPage implements PageInterface
{
    abstract public function name($var = null);

    abstract public function filePath($var = null);

    abstract public function save($reorder = true);

    abstract public function rawMarkdown($var = null);

    abstract public function media($var = null);

    abstract public function translatedLanguages($onlyPublished = false);

    abstract public function untranslatedLanguages($includeUnpublished = false);
}
