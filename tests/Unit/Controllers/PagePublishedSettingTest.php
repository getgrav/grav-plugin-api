<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Plugin\Api\Controllers\PagesController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Saving a page changes its published state when the header's own `published`
 * setting is added, changed or removed, so only those saves need the publish
 * permission.
 */
#[CoversClass(PagesController::class)]
class PagePublishedSettingTest extends TestCase
{
    public static function headers(): array
    {
        return [
            'no key' => [['title' => 'x'], null],
            'null' => [['published' => null], null],
            'true' => [['published' => true], true],
            'false' => [['published' => false], false],
            'one' => [['published' => 1], true],
        ];
    }

    #[Test]
    #[DataProvider('headers')]
    public function readsTheHeadersOwnSetting(array $header, ?bool $expected): void
    {
        self::assertSame($expected, PagesController::publishedSetting($header));
    }
}
