<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Uploads;

use Grav\Common\Yaml;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use Grav\Plugin\Api\Uploads\UploadLinkStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An upload link's token is its only credential on a public route, so the
 * store must never keep it in a usable form, and its file count must hold
 * when uploads overlap. Each UploadLinkStore stands in for its own request.
 */
#[CoversClass(UploadLinkStore::class)]
class UploadLinkStoreTest extends TestCase
{
    private string $dataDir;

    protected function setUp(): void
    {
        $this->dataDir = sys_get_temp_dir() . '/grav_api_upload_links_' . uniqid();
        @mkdir($this->dataDir, 0775, true);

        $locator = new class ($this->dataDir) {
            public function __construct(private string $dir) {}
            public function findResource(string $uri, bool $absolute = true, bool $first = false): string
            {
                return $this->dir . '/' . preg_replace('~^[a-z-]+://~', '', $uri);
            }
        };

        TestHelper::createMockGrav(['locator' => $locator]);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->dataDir);
    }

    /** @return array<string, mixed> */
    private function record(int $maxFiles = 2, int $expiresIn = 900): array
    {
        return [
            'user' => 'admin', 'route' => 'blog/post', 'scopes' => [], 'key_id' => null,
            'created' => time(), 'expires' => time() + $expiresIn,
            'max_files' => $maxFiles, 'files' => [], 'pending' => 0,
        ];
    }

    private function onDisk(): string
    {
        $file = $this->dataDir . '/api/upload-links.yaml';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    #[Test]
    public function the_token_itself_is_never_stored(): void
    {
        $token = UploadLinkStore::generateToken();
        (new UploadLinkStore())->add($token, $this->record());

        $this->assertMatchesRegularExpression('/^[a-f0-9]{48}$/', $token);
        $this->assertStringNotContainsString($token, $this->onDisk());
        $this->assertArrayHasKey(UploadLinkStore::hash($token), (array) Yaml::parse($this->onDisk()));
        $this->assertSame('blog/post', (new UploadLinkStore())->get($token)['route'] ?? null);
    }

    #[Test]
    public function unknown_malformed_and_expired_tokens_get_nothing(): void
    {
        $store = new UploadLinkStore();
        $expired = UploadLinkStore::generateToken();
        $store->add($expired, $this->record(2, -1));

        $this->assertNull($store->get(UploadLinkStore::generateToken()));
        $this->assertNull($store->get('../../etc/passwd'));
        $this->assertNull($store->get($expired));
        $this->assertNull($store->reserve($expired, 1));
    }

    #[Test]
    public function overlapping_uploads_cannot_take_more_files_than_the_link_allows(): void
    {
        $token = UploadLinkStore::generateToken();
        (new UploadLinkStore())->add($token, $this->record(2));

        // Two requests reserve before either finishes.
        $this->assertNotNull((new UploadLinkStore())->reserve($token, 1));
        $this->assertNotNull((new UploadLinkStore())->reserve($token, 1));
        $this->assertNull((new UploadLinkStore())->reserve($token, 1));
    }

    #[Test]
    public function a_failed_upload_gives_its_slots_back(): void
    {
        $store = new UploadLinkStore();
        $token = UploadLinkStore::generateToken();
        $store->add($token, $this->record(2));

        $this->assertNotNull($store->reserve($token, 2));
        $store->finish($token, 2, []);
        $this->assertSame(2, UploadLinkStore::remaining((array) $store->get($token)));

        $this->assertNotNull($store->reserve($token, 1));
        $store->finish($token, 1, ['hero.webp']);
        $live = (array) $store->get($token);
        $this->assertSame(['hero.webp'], $live['files']);
        $this->assertSame(1, UploadLinkStore::remaining($live));
        $this->assertNull($store->reserve($token, 2));
    }

    #[Test]
    public function issuing_a_link_drops_expired_ones(): void
    {
        $store = new UploadLinkStore();
        $old = UploadLinkStore::generateToken();
        $store->add($old, $this->record(2, -1));
        $store->add(UploadLinkStore::generateToken(), $this->record());

        $this->assertArrayNotHasKey(UploadLinkStore::hash($old), (array) Yaml::parse($this->onDisk()));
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
