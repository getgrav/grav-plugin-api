<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Plugin\Api\Controllers\PagesController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A new page gets a date only from a date field whose blueprint asks for one
 * with a string `default:`, written in the format the field validates
 * (admin2#241).
 */
#[CoversClass(PagesController::class)]
class PagesControllerDateDefaultTest extends TestCase
{
    #[Test]
    public function emptyDefaultOnADateFieldIsTodayAsYmd(): void
    {
        $value = PagesController::dateFieldDefault(['type' => 'date', 'default' => '']);
        self::assertSame(date('Y-m-d'), $value);
    }

    #[Test]
    public function emptyDefaultOnADatetimeFieldIsNowWithTime(): void
    {
        $value = PagesController::dateFieldDefault(['type' => 'datetime', 'default' => '']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value);
        self::assertEqualsWithDelta(time(), strtotime($value), 120);
    }

    #[Test]
    public function relativeDefaultIsResolved(): void
    {
        $value = PagesController::dateFieldDefault(['type' => 'date', 'default' => '+1 week']);
        self::assertSame(date('Y-m-d', strtotime('+1 week')), $value);
    }

    #[Test]
    public function validateFormatWins(): void
    {
        $value = PagesController::dateFieldDefault([
            'type' => 'date',
            'default' => '2026-03-04',
            'validate' => ['format' => 'd.m.Y'],
        ]);
        self::assertSame('04.03.2026', $value);
    }

    #[Test]
    public function unreadableStringIsKept(): void
    {
        self::assertSame('soon', PagesController::dateFieldDefault(['type' => 'date', 'default' => 'soon']));
    }

    #[Test]
    public function otherFieldTypesAndNonStringDefaultsAreUntouched(): void
    {
        self::assertSame('', PagesController::dateFieldDefault(['type' => 'text', 'default' => '']));
        self::assertNull(PagesController::dateFieldDefault(['type' => 'date', 'default' => null]));
        self::assertFalse(PagesController::dateFieldDefault(['type' => 'toggle', 'default' => false]));
    }
}
