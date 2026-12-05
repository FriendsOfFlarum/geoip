<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Tests\unit\Util;

use FoF\GeoIP\Util\ReservedRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ReservedRangeTest extends TestCase
{
    #[Test]
    #[DataProvider('ranges')]
    public function a_private_or_reserved_address_is_named_by_its_range(string $ip, ?string $range)
    {
        $this->assertSame($range, ReservedRange::of($ip));
    }

    #[Test]
    #[DataProvider('unmapped')]
    public function an_ipv4_mapped_address_is_unmapped_to_the_ipv4_address_it_carries(string $ip, string $expected)
    {
        $this->assertSame($expected, ReservedRange::unmap($ip));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unmapped(): array
    {
        return [
            'mapped'               => ['::ffff:8.8.8.8', '8.8.8.8'],
            'mapped in hex'        => ['::ffff:808:808', '8.8.8.8'],
            'mapped, long form'    => ['0:0:0:0:0:FFFF:8.8.8.8', '8.8.8.8'],
            'mapped private'       => ['::ffff:10.0.0.1', '10.0.0.1'],
            'public v4'            => ['8.8.8.8', '8.8.8.8'],
            'public v6'            => ['2001:4860:4860::8888', '2001:4860:4860::8888'],
            'v4-compatible'        => ['::8.8.8.8', '::8.8.8.8'],
            'not an address'       => ['example.com', 'example.com'],
            'empty'                => ['', ''],
        ];
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function ranges(): array
    {
        return [
            'private v4'                  => ['10.0.0.1', 'private range'],
            'private v4 b'                => ['192.168.1.20', 'private range'],
            'private v6'                  => ['fd00::1', 'private range'],
            'loopback'                    => ['127.0.0.1', 'reserved range'],
            'link local'                  => ['169.254.1.1', 'reserved range'],
            'loopback v6'                 => ['::1', 'reserved range'],
            'public v4'                   => ['8.8.8.8', null],
            'public v6'                   => ['2001:4860:4860::8888', null],
            'not an address'              => ['example.com', null],
            'empty'                       => ['', null],
            'mapped public'               => ['::ffff:8.8.8.8', null],
            'mapped public in hex'        => ['::ffff:808:808', null],
            'mapped public, long form'    => ['0:0:0:0:0:FFFF:8.8.8.8', null],
            'mapped private'              => ['::ffff:10.0.0.1', 'private range'],
            'mapped private b'            => ['::ffff:192.168.1.20', 'private range'],
            'mapped loopback'             => ['::ffff:127.0.0.1', 'reserved range'],
            'mapped loopback in hex'      => ['::ffff:7f00:1', 'reserved range'],
            'mapped link local'           => ['::ffff:169.254.1.1', 'reserved range'],
        ];
    }
}
