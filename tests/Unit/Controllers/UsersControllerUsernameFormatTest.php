<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\AbstractApiController;
use Grav\Plugin\Api\Controllers\UsersController;
use Grav\Plugin\Api\Exceptions\ConflictException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * An account is addressed as /users/{username}, so a new username has to come
 * back unchanged from a URL path. A name with trailing whitespace, a tab, a `#`
 * or a `%xx` sequence would address a different account (`admin ` reaching
 * `admin`), so create() refuses it.
 */
#[CoversClass(AbstractApiController::class)]
#[CoversClass(UsersController::class)]
class UsersControllerUsernameFormatTest extends TestCase
{
    protected function tearDown(): void
    {
        Grav::resetInstance();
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
        TestHelper::createMockGrav([
            'config'      => $config,
            'accounts'    => TestHelper::createMockAccounts($users),
            'permissions' => new Permissions(),
        ]);

        return new UsersController(Grav::instance(), $config);
    }

    private function createRequest(UserInterface $caller, string $username): ServerRequestInterface
    {
        $body = ['username' => $username, 'password' => 'Correct-Horse-9!', 'email' => 'new@example.com'];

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

    /** @return array<string, array{string}> */
    public static function ambiguousUsernames(): array
    {
        return [
            'trailing space'       => ['admin '],
            'leading space'        => [' admin'],
            'trailing nbsp'        => ["admin\u{00A0}"],
            'tab inside'           => ["ad\tmin"],
            'carriage return'      => ["admin\r"],
            'null byte'            => ["adm\0in"],
            'fragment'             => ['admin#x'],
            'percent escape'       => ['admi%6E'],
        ];
    }

    #[Test]
    #[DataProvider('ambiguousUsernames')]
    public function create_refuses_a_username_that_does_not_survive_a_url_path(string $username): void
    {
        $manager = $this->manager();
        $controller = $this->controller(['manager' => $manager]);

        $this->expectException(ValidationException::class);
        $controller->create($this->createRequest($manager, $username));
    }

    /** @return array<string, array{string}> */
    public static function ordinaryUsernames(): array
    {
        return [
            'plain'        => ['editor'],
            'dotted'       => ['bill.bailey'],
            'inner space'  => ['jane doe'],
            'email-like'   => ['jane@example.com'],
            'accented'     => ['josé'],
        ];
    }

    /**
     * The usernames already accepted stay accepted. Each one is seeded as an
     * existing account, so passing the format check ends in the duplicate
     * check (409) rather than a 422.
     */
    #[Test]
    #[DataProvider('ordinaryUsernames')]
    public function create_still_accepts_ordinary_usernames(string $username): void
    {
        $manager = $this->manager();
        $existing = TestHelper::createMockUser($username);
        $controller = $this->controller(['manager' => $manager, $username => $existing]);

        $this->expectException(ConflictException::class);
        $controller->create($this->createRequest($manager, $username));
    }
}
