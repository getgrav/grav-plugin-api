<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Controllers;

use Grav\Plugin\Api\Webhooks\WebhookDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Webhook targets must be public, routable addresses however they are
 * spelled. An IPv4 address carried inside an IPv6 literal is judged as the
 * IPv4 address it carries, and the result must not depend on which PHP build
 * runs the check: older builds treat IPv4-mapped IPv6 as public.
 */
#[CoversClass(WebhookDispatcher::class)]
class WebhookTargetAddressTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function internalTargets(): array
    {
        return [
            'loopback'                    => ['127.0.0.1'],
            'loopback, other in /8'       => ['127.8.9.10'],
            'private'                     => ['10.1.2.3'],
            'link-local metadata'         => ['169.254.169.254'],
            'this network'                => ['0.0.0.0'],
            'multicast v4'                => ['224.0.0.1'],
            'limited broadcast'           => ['255.255.255.255'],
            'mapped loopback'             => ['[::ffff:127.0.0.1]'],
            'mapped loopback, hex'        => ['[::ffff:7f00:1]'],
            'mapped loopback, long form'  => ['[0:0:0:0:0:ffff:7f00:1]'],
            'mapped loopback, upper case' => ['[::FFFF:7F00:1]'],
            'mapped metadata'             => ['[::ffff:169.254.169.254]'],
            'mapped private'              => ['[::ffff:192.168.1.1]'],
            'translated loopback'         => ['[::ffff:0:7f00:1]'],
            'compatible loopback'         => ['[::127.0.0.1]'],
            'compatible loopback, hex'    => ['[::7f00:1]'],
            '6to4 of loopback'            => ['[2002:7f00:1::]'],
            'NAT64 of loopback'           => ['[64:ff9b::7f00:1]'],
            'v6 unspecified'              => ['[::]'],
            'v6 loopback'                 => ['[::1]'],
            'unique local'                => ['[fd12:3456::1]'],
            'link-local v6'               => ['[fe80::1]'],
            'site-local v6'               => ['[fec0::1]'],
            'multicast v6'                => ['[ff02::1]'],
        ];
    }

    #[Test]
    #[DataProvider('internalTargets')]
    public function internal_addresses_are_refused(string $host): void
    {
        self::assertFalse(WebhookDispatcher::hostIsPublic($host), "{$host} must be refused");
    }

    /** @return array<string, array{string}> */
    public static function publicTargets(): array
    {
        return [
            'public v4'        => ['8.8.8.8'],
            'public v6'        => ['[2606:4700:4700::1111]'],
            'mapped public v4' => ['[::ffff:8.8.8.8]'],
        ];
    }

    #[Test]
    #[DataProvider('publicTargets')]
    public function public_addresses_are_allowed(string $host): void
    {
        self::assertTrue(WebhookDispatcher::hostIsPublic($host), "{$host} must be allowed");
    }
}
