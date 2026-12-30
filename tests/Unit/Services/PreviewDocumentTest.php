<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Services;

use Grav\Plugin\Api\Services\PreviewDocument;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Admin2 page preview shows a page without an origin of its own, which leaves it without storage and
 * without the site's web fonts. The page gets both from the document itself.
 */
class PreviewDocumentTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/api-preview-' . bin2hex(random_bytes(4));
        $this->write('/user/themes/t/fonts/a.woff2', 'wOF2-A');
        $this->write('/user/themes/t/fonts/a.woff', 'wOFF-A');
        $this->write('/user/accounts/admin.yaml', 'secret');
        $this->write('/user/themes/t/css/theme.css', <<<'CSS'
            body { color: red }
            @font-face { font-family: 'A'; src: local('A'), url("../fonts/a.woff?v=1") format('woff'), url(../fonts/a.woff2#x) format('woff2'); font-weight: 400; }
            @font-face { font-family: B; src: url(../../../accounts/admin.yaml) }
            @font-face { font-family: C; src: url(../../../../../outside.woff2) }
            @font-face { font-family: D; src: url(https://cdn.example.org/d.woff2) }
            CSS);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function the_sites_fonts_become_part_of_the_page(): void
    {
        $fonts = $this->fonts('<link href="/user/themes/t/css/theme.css?g-1" rel="stylesheet">');

        self::assertSame(1, substr_count($fonts, '@font-face'), 'only a font file of this site is embedded');
        self::assertStringContainsString('src:url(data:font/woff2;base64,' . base64_encode('wOF2-A') . ')', $fonts);
        self::assertStringContainsString("font-family: 'A'", $fonts);
        self::assertStringContainsString('font-weight: 400', $fonts);
        self::assertStringNotContainsString('local(', $fonts);
    }

    #[Test]
    public function stylesheets_are_found_in_a_subfolder_and_by_full_address(): void
    {
        self::assertNotSame('', $this->fonts('<link rel="stylesheet" href="/sub/user/themes/t/css/theme.css">', '/sub'));
        self::assertNotSame('', $this->fonts("<link rel='stylesheet' href='https://example.com/user/themes/t/css/theme.css'>"));
        self::assertSame('', $this->fonts('<link rel="stylesheet" href="https://other.example/user/themes/t/css/theme.css">'));
        self::assertSame('', $this->fonts('<link rel="stylesheet" href="/user/accounts/admin.yaml">'));
        self::assertSame('', $this->fonts('<link rel="preload" href="/user/themes/t/css/theme.css">'));
    }

    #[Test]
    public function only_a_file_that_is_a_font_is_embedded(): void
    {
        $this->write('/user/data/note.woff2', 'not a font');
        $this->write('/x.css', '@font-face { font-family: X; src: url(/user/data/note.woff2) }');

        self::assertSame('', $this->fonts('<link rel="stylesheet" href="/x.css">'));
    }

    #[Test]
    public function a_stylesheet_in_the_site_root_finds_its_fonts(): void
    {
        $this->write('/x.css', '@font-face { font-family: X; src: url(user/themes/t/fonts/a.woff2) }');

        self::assertNotSame('', $this->fonts('<link rel="stylesheet" href="/x.css">'));
        self::assertNotSame('', $this->fonts('<link rel="stylesheet" href="/my%20site/x.css">', '/my%20site'));
    }

    #[Test]
    public function comments_and_odd_addresses_do_not_break_the_rules(): void
    {
        $this->write('/x.css', "@font-face { font-family: X; /* src: old */ src: url('user/themes/t/fonts/a.woff2'); }"
            . '@font-face{src:url(' . str_repeat(' ', 200000) . 'x y)}');
        $start = microtime(true);
        $fonts = $this->fonts('<link rel="stylesheet" href="/x.css">');

        self::assertStringNotContainsString('/*', $fonts);
        self::assertStringContainsString('src:url(data:font/woff2', $fonts);
        self::assertLessThan(2, microtime(true) - $start);
    }

    #[Test]
    public function a_head_named_in_a_comment_is_not_the_end_of_the_head(): void
    {
        $html = (new PreviewDocument($this->root))->prepare('<!-- </head> --><head><link rel="stylesheet" href="/user/themes/t/css/theme.css"></head>');

        self::assertStringStartsWith('<!-- </head> --><head><script>', $html);
        self::assertStringEndsWith('</style></head>', $html);
    }

    #[Test]
    public function storage_is_set_up_before_the_page_uses_it(): void
    {
        $html = (new PreviewDocument($this->root))->prepare('<html><head lang="en"><script>localStorage.x</script></head><header></header></html>');

        self::assertLessThan(strpos($html, 'localStorage.x'), strpos($html, "Object.defineProperty(w,n"));
        self::assertStringStartsWith('<html><head lang="en"><script>', $html);
    }

    #[Test]
    public function output_without_a_head_is_left_alone(): void
    {
        self::assertSame('<header>x</header>', (new PreviewDocument($this->root))->prepare('<header>x</header>'));
    }

    private function fonts(string $link, string $base = ''): string
    {
        $html = (new PreviewDocument($this->root, $base, 'example.com'))->prepare("<html><head>{$link}</head><body></body></html>");

        return preg_match('#<style>(.*)</style></head>#s', $html, $match) ? $match[1] : '';
    }

    private function write(string $path, string $data): void
    {
        is_dir(dirname($this->root . $path)) || mkdir(dirname($this->root . $path), 0777, true);
        file_put_contents($this->root . $path, $data);
    }
}
