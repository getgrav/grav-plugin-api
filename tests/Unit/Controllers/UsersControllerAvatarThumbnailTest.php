<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\UsersController;
use Grav\Plugin\Api\Serializers\UserSerializer;
use Grav\Plugin\Api\Services\ThumbnailService;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * An avatar is served as a thumbnail from the public thumbnail route. When the
 * avatar is removed, or the account it belongs to is deleted, its cached
 * thumbnail goes too, so the route stops answering for an image that is gone.
 */
#[CoversClass(UsersController::class)]
#[CoversClass(ThumbnailService::class)]
class UsersControllerAvatarThumbnailTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD is required to generate thumbnails.');
        }
        $this->tempDir = realpath(sys_get_temp_dir()) . '/grav_api_avatar_thumb_' . uniqid();
        mkdir($this->tempDir . '/cache/api/thumbnails', 0775, true);
        mkdir($this->tempDir . '/accounts/avatars', 0775, true);
        mkdir($this->tempDir . '/data', 0775, true);
    }

    protected function tearDown(): void
    {
        Grav::resetInstance();
        $this->rmrf($this->tempDir);
    }

    #[Test]
    public function removing_an_avatar_removes_its_cached_thumbnail(): void
    {
        $avatar = $this->avatarFile('alice.png');
        $alice = TestHelper::createMockUser('alice', [
            'state' => 'enabled',
            'access' => ['api' => ['access' => true]],
            'avatar' => ['a' => ['name' => 'alice.png', 'path' => $this->relativeToRoot($avatar)]],
        ]);
        $controller = $this->controller([$alice]);
        $thumbnail = $this->cacheThumbnail($avatar);

        $controller->deleteAvatar($this->request($alice, 'alice', 'DELETE', '/avatar'));

        self::assertFileDoesNotExist($avatar);
        self::assertNull($this->thumbnails()->cachedPath($thumbnail));
    }

    #[Test]
    public function deleting_an_account_removes_its_avatar_and_thumbnail(): void
    {
        $manager = TestHelper::createMockUser('manager', [
            'state' => 'enabled',
            'access' => ['api' => ['access' => true, 'users' => ['read' => true, 'write' => true]]],
        ]);
        $avatar = $this->avatarFile('bob.png');
        $bob = TestHelper::createMockUser('bob', [
            'state' => 'enabled',
            'access' => ['api' => ['access' => true]],
            'avatar' => ['a' => ['name' => 'bob.png', 'path' => $this->relativeToRoot($avatar)]],
        ]);
        $controller = $this->controller([$manager, $bob]);
        $thumbnail = $this->cacheThumbnail($avatar);

        $controller->delete($this->request($manager, 'bob', 'DELETE'));

        self::assertFileDoesNotExist($avatar);
        self::assertNull($this->thumbnails()->cachedPath($thumbnail));
    }

    private function avatarFile(string $name): string
    {
        $path = $this->tempDir . '/accounts/avatars/' . $name;
        $image = imagecreatetruecolor(300, 300);
        imagepng($image, $path);

        return $path;
    }

    /** Generate the avatar's thumbnail the way an avatar URL is served. */
    private function cacheThumbnail(string $avatar): string
    {
        $thumbnail = $this->thumbnails()->ensureThumbnail($avatar);
        self::assertNotNull($thumbnail);
        self::assertNotNull($this->thumbnails()->cachedPath($thumbnail));

        return $thumbnail;
    }

    private function thumbnails(): ThumbnailService
    {
        return ThumbnailService::forGrav(Grav::instance(), UserSerializer::AVATAR_THUMB_SIZE);
    }

    /** @param list<UserInterface> $users */
    private function controller(array $users): UsersController
    {
        $config = new Config([
            'plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']],
        ]);

        $base = $this->tempDir;
        $locator = new class ($base) {
            public function __construct(private string $base) {}
            public function findResource(string $uri, bool $absolute = false, bool $first = false): string|false
            {
                foreach (['cache://' => '/cache', 'account://' => '/accounts', 'user://data' => '/data'] as $scheme => $dir) {
                    if (str_starts_with($uri, $scheme)) {
                        $path = rtrim($this->base . $dir . '/' . substr($uri, strlen($scheme)), '/');
                        return file_exists($path) ? $path : false;
                    }
                }
                return false;
            }
        };

        $map = [];
        foreach ($users as $user) {
            $map[$user->username] = $user;
        }
        $accounts = new class ($map) {
            /** @param array<string, UserInterface> $users */
            public function __construct(private array $users) {}
            public function load(string $username): object
            {
                return $this->users[$username] ?? TestHelper::createMockUser($username, [], false);
            }
            public function delete(string $username): bool
            {
                $found = isset($this->users[$username]);
                unset($this->users[$username]);
                return $found;
            }
        };

        TestHelper::createMockGrav([
            'config' => $config,
            'locator' => $locator,
            'accounts' => $accounts,
            'permissions' => new Permissions(),
        ]);

        return new UsersController(Grav::instance(), $config);
    }

    private function request(UserInterface $caller, string $target, string $method, string $suffix = ''): ServerRequestInterface
    {
        return TestHelper::createMockRequest(
            method: $method,
            path: '/api/v1/users/' . $target . $suffix,
            attributes: ['api_user' => $caller, 'route_params' => ['username' => $target]],
        );
    }

    /** The stored form of a path: relative to the Grav root. */
    private function relativeToRoot(string $absolute): string
    {
        $root = realpath(GRAV_ROOT);
        return str_repeat('../', substr_count(trim($root, '/'), '/') + 1) . ltrim($absolute, '/');
    }

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rmrf($path) : unlink($path);
        }
        rmdir($dir);
    }
}
