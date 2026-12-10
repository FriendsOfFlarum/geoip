<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Tests\unit\Api\Services;

use Flarum\Http\RouteCollectionUrlGenerator;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\GeoIP\Api\Services\IP2LocationIO;
use Illuminate\Contracts\Cache\Repository as Cache;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class IP2LocationIOTest extends TestCase
{
    private function service(): IP2LocationIO
    {
        $forum = $this->createStub(RouteCollectionUrlGenerator::class);
        $forum->method('base')->willReturn('https://forum.example');

        $url = $this->createStub(UrlGenerator::class);
        $url->method('to')->willReturn($forum);

        return new IP2LocationIO($this->createStub(SettingsRepositoryInterface::class), new NullLogger(), $this->createStub(Cache::class), $url);
    }

    private function call(IP2LocationIO $service, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($service, $method))->invoke($service, ...$args);
    }

    #[Test]
    public function the_url_carries_the_address_and_the_key_when_there_is_one(): void
    {
        $service = $this->service();

        $this->assertSame('/?ip=8.8.8.8&format=json', $this->call($service, 'buildUrl', '8.8.8.8', null));
        $this->assertSame('/?ip=2001%3A4860%3A4860%3A%3A8888&format=json&key=a%2Bb', $this->call($service, 'buildUrl', '2001:4860:4860::8888', 'a+b'));
    }

    #[Test]
    public function a_dash_or_null_field_is_left_empty(): void
    {
        $body = json_decode('{"ip":"192.0.2.10","country_code":"-","region_name":"-","city_name":null,"latitude":null,"longitude":null,"zip_code":"-","time_zone":"-","asn":"-","as":"-","is_proxy":false}');

        $response = $this->call($this->service(), 'parseResponse', $body);

        $this->assertSame('192.0.2.10', $response->getIP());
        $this->assertNull($response->getCountryCode());
        $this->assertNull($response->getRegion());
        $this->assertNull($response->getCity());
        $this->assertNull($response->getZipCode());
        $this->assertNull($response->getLatitude());
        $this->assertNull($response->getIsp());
        $this->assertNull($response->getAs());
    }

    #[Test]
    public function an_error_object_is_an_error_even_with_a_200(): void
    {
        $response = new \GuzzleHttp\Psr7\Response(200);

        $this->assertTrue($this->call($this->service(), 'hasError', $response, json_decode('{"error":{"error_code":10001,"error_message":"Invalid IP address."}}')));
        $this->assertFalse($this->call($this->service(), 'hasError', $response, json_decode('{"ip":"8.8.8.8","country_code":"US"}')));
    }
}
