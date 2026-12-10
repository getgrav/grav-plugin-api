<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Common\Config\Config;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Page\Pages;
use Grav\Plugin\Api\Controllers\PagesController;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A folder with no markdown file is a page to Grav (core adds it to the page
 * tree, classic Admin lists it as a "Folder", and the Flex listing returns
 * it). Listings on the regular Pages service dropped it, so a folder made with
 * Add Folder never showed in admin2 without Flex pages, and listing its own
 * children was a 500 (getgrav/grav-plugin-admin2#239).
 */
#[CoversClass(PagesController::class)]
class PagesControllerFolderOnlyPagesTest extends TestCase
{
    private function controller(?Pages $pages = null): PagesController
    {
        $config = new Config([
            'plugins' => ['api' => ['route' => '/api', 'version_prefix' => 'v1']],
        ]);
        $locator = new class {
            public function findResource(string $uri, bool $absolute = false): string
            {
                return sys_get_temp_dir() . '/grav_api_folder_only_test';
            }
        };
        $services = ['config' => $config, 'locator' => $locator];
        if ($pages !== null) {
            $services['pages'] = $pages;
        }

        return new PagesController(TestHelper::createMockGrav($services), $config);
    }

    /** A regular page object for a folder with no content file: no file, no header. */
    private function folderPage(string $path, string $route, ?PageInterface $parent = null): PageInterface
    {
        $page = $this->createMock(PageInterface::class);
        $page->method('path')->willReturn($path);
        $page->method('rawRoute')->willReturn($route);
        $page->method('route')->willReturn($route);
        $page->method('slug')->willReturn(basename($route));
        $page->method('root')->willReturn(false);
        $page->method('exists')->willReturn(false);
        $page->method('header')->willReturn(null);
        $page->method('parent')->willReturn($parent);

        return $page;
    }

    #[Test]
    public function a_folder_only_page_is_listed(): void
    {
        $root = $this->createMock(PageInterface::class);
        $root->method('root')->willReturn(true);
        $folder = $this->folderPage('/p/stuff', '/stuff', $root);

        $listed = (new ReflectionMethod(PagesController::class, 'collectAndFilterPages'))
            ->invoke($this->controller(), ['/p/stuff' => $folder, '/p' => $root], ['children_of' => '/']);

        self::assertSame([$folder], $listed);
    }

    #[Test]
    public function the_children_of_a_folder_only_page_are_listed(): void
    {
        $folder = $this->folderPage('/p/stuff', '/stuff');
        $child = $this->createMock(PageInterface::class);
        $child->method('root')->willReturn(false);
        $child->method('exists')->willReturn(true);
        $child->method('parent')->willReturn($folder);
        $child->method('slug')->willReturn('child');

        $pages = $this->createMock(Pages::class);
        $pages->method('find')->with('/stuff')->willReturn($folder);
        $pages->method('children')->with('/p/stuff')->willReturn(new \ArrayIterator(['/p/stuff/child' => $child]));

        $children = (new ReflectionMethod(PagesController::class, 'defaultOrderedChildren'))
            ->invoke($this->controller($pages), ['children_of' => '/stuff']);

        self::assertSame([$child], $children);
    }
}
