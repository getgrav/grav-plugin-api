<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Flex\Types\UserGroups\UserGroupObject;
use Grav\Common\Grav;
use Grav\Common\Yaml;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexRestrictException;
use Grav\Common\User\Interfaces\UserGroupInterface;
use Grav\Plugin\Api\Controllers\GroupsController;
use Grav\Plugin\Api\Exceptions\ConflictException;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * show() read groups through Flex (the base user/config/groups.yaml) while
 * update()/delete() checked the merged `groups` config, so a group show()
 * found could 404 on update/delete, and an env-overlay-only group could be
 * baked into the base file on the next save. Every path now reads the base
 * file, the same one Flex stores to and saveGroupRow() writes.
 *
 * Writes take the lock core's SimpleStorage takes for the same file and read
 * the file again under it, so a group saved meanwhile is not undone.
 */
#[CoversClass(GroupsController::class)]
class GroupsControllerStorageTest extends TestCase
{
    private ?string $tmp = null;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/grav-groups-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/user/config', 0777, true);
        file_put_contents(
            $this->tmp . '/user/config/groups.yaml',
            Yaml::dump(['editors' => ['groupname' => 'editors', 'enabled' => true, 'access' => []]]),
        );
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            @unlink($this->tmp . '/user/config/groups.yaml');
            rmdir($this->tmp . '/user/config');
            rmdir($this->tmp . '/user');
            rmdir($this->tmp);
        }
        Grav::resetInstance();
    }

    #[Test]
    public function group_in_the_base_file_but_not_in_config_can_be_deleted(): void
    {
        // Config knows nothing about `editors` (a stale or overlay-built config); the
        // base file, which Flex and show() read, does.
        $controller = $this->controller(['groups' => []]);

        $response = $controller->delete($this->request('DELETE', 'editors'));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], Yaml::parse((string) file_get_contents($this->tmp . '/user/config/groups.yaml')));
    }

    #[Test]
    public function overlay_only_group_is_not_baked_into_the_base_file(): void
    {
        // `overlay` exists only in merged config (an env overlay). Deleting it
        // through the base file is a 404, and the base file is left alone.
        $controller = $this->controller(['groups' => [
            'editors' => ['groupname' => 'editors'],
            'overlay' => ['groupname' => 'overlay'],
        ]]);

        try {
            $controller->delete($this->request('DELETE', 'overlay'));
            self::fail('Expected NotFoundException');
        } catch (NotFoundException) {
            $base = Yaml::parse((string) file_get_contents($this->tmp . '/user/config/groups.yaml'));
            self::assertSame(['editors'], array_keys($base));
        }
    }

    #[Test]
    public function show_reads_the_same_base_file_without_flex(): void
    {
        $controller = $this->controller(['groups' => []]);

        $response = $controller->show($this->request('GET', 'editors'));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function the_etag_from_show_is_accepted_by_update(): void
    {
        // getgrav/grav#4494: a group from an older site, with no `groupname` in its
        // row, had another ETag through Flex than the one update() worked out.
        file_put_contents($this->tmp . '/user/config/groups.yaml', Yaml::dump([
            'editors' => ['readableName' => 'Editors', 'access' => ['site' => ['login' => '1']]],
        ]));
        $group = $this->createStub(UserGroupObject::class);
        $group->method('getProperty')->willReturnCallback(static fn (string $name, mixed $default = null): mixed => [
            'readableName' => 'Editors', 'access' => ['site' => ['login' => true]],
        ][$name] ?? $default);
        $directory = $this->createStub(FlexDirectory::class);
        $directory->method('isEnabled')->willReturn(true);
        $directory->method('getObject')->willReturn($group);
        $controller = $this->controller(['groups' => []]);
        Grav::instance()['flex_objects'] = new class ($directory) {
            public function __construct(private readonly FlexDirectory $directory) {}

            public function getDirectory(string $type): FlexDirectory
            {
                return $this->directory;
            }
        };

        $etag = $controller->show($this->request('GET', 'editors'))->getHeaderLine('ETag');
        $response = $controller->update(TestHelper::createMockRequest('PATCH', '/groups/editors', ['If-Match' => $etag], attributes: [
            'api_user' => TestHelper::createMockUser('root', ['access' => ['api' => ['super' => true]]]),
            'route_params' => ['name' => 'editors'],
            'json_body' => ['description' => 'New'],
        ]));

        self::assertSame(200, $response->getStatusCode());
        $stored = Yaml::parse((string) file_get_contents($this->tmp . '/user/config/groups.yaml'));
        self::assertSame('New', $stored['editors']['description']);
    }

    #[Test]
    public function a_write_keeps_a_group_saved_since_the_request_read_the_file(): void
    {
        $controller = $this->controller(['groups' => []]);
        $file = $this->tmp . '/user/config/groups.yaml';

        // Another save (Flex or a second request) adds `authors` after this
        // request read the file, then this request writes `writers`.
        file_put_contents($file, Yaml::dump([
            'editors' => ['groupname' => 'editors', 'enabled' => true, 'access' => []],
            'authors' => ['groupname' => 'authors', 'enabled' => false, 'access' => []],
        ]));
        $this->saveRow($controller, 'writers', ['groupname' => 'writers', 'access' => []]);

        $stored = Yaml::parse((string) file_get_contents($file));
        self::assertSame(['editors', 'authors', 'writers'], array_keys($stored));
        self::assertFalse($stored['authors']['enabled']);
    }

    #[Test]
    public function create_refuses_a_group_that_appeared_meanwhile(): void
    {
        $controller = $this->controller(['groups' => []]);

        $this->expectException(ConflictException::class);
        $this->saveRow($controller, 'editors', ['groupname' => 'editors', 'access' => ['admin' => ['super' => true]]], true);
    }

    #[Test]
    public function the_write_takes_the_lock_file_core_takes_for_groups_yaml(): void
    {
        $controller = $this->controller(['groups' => []]);
        $file = $this->tmp . '/user/config/groups.yaml';
        // Core: SimpleStorage::lockFile($file->filename()).
        $lock = CACHE_DIR . 'compiled/files/' . md5($file) . '.lock';
        @unlink($lock);

        $controller->delete($this->request('DELETE', 'editors'));

        self::assertFileExists($lock);
        @unlink($lock);
    }

    #[Test]
    public function a_delete_goes_through_flex_so_the_group_leaves_its_members(): void
    {
        $file = $this->tmp . '/user/config/groups.yaml';
        // As core: the Flex delete runs the plan (members lose the group), then storage removes the row.
        $group = $this->flexGroup(static function () use ($file): void {
            file_put_contents($file, Yaml::dump(['writers' => ['groupname' => 'writers']]));
        });
        $controller = $this->controller(['groups' => ['editors' => ['groupname' => 'editors']]], $group);

        $response = $controller->delete($this->request('DELETE', 'editors'));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(1, $group->deletes);
        $config = (new \ReflectionProperty($controller, 'config'))->getValue($controller);
        self::assertSame(['writers'], array_keys($config->get('groups')));
    }

    #[Test]
    public function a_flex_delete_blocked_by_a_relation_leaves_the_file_alone(): void
    {
        $file = $this->tmp . '/user/config/groups.yaml';
        $before = (string) file_get_contents($file);
        $group = $this->flexGroup(static function (): void {
            throw new FlexRestrictException("Editors can't be deleted while other items point to it.");
        });
        $controller = $this->controller(['groups' => []], $group);

        try {
            $controller->delete($this->request('DELETE', 'editors'));
            self::fail('Expected FlexRestrictException');
        } catch (FlexRestrictException) {
            self::assertSame($before, (string) file_get_contents($file));
        }
    }

    #[Test]
    public function a_group_delete_that_writes_to_other_directories_needs_a_full_super_admin(): void
    {
        $file = $this->tmp . '/user/config/groups.yaml';
        $before = (string) file_get_contents($file);
        $group = $this->flexGroup(static function (): void {});

        // admin.super passes the groups gate, but the plan also clears a site relation in `projects`.
        $controller = $this->controller(['groups' => []], $group, ['projects']);
        try {
            $controller->delete($this->request('DELETE', 'editors', ['admin' => ['super' => true], 'api' => ['access' => true]]));
            self::fail('Expected a 403');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('projects', $e->getMessage());
        }
        self::assertSame(0, $group->deletes);
        self::assertSame($before, (string) file_get_contents($file));

        // A full super admin, but through a key scoped to admin.super only (enough for groups): still not.
        $controller = $this->controller(['groups' => []], $group, ['projects']);
        $this->expectForbidden(fn () => $controller->delete($this->request('DELETE', 'editors', scopes: ['admin.super'])));
        self::assertSame(0, $group->deletes);
        $controller = $this->controller(['groups' => []], $group, []);
        self::assertSame(204, $controller->delete($this->request('DELETE', 'editors', scopes: ['admin.super']))->getStatusCode());
        $group->deletes = 0;

        // A full super admin may.
        $controller = $this->controller(['groups' => []], $group, ['projects']);
        self::assertSame(204, $controller->delete($this->request('DELETE', 'editors'))->getStatusCode());
        self::assertSame(1, $group->deletes);

        // A plan that only takes the group off its members runs for admin.super as before.
        $controller = $this->controller(['groups' => []], $group, []);
        self::assertSame(204, $controller->delete($this->request('DELETE', 'editors', ['admin' => ['super' => true], 'api' => ['access' => true]]))->getStatusCode());
        self::assertSame(2, $group->deletes);
    }

    private function expectForbidden(callable $call): void
    {
        try {
            $call();
            self::fail('Expected a 403');
        } catch (ForbiddenException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    /**
     * A Flex group object: authorize() and a delete() that runs $onDelete.
     */
    private function flexGroup(\Closure $onDelete): UserGroupInterface
    {
        return new class ($onDelete) implements UserGroupInterface {
            public int $deletes = 0;

            public function __construct(private readonly \Closure $onDelete) {}

            public function authorize(string $action, ?string $scope = null): ?bool
            {
                return null;
            }

            public function delete(): static
            {
                $this->deletes++;
                ($this->onDelete)();

                return $this;
            }
        };
    }

    private function saveRow(GroupsController $controller, string $name, ?array $entry, bool $create = false): void
    {
        $method = new \ReflectionMethod($controller, 'saveGroupRow');
        $method->invoke($controller, $name, $entry, $create);
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string>|null $touches Directories besides the accounts the group's delete plan writes to.
     */
    private function controller(array $config, ?UserGroupInterface $flexGroup = null, ?array $touches = null): GroupsController
    {
        Grav::resetInstance();
        $grav = Grav::instance();
        $root = $this->tmp;
        $grav['locator'] = new class ($root) {
            public function __construct(private readonly string $root) {}

            public function findResource(string $uri, bool $absolute = true, bool $first = false): string|false
            {
                return match ($uri) {
                    'user://config' => $this->root . '/user/config',
                    'user://config/groups.yaml' => is_file($this->root . '/user/config/groups.yaml') ? $this->root . '/user/config/groups.yaml' : false,
                    default => false,
                };
            }
        };
        $grav['cache'] = new class {
            public function clearCache(string $remove = 'standard'): array
            {
                return [];
            }
        };

        if ($flexGroup !== null) {
            $grav['flex'] = new class ($flexGroup) {
                public function __construct(private readonly UserGroupInterface $group) {}

                public function getObject(string $key, ?string $type = null): ?UserGroupInterface
                {
                    return $type === 'user-groups' && $key === 'editors' ? $this->group : null;
                }
            };
        }

        if ($touches !== null) {
            return new class ($grav, new Config($config), $touches) extends GroupsController {
                /** @param list<string> $touches */
                public function __construct(Grav $grav, Config $config, private readonly array $touches)
                {
                    parent::__construct($grav, $config);
                }

                protected function groupDeleteTouches(object $group): array
                {
                    return $this->touches;
                }
            };
        }

        return new GroupsController($grav, new Config($config));
    }

    /**
     * @param array<string, mixed> $access
     * @param list<string>|null $scopes
     */
    private function request(string $method, string $name, array $access = ['api' => ['super' => true]], ?array $scopes = null): \Psr\Http\Message\ServerRequestInterface
    {
        $attributes = [
            'api_user' => TestHelper::createMockUser('root', ['access' => $access]),
            'route_params' => ['name' => $name],
        ];
        if ($scopes !== null) {
            $attributes['api_key_scopes'] = $scopes;
        }

        return TestHelper::createMockRequest($method, '/groups/' . $name, attributes: $attributes);
    }
}
