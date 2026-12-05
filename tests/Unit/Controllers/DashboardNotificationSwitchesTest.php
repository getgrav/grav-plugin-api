<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Plugin\Api\Controllers\DashboardController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The `notifications` switches in admin2.yaml turn off getgrav.org notifications
 * per location (getgrav/grav-plugin-admin2#234).
 */
#[CoversClass(DashboardController::class)]
class DashboardNotificationSwitchesTest extends TestCase
{
    private const FEED = [
        'top' => [['id' => 1]],
        'dashboard-banner' => [['id' => 2, 'type' => 'promo']],
        'dashboard' => [['id' => 3, 'type' => 'promo']],
        'dashboard-row' => [['id' => 4]],
        'feed' => [['id' => 5]],
    ];

    public static function switches(): array
    {
        return [
            'none set' => [[], ['top', 'dashboard-banner', 'dashboard', 'dashboard-row', 'feed']],
            'all on' => [['dashboard_banner' => true, 'dashboard' => true, 'feed' => true], ['top', 'dashboard-banner', 'dashboard', 'dashboard-row', 'feed']],
            'banner off' => [['dashboard_banner' => false], ['top', 'dashboard', 'dashboard-row', 'feed']],
            'dashboard off' => [['dashboard' => '0'], ['top', 'dashboard-banner', 'feed']],
            'all off' => [['dashboard_banner' => 0, 'dashboard' => 'false', 'feed' => false], ['top']],
        ];
    }

    #[Test]
    #[DataProvider('switches')]
    public function switchedOffLocationsAreLeftOut(array $switches, array $expected): void
    {
        $result = DashboardController::withoutDisabled(self::FEED, DashboardController::disabledLocations($switches));

        self::assertSame($expected, array_keys($result));
    }

    #[Test]
    public function promosStayWhenTheirLocationIsOn(): void
    {
        $result = DashboardController::withoutDisabled(self::FEED, DashboardController::disabledLocations([]));

        self::assertSame(self::FEED['dashboard-banner'], $result['dashboard-banner']);
    }
}
