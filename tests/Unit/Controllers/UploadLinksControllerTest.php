<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Page\Pages;
use Grav\Framework\Acl\Permissions;
use Grav\Plugin\Api\Controllers\UploadLinksController;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use Grav\Plugin\Api\Uploads\UploadLinkStore;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * An upload link takes a fixed number of files. Every file that ends up in
 * the page folder counts against it, including the ones stored before a later
 * file in the same request is refused.
 */
#[CoversClass(UploadLinksController::class)]
class UploadLinksControllerTest extends TestCase
{
    private string $dir;
    private string $pageDir;
    private string $token;
    private UploadLinksController $controller;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/grav_api_upload_link_ctrl_' . bin2hex(random_bytes(6));
        $this->pageDir = $this->dir . '/pages/01.photos';
        mkdir($this->pageDir, 0775, true);

        $locator = new class ($this->dir) {
            public function __construct(private string $dir) {}
            public function findResource(string $uri, bool $absolute = true, bool $first = false): string
            {
                return $this->dir . '/' . preg_replace('~^[a-z-]+://~', '', $uri);
            }
        };

        $page = $this->createMock(PageInterface::class);
        $page->method('path')->willReturn($this->pageDir);
        $page->method('rawRoute')->willReturn('/photos');
        $page->method('route')->willReturn('/photos');
        $page->method('header')->willReturn((object) ['title' => 'Photos']);
        $pages = $this->createMock(Pages::class);
        $pages->method('find')->willReturnCallback(
            static fn (string $route): ?PageInterface => $route === '/photos' ? $page : null
        );

        $user = TestHelper::createMockUser('editor', [
            'username' => 'editor',
            'access' => ['api' => ['access' => true, 'super' => true]],
        ]);
        $config = new Config([
            'plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']],
            'security' => ['uploads_dangerous_extensions' => ['php', 'phtml', 'js', 'exe']],
        ]);
        $grav = TestHelper::createMockGrav([
            'config' => $config,
            'locator' => $locator,
            'pages' => $pages,
            'permissions' => new Permissions(),
            'accounts' => TestHelper::createMockAccounts(['editor' => $user]),
            'events' => new EventDispatcher(),
            'debugger' => new class {
                public function enabled(): bool { return false; }
            },
            'admin' => new \stdClass(),
        ]);

        $this->token = UploadLinkStore::generateToken();
        (new UploadLinkStore())->add($this->token, [
            'user' => 'editor', 'route' => 'photos', 'scopes' => [], 'key_id' => null,
            'created' => time() - 10, 'expires' => time() + 900,
            'max_files' => 2, 'files' => [], 'pending' => 0,
        ]);

        $this->controller = new UploadLinksController($grav, $config);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->dir);
        Grav::resetInstance();
    }

    #[Test]
    public function a_file_stored_before_a_refused_one_counts_against_the_link(): void
    {
        $this->post(['a.jpg', 'bad.php.jpg'], ValidationException::class);

        self::assertFileExists($this->pageDir . '/a.jpg');
        $record = (new UploadLinkStore())->get($this->token);
        self::assertSame(['a.jpg'], $record['files']);
        self::assertSame(0, $record['pending']);
        self::assertSame(1, UploadLinkStore::remaining($record));
    }

    #[Test]
    public function the_page_never_gets_more_files_than_the_link_takes(): void
    {
        foreach (['a.jpg', 'b.jpg', 'c.jpg'] as $name) {
            $this->post([$name, 'bad.php.jpg'], ApiException::class);
        }
        foreach (['d.jpg', 'e.jpg'] as $name) {
            $this->post([$name], ApiException::class, false);
        }

        $stored = array_values(array_diff(scandir($this->pageDir), ['.', '..']));
        self::assertCount(2, $stored, 'Stored: ' . implode(', ', $stored));
        self::assertSame(0, UploadLinkStore::remaining((array) (new UploadLinkStore())->get($this->token)));
    }

    /**
     * POST the named files to the link in one request.
     *
     * @param string[] $names
     * @param class-string<\Throwable> $expect the refusal to accept
     */
    private function post(array $names, string $expect, bool $required = true): void
    {

        $request = (new ServerRequest('POST', '/api/v1/upload-links/' . $this->token))
            ->withAttribute('route_params', ['token' => $this->token])
            ->withUploadedFiles(['file' => array_map(fn (string $n) => $this->file($n), $names)]);

        try {
            $this->controller->upload($request);
        } catch (\Throwable $e) {
            if (!$e instanceof $expect) {
                throw $e;
            }
            return;
        }
        if ($required) {
            self::fail('Expected ' . $expect . ' for ' . implode(', ', $names));
        }
    }

    private function file(string $name): UploadedFileInterface
    {
        return new class ($name) implements UploadedFileInterface {
            public function __construct(private string $name) {}
            public function getError(): int { return UPLOAD_ERR_OK; }
            public function getSize(): ?int { return 4; }
            public function getClientFilename(): ?string { return $this->name; }
            public function getClientMediaType(): ?string { return 'image/jpeg'; }
            public function getStream(): StreamInterface { throw new \LogicException('Unused.'); }
            public function moveTo(string $path): void { file_put_contents($path, "\xFF\xD8\xFF\xE0"); }
        };
    }

    private function rmrf(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                $this->rmrf($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
}
