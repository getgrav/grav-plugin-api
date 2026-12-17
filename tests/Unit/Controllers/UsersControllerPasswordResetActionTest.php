<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\UsersController;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The "Send Password Reset" user action emails an account the same reset
 * link it would get from "Forgot password". "Send Invite" emails an account
 * created without a password a link to choose one.
 */
#[CoversClass(UsersController::class)]
class UsersControllerPasswordResetActionTest extends TestCase
{
    private object $mailer;
    private object $login;

    protected function setUp(): void
    {
        $this->mailer = new class {
            /** @var list<array{params: array<string, mixed>, context: array<string, mixed>}> */
            public array $sent = [];

            public function buildMessage(array $params, array $context): array
            {
                return ['params' => $params, 'context' => $context];
            }

            public function send(array $message): void
            {
                $this->sent[] = $message;
            }
        };
    }

    private function fakeLogin(bool $limited = false): object
    {
        return new class ($limited) {
            public int $registered = 0;

            public function __construct(private readonly bool $limited) {}

            public function getRoute(string $name): ?string
            {
                return $name === 'reset' ? '/reset_password' : null;
            }

            public function getRateLimiter(string $context): object
            {
                return new class ($this->limited, $this) {
                    public function __construct(private readonly bool $limited, private readonly object $login) {}

                    public function registerRateLimitedAction(string $key): void
                    {
                        $this->login->registered++;
                    }

                    public function isRateLimited(string $key): bool
                    {
                        return $this->limited;
                    }

                    public function getInterval(): int
                    {
                        return 60;
                    }
                };
            }
        };
    }

    /** @param array<string, object> $users */
    private function buildController(array $users, bool $mailConfigured = true, bool $limited = false): UsersController
    {
        $config = new Config([
            'plugins' => [
                'api' => ['route' => '/api', 'version_prefix' => 'v1'],
                'email' => ['from' => $mailConfigured ? 'site@example.test' : ''],
                'login' => ['site_host' => 'https://example.test'],
            ],
            'site' => ['title' => 'Example'],
        ]);

        $uri = new class {
            public function rootUrl(bool $absolute = false): string
            {
                return $absolute ? 'https://example.test' : '';
            }

            public function host(): string
            {
                return 'example.test';
            }
        };

        $language = new class {
            public function translate(mixed $key): string
            {
                return is_array($key) ? vsprintf((string) array_shift($key) . ' %s', $key) : (string) $key;
            }
        };

        $log = new class {
            /** @var list<string> */
            public array $errors = [];

            public function error(string $message): void
            {
                $this->errors[] = $message;
            }

            public function warning(string $message): void {}
        };

        $this->login = $this->fakeLogin($limited);

        TestHelper::createMockGrav([
            'config'      => $config,
            'accounts'    => TestHelper::createMockAccounts($users),
            'permissions' => new Permissions(),
            'Email'       => $this->mailer,
            'login'       => $this->login,
            'uri'         => $uri,
            'language'    => $language,
            'log'         => $log,
        ]);

        return new UsersController(\Grav\Common\Grav::instance(), $config);
    }

    private function sendReset(UsersController $controller, UserInterface $caller, string $target): ResponseInterface
    {
        $body = ['id' => 'api-password-reset', 'admin_base_url' => 'https://example.test/admin'];

        return $controller->rowAction(TestHelper::createMockRequest(
            method: 'POST',
            path: '/api/v1/users/' . $target . '/row-action',
            headers: ['Content-Type' => 'application/json'],
            body: json_encode($body),
            attributes: [
                'api_user'     => $caller,
                'json_body'    => $body,
                'route_params' => ['username' => $target],
            ],
        ));
    }

    private function listRequest(UserInterface $caller): ServerRequestInterface
    {
        return TestHelper::createMockRequest(
            method: 'GET',
            path: '/api/v1/users/row-actions',
            attributes: ['api_user' => $caller],
        );
    }

    /** @return array<string, mixed> */
    private function decode(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true);

        return $body['data'] ?? $body;
    }

    private function manager(): UserInterface
    {
        return TestHelper::createMockUser('manager', [
            'access' => ['api' => ['access' => true, 'users' => ['read' => true, 'write' => true]]],
            'email'  => 'manager@example.com',
        ]);
    }

    private function reader(): UserInterface
    {
        return TestHelper::createMockUser('reader', [
            'access' => ['api' => ['access' => true, 'users' => ['read' => true]]],
            'email'  => 'reader@example.com',
        ]);
    }

    private function editor(string $email = 'editor@example.com'): UserInterface
    {
        return TestHelper::createMockUser('editor', [
            'access'          => ['api' => ['access' => true]],
            'email'           => $email,
            'hashed_password' => password_hash('Existing-password-1!', PASSWORD_DEFAULT),
        ]);
    }

    /** An account created without a password. */
    private function newcomer(array $access = ['api' => ['access' => true]]): UserInterface
    {
        return TestHelper::createMockUser('newcomer', [
            'access' => $access,
            'email'  => 'newcomer@example.com',
        ]);
    }

    private function sendAction(UsersController $controller, UserInterface $caller, string $target, string $id): ResponseInterface
    {
        $body = ['id' => $id, 'admin_base_url' => 'https://example.test/admin'];

        return $controller->rowAction(TestHelper::createMockRequest(
            method: 'POST',
            path: '/api/v1/users/' . $target . '/row-action',
            headers: ['Content-Type' => 'application/json'],
            body: json_encode($body),
            attributes: [
                'api_user'     => $caller,
                'json_body'    => $body,
                'route_params' => ['username' => $target],
            ],
        ));
    }

    /** @return list<string> */
    private function actionIds(UsersController $controller, UserInterface $caller): array
    {
        return array_column($this->decode($controller->rowActions($this->listRequest($caller)))['actions'], 'id');
    }

    #[Test]
    public function the_action_is_listed_for_a_user_manager_when_email_is_set_up(): void
    {
        $manager = $this->manager();
        $controller = $this->buildController(['manager' => $manager]);

        self::assertContains('api-password-reset', $this->actionIds($controller, $manager));
        self::assertContains('api-invite', $this->actionIds($controller, $manager));

        $when = array_column($this->decode($controller->rowActions($this->listRequest($manager)))['actions'], 'when', 'id');
        self::assertSame('has_password', $when['api-password-reset']);
        self::assertSame('no_password', $when['api-invite']);
    }

    #[Test]
    public function the_action_is_not_listed_without_email_or_write_access(): void
    {
        $manager = $this->manager();
        self::assertNotContains('api-password-reset', $this->actionIds($this->buildController(['manager' => $manager], false), $manager));

        $reader = $this->reader();
        self::assertNotContains('api-password-reset', $this->actionIds($this->buildController(['reader' => $reader]), $reader));
        self::assertNotContains('api-invite', $this->actionIds($this->buildController(['reader' => $reader]), $reader));
    }

    #[Test]
    public function an_account_without_a_password_gets_an_invite_to_admin2(): void
    {
        $manager = $this->manager();
        $newcomer = $this->newcomer();
        $controller = $this->buildController(['manager' => $manager, 'newcomer' => $newcomer]);

        $before = time();
        $result = $this->decode($this->sendAction($controller, $manager, 'newcomer', 'api-invite'));

        self::assertSame('success', $result['status']);
        self::assertStringStartsWith('PLUGIN_API.SEND_INVITE_SENT', $result['message']);
        self::assertCount(1, $this->mailer->sent);
        $sent = $this->mailer->sent[0];
        self::assertSame('emails/api/choose-password.html.twig', $sent['params']['body'][0]['template']);
        self::assertSame('newcomer@example.com', $sent['params']['to']);
        self::assertSame(7, $sent['context']['days']);

        [$token, $expire] = explode('::', (string) $newcomer->get('reset'));
        self::assertSame('https://example.test/admin/reset?user=newcomer&token=' . $token . '&invite=1', $sent['context']['invite_link']);
        self::assertGreaterThanOrEqual($before + 604800, (int) $expire);
        self::assertSame(1, $this->login->registered);
    }

    #[Test]
    public function either_button_sends_the_email_that_fits_the_account(): void
    {
        $manager = $this->manager();
        $newcomer = $this->newcomer();
        $editor = $this->editor();
        $controller = $this->buildController(['manager' => $manager, 'newcomer' => $newcomer, 'editor' => $editor]);

        $this->sendAction($controller, $manager, 'newcomer', 'api-password-reset');
        $this->sendAction($controller, $manager, 'editor', 'api-invite');

        self::assertSame('emails/api/choose-password.html.twig', $this->mailer->sent[0]['params']['body'][0]['template']);
        self::assertSame('emails/api/reset-password.html.twig', $this->mailer->sent[1]['params']['body'][0]['template']);
    }

    #[Test]
    public function a_site_only_account_is_invited_to_the_site_reset_page(): void
    {
        $manager = $this->manager();
        $member = $this->newcomer(['site' => ['login' => true]]);
        $controller = $this->buildController(['manager' => $manager, 'newcomer' => $member]);

        $result = $this->decode($this->sendAction($controller, $manager, 'newcomer', 'api-invite'));

        self::assertSame('success', $result['status']);
        [$token] = explode('::', (string) $member->get('reset'));
        self::assertSame(
            'https://example.test/reset_password/task:login.reset/token:' . $token . '/user:newcomer',
            $this->mailer->sent[0]['context']['invite_link'],
        );
    }

    #[Test]
    public function an_admin_account_gets_an_admin2_reset_link(): void
    {
        $manager = $this->manager();
        $editor = $this->editor();
        $controller = $this->buildController(['manager' => $manager, 'editor' => $editor]);

        $result = $this->decode($this->sendReset($controller, $manager, 'editor'));

        self::assertSame('success', $result['status']);
        self::assertStringContainsString('editor@example.com', $result['message']);
        self::assertCount(1, $this->mailer->sent);
        self::assertSame('editor@example.com', $this->mailer->sent[0]['params']['to']);

        [$token] = explode('::', (string) $editor->get('reset'));
        self::assertSame(
            'https://example.test/admin/reset?user=editor&token=' . $token,
            $this->mailer->sent[0]['context']['reset_link'],
        );
        self::assertSame(1, $this->login->registered);
    }

    #[Test]
    public function without_an_admin_url_the_link_uses_the_site_and_admin2_route_not_the_referer(): void
    {
        $manager = $this->manager();
        $editor = $this->editor();
        $controller = $this->buildController(['manager' => $manager, 'editor' => $editor]);

        $body = ['id' => 'api-password-reset'];
        $controller->rowAction(TestHelper::createMockRequest(
            method: 'POST',
            path: '/api/v1/users/editor/row-action',
            headers: ['Content-Type' => 'application/json', 'Referer' => 'https://example.test/admin/users/editor'],
            body: json_encode($body),
            attributes: [
                'api_user'     => $manager,
                'json_body'    => $body,
                'route_params' => ['username' => 'editor'],
            ],
        ));

        self::assertStringStartsWith(
            'https://example.test/admin/reset?user=editor&token=',
            $this->mailer->sent[0]['context']['reset_link'],
        );
    }

    #[Test]
    public function an_account_without_an_email_address_is_refused(): void
    {
        $manager = $this->manager();
        $editor = $this->editor('');
        $controller = $this->buildController(['manager' => $manager, 'editor' => $editor]);

        $result = $this->decode($this->sendReset($controller, $manager, 'editor'));

        self::assertSame('error', $result['status']);
        self::assertNull($editor->get('reset'));
        self::assertSame([], $this->mailer->sent);
    }

    #[Test]
    public function the_reset_rate_limit_applies(): void
    {
        $manager = $this->manager();
        $editor = $this->editor();
        $controller = $this->buildController(['manager' => $manager, 'editor' => $editor], true, true);

        $result = $this->decode($this->sendReset($controller, $manager, 'editor'));

        self::assertSame('error', $result['status']);
        self::assertNull($editor->get('reset'));
        self::assertSame([], $this->mailer->sent);
    }

    #[Test]
    public function a_user_manager_cannot_reset_a_super_admin(): void
    {
        $manager = $this->manager();
        $owner = TestHelper::createMockUser('owner', [
            'access' => ['admin' => ['super' => true]],
            'email'  => 'owner@example.com',
        ]);
        $controller = $this->buildController(['manager' => $manager, 'owner' => $owner]);

        $this->expectException(ForbiddenException::class);
        try {
            $this->sendReset($controller, $manager, 'owner');
        } finally {
            self::assertNull($owner->get('reset'));
            self::assertSame([], $this->mailer->sent);
        }
    }
}
