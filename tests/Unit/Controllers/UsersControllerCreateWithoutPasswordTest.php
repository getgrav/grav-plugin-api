<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\UsersController;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A new account can be created without a password. It can't sign in until
 * its owner chooses one from the link "Send Invite" emails.
 */
#[CoversClass(UsersController::class)]
class UsersControllerCreateWithoutPasswordTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/api-create-nopw-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/cache', 0777, true);
    }

    protected function tearDown(): void
    {
        Grav::resetInstance();
        exec('rm -rf ' . escapeshellarg($this->tempDir));
    }

    /** @param array<string, UserInterface> $users */
    private function controller(array $users): UsersController
    {
        $config = new Config([
            'plugins' => ['api' => [
                'route' => '/api',
                'version_prefix' => 'v1',
                'pagination' => ['default_per_page' => 20, 'max_per_page' => 100],
            ], 'login' => ['twofa_enabled' => false]],
        ]);
        $locator = new class ($this->tempDir) {
            public function __construct(private string $base) {}

            public function findResource(string $uri, bool $absolute = false, bool $createDir = false): ?string
            {
                return str_starts_with($uri, 'cache://') ? $this->base . '/cache' : $this->base;
            }
        };
        TestHelper::createMockGrav([
            'config'      => $config,
            'locator'     => $locator,
            'accounts'    => TestHelper::createMockAccounts($users),
            'permissions' => new Permissions(),
        ]);

        return new UsersController(Grav::instance(), $config);
    }

    /** @param array<string, mixed> $body */
    private function createRequest(UserInterface $caller, array $body): ServerRequestInterface
    {
        return TestHelper::createMockRequest(
            method: 'POST',
            path: '/api/v1/users',
            headers: ['Content-Type' => 'application/json'],
            body: json_encode($body),
            attributes: ['api_user' => $caller, 'json_body' => $body],
        );
    }

    private function manager(): UserInterface
    {
        return TestHelper::createMockUser('manager', [
            'access' => ['api' => ['access' => true, 'users' => ['read' => true, 'write' => true]]],
        ]);
    }

    #[Test]
    public function an_account_can_be_created_without_a_password(): void
    {
        foreach ([[], ['password' => '']] as $extra) {
            $manager = $this->manager();
            $newcomer = TestHelper::createMockUser('newcomer', [], false);
            $controller = $this->controller(['manager' => $manager, 'newcomer' => $newcomer]);

            $response = $controller->create($this->createRequest($manager, ['username' => 'newcomer', 'email' => 'newcomer@example.com'] + $extra));

            self::assertSame(201, $response->getStatusCode());
            self::assertNull($newcomer->get('hashed_password'));
            $data = json_decode((string) $response->getBody(), true)['data'];
            self::assertFalse($data['has_password']);
        }
    }

    #[Test]
    public function a_password_given_on_create_is_still_checked_and_stored(): void
    {
        $manager = $this->manager();
        $newcomer = TestHelper::createMockUser('newcomer', [], false);
        $controller = $this->controller(['manager' => $manager, 'newcomer' => $newcomer]);

        $response = $controller->create($this->createRequest($manager, [
            'username' => 'newcomer', 'email' => 'newcomer@example.com', 'password' => 'Correct-Horse-9!',
        ]));

        self::assertSame(201, $response->getStatusCode());
        self::assertTrue(password_verify('Correct-Horse-9!', (string) $newcomer->get('hashed_password')));
        self::assertTrue(json_decode((string) $response->getBody(), true)['data']['has_password']);

        foreach (['short', ['an', 'array']] as $bad) {
            $other = TestHelper::createMockUser('other', [], false);
            $controller = $this->controller(['manager' => $manager, 'other' => $other]);
            try {
                $controller->create($this->createRequest($manager, ['username' => 'other', 'email' => 'other@example.com', 'password' => $bad]));
                self::fail('Expected the password to be refused.');
            } catch (ValidationException $e) {
                self::assertSame(422, $e->getStatusCode());
            }
        }
    }
}
