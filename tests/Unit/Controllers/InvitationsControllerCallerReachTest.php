<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\InvitationsController;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Invitations\InviteStore;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An invite's token alone accepts it with the access it was issued with. So a
 * non-super user manager must not list, resend or revoke an invite that grants
 * more than create() would let it grant: a super admin's invite carrying
 * api.super, an invite with groups, or one granting a permission the manager
 * does not hold.
 */
#[CoversClass(InvitationsController::class)]
class InvitationsControllerCallerReachTest extends TestCase
{
    private string $dataDir;

    protected function setUp(): void
    {
        $this->dataDir = sys_get_temp_dir() . '/grav_api_invites_reach_' . uniqid();
        @mkdir($this->dataDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->dataDir);
        Grav::resetInstance();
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

    private function controller(): InvitationsController
    {
        $config = new Config(['plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']]]);
        TestHelper::createMockGrav([
            'config'      => $config,
            'permissions' => new Permissions(),
            'locator'     => new class ($this->dataDir) {
                public function __construct(private string $dir) {}
                public function findResource(string $uri, bool $absolute = true, bool $first = false): string
                {
                    return $this->dir . '/' . preg_replace('~^[a-z-]+://~', '', $uri);
                }
            },
        ]);

        $store = new InviteStore();
        $invite = static fn (string $token, array $access, array $groups = []) => [
            'token' => $token, 'email' => "{$token}@example.test", 'access' => $access,
            'groups' => $groups, 'created' => time(), 'expires' => time() + 3600,
        ];
        $store->add($invite('super', ['site' => ['login' => true], 'api' => ['super' => true]]));
        $store->add($invite('dotsuper', ['api.super' => true]));
        $store->add($invite('grouped', ['site' => ['login' => true]], ['administrators']));
        $store->add($invite('config', ['api' => ['access' => true, 'config' => ['write' => true]]]));
        $store->add($invite('within', ['site' => ['login' => true], 'api' => ['access' => true, 'users' => ['read' => true]]]));

        return new InvitationsController(Grav::instance(), $config);
    }

    private function manager(): UserInterface
    {
        return TestHelper::createMockUser('manager', [
            'access' => [
                'api' => ['access' => true, 'users' => ['read' => true, 'write' => true]],
                'site' => ['login' => true],
            ],
        ]);
    }

    private function request(UserInterface $caller, string $method = 'GET', ?string $token = null): \Psr\Http\Message\ServerRequestInterface
    {
        return TestHelper::createMockRequest(
            method: $method,
            path: '/api/v1/invitations' . ($token !== null ? '/' . $token : ''),
            attributes: ['api_user' => $caller, 'json_body' => [], 'route_params' => $token !== null ? ['token' => $token] : []],
        );
    }

    /** @return string[] */
    private function listedTokens(InvitationsController $controller, UserInterface $caller): array
    {
        $body = json_decode((string) $controller->index($this->request($caller))->getBody(), true);
        $tokens = array_column($body['data']['invitations'] ?? [], 'token');
        sort($tokens);

        return $tokens;
    }

    #[Test]
    public function a_manager_only_lists_invites_it_could_have_issued(): void
    {
        $controller = $this->controller();

        $this->assertSame(['within'], $this->listedTokens($controller, $this->manager()));
    }

    #[Test]
    public function a_super_admin_still_lists_every_invite(): void
    {
        $controller = $this->controller();
        $super = TestHelper::createMockUser('admin', ['access' => ['api' => ['super' => true]]]);

        $this->assertSame(['config', 'dotsuper', 'grouped', 'super', 'within'], $this->listedTokens($controller, $super));
    }

    #[Test]
    public function a_manager_cannot_revoke_or_resend_an_invite_beyond_its_reach(): void
    {
        $controller = $this->controller();
        $manager = $this->manager();

        foreach (['super', 'grouped', 'config'] as $token) {
            try {
                $controller->delete($this->request($manager, 'DELETE', $token));
                $this->fail("Revoking '{$token}' must be refused.");
            } catch (NotFoundException) {
            }
            try {
                $controller->resend($this->request($manager, 'POST', $token));
                $this->fail("Resending '{$token}' must be refused.");
            } catch (NotFoundException) {
            }
            $this->assertNotNull((new InviteStore())->get($token), "'{$token}' must still be pending.");
        }

        // Its own reach is unchanged: an invite it could have issued is revoked.
        $this->assertSame(204, $controller->delete($this->request($manager, 'DELETE', 'within'))->getStatusCode());
        $this->assertNull((new InviteStore())->get('within'));
    }
}
