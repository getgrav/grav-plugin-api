<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Plugin\Api\Controllers\BlueprintUploadController;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which file goes when one is removed from a page's `self@` file field
 * (getgrav/grav-plugin-admin2#248).
 */
#[CoversClass(BlueprintUploadController::class)]
class BlueprintUploadPageFieldDeleteTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/grav_api_bp_page_delete_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/release.en.md', "---\ntitle: Release\n---\n");
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        Grav::resetInstance();
    }

    #[Test]
    public function the_file_is_looked_up_in_this_pages_folder(): void
    {
        self::assertSame(
            'user/pages/08.copy/presskit/a.pdf',
            $this->removed('user/pages/08.copy/presskit/a.pdf', 'header.pressKit')
        );
        // A copied or moved page still has the path of the page it came from.
        self::assertSame(
            'user/pages/08.copy/presskit/a.pdf',
            $this->removed('user/pages/07.release/presskit/a.pdf', 'header.pressKit')
        );
    }

    #[Test]
    public function a_file_another_translation_or_the_content_names_stays(): void
    {
        file_put_contents($this->dir . '/release.it.md', "---\npressKit:\n  x:\n    name: 'it''s.pdf'\n---\n[b](presskit/b%20c.pdf)\n");

        self::assertNull($this->removed('user/pages/08.copy/presskit/it\'s.pdf', 'header.pressKit'));
        self::assertNull($this->removed('user/pages/08.copy/presskit/b c.pdf', 'header.pressKit'));
        self::assertNotNull($this->removed('user/pages/08.copy/presskit/d.pdf', 'header.pressKit'));
    }

    #[Test]
    public function a_field_it_cannot_find_only_reaches_this_page(): void
    {
        self::assertNull($this->removed('user/pages/07.release/presskit/a.pdf', 'header.list.0.file'));
        self::assertSame(
            'user/pages/08.copy/presskit/a.pdf',
            $this->removed('user/pages/08.copy/presskit/a.pdf', 'header.list.0.file')
        );
    }

    #[Test]
    public function other_destinations_keep_the_path_they_sent(): void
    {
        self::assertSame('user/media/a.pdf', $this->removed('user/media/a.pdf', 'header.shared'));
        self::assertSame('user/media/a.pdf', $this->removed('user/media/a.pdf', ''));
    }

    private function removed(string $path, string $field): ?string
    {
        $page = new class ($this->dir) {
            public function __construct(private readonly string $dir) {}
            public function path(): string { return $this->dir; }
            public function relativePagePath(): string { return 'user/pages/08.copy'; }
        };
        $pages = new class ($page) {
            public function __construct(private readonly object $page) {}
            public function find(string $route): object { return $this->page; }
        };

        $config = new Config(['plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']]]);
        $controller = new class (TestHelper::createMockGrav(['config' => $config, 'pages' => $pages]), $config) extends BlueprintUploadController {
            protected function scopeBlueprintFields(string $scope): ?array
            {
                return [
                    'header.pressKit' => ['type' => 'file', 'destination' => 'self@:presskit'],
                    'header.shared' => ['type' => 'file', 'destination' => 'media://'],
                ];
            }
        };

        return (new \ReflectionMethod(BlueprintUploadController::class, 'removedPageFile'))
            ->invoke($controller, $path, $field, 'pages/copy');
    }
}
