<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\BlueprintController;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The permission group Flex generates for a short-form collection (`flex.<type>`) is labelled with the collection's
 * title as written. GET /blueprints/users/permissions gives it the title's translation (`FLEX_<TYPE>.TITLE`) in the
 * caller's admin language, as the directory title is everywhere else.
 */
#[CoversClass(BlueprintController::class)]
class BlueprintPermissionsFlexLabelTest extends TestCase
{
    protected function tearDown(): void
    {
        Grav::resetInstance();
    }

    #[Test]
    public function the_generated_flex_group_gets_the_translated_collection_title(): void
    {
        $labels = $this->labels('fr');

        self::assertSame('Livres', $labels['flex.books'], 'the generated group: the title in the admin language');
        self::assertSame('Create', $labels['flex.books.create']);
        self::assertSame('Author management', $labels['flex.authors'], 'a group whose label is not the collection title keeps it');
        self::assertSame('Notes', $labels['flex.notes'], 'a type with no directory keeps its label');
    }

    #[Test]
    public function the_admin_language_decides(): void
    {
        self::assertSame('Books', $this->labels('en')['flex.books']);
    }

    /** @return array<string, string> name => label */
    private function labels(string $adminLanguage): array
    {
        $node = static fn (string $name, string $label, array $children = []) => new class ($name, $label, $children) implements \IteratorAggregate {
            public function __construct(public string $name, public string $label, private array $children) {}
            public function getIterator(): \ArrayIterator { return new \ArrayIterator($this->children); }
        };
        $tree = [
            'flex.books' => $node('flex.books', 'Books', [$node('flex.books.create', 'Create')]),
            'flex.authors' => $node('flex.authors', 'Author management'),
            'flex.notes' => $node('flex.notes', 'Notes'),
        ];
        $permissions = new class ($tree) extends Permissions implements \IteratorAggregate {
            public function __construct(private array $tree) {}
            public function getIterator(): \ArrayIterator { return new \ArrayIterator($this->tree); }
        };
        $directory = static fn (string $title, string $french) => new class ($title, $french) {
            public function __construct(private string $title, private string $french) {}
            public function getBlueprint(): object
            {
                return new class ($this->title) {
                    public function __construct(private string $title) {}
                    public function get(string $name, mixed $default = null): mixed { return $name === 'title' ? $this->title : $default; }
                };
            }
            public function getTranslatedTitle(?array $languages = null): string { return ($languages[0] ?? null) === 'fr' ? $this->french : $this->title; }
        };
        $directories = ['books' => $directory('Books', 'Livres'), 'authors' => $directory('Authors', 'Auteurs')];
        $flex = new class ($directories) {
            public function __construct(private array $directories) {}
            public function getDirectory(string $type): ?object { return $this->directories[$type] ?? null; }
        };
        $caller = TestHelper::createMockUser('admin', [
            'access' => ['api' => ['access' => true, 'super' => true, 'users' => ['read' => true]]],
            'admin_next' => ['preferences' => ['adminLanguage' => $adminLanguage]],
        ]);
        $config = new Config(['plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']]]);
        TestHelper::createMockGrav([
            'config'      => $config,
            'permissions' => $permissions,
            'flex'        => $flex,
            'locator'     => new class {
                public function findResource(string $uri, bool $absolute = true, bool $first = false): string|false { return false; }
                public function findResources(string $uri, bool $absolute = true): array { return []; }
            },
            'accounts'    => TestHelper::createMockAccounts([$caller->username => $caller]),
        ]);
        $controller = new BlueprintController(Grav::instance(), $config);

        $response = $controller->permissionsBlueprint(TestHelper::createMockRequest(
            method: 'GET',
            path: '/api/v1/blueprints/users/permissions',
            attributes: ['api_user' => $caller],
        ));
        $body = json_decode((string) $response->getBody(), true);

        $flat = [];
        $walk = function (array $nodes) use (&$walk, &$flat): void {
            foreach ($nodes as $node) {
                $flat[$node['name']] = $node['label'];
                $walk($node['children'] ?? []);
            }
        };
        $walk($body['data'] ?? $body);

        return $flat;
    }
}
