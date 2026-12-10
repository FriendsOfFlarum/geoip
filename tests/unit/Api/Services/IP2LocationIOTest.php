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

    /**
     * The Plus plan answer from the documentation, trimmed to what is read.
     */
    #[Test]
    public function the_isp_is_preferred_over_the_network_name_when_sent(): void
    {
        $body = json_decode('{"ip":"8.8.8.8","country_code":"US","asn":"15169","as":"Google LLC","isp":"Google Fiber Inc."}');

        $response = $this->call($this->service(), 'parseResponse', $body);

        $this->assertSame('Google Fiber Inc.', $response->getIsp());
        $this->assertSame('Google LLC', $response->getOrganization());
        $this->assertSame('AS15169 Google LLC', $response->getAs());
    }

    /**
     * The Security plan answer from the documentation: `as` stays a string,
     * and the details come in `as_info`.
     */
    #[Test]
    public function a_security_plan_answer_is_mapped(): void
    {
        $body = json_decode('{"ip":"8.8.8.8","country_code":"US","region_name":"California","city_name":"Mountain View","asn":"15169","as":"Google LLC","as_info":{"as_number":"15169","as_name":"Google LLC","as_domain":"google.com","as_usage_type":"DCH","as_cidr":"8.8.8.0/24"},"isp":"Google LLC","proxy":{"is_vpn":false}}');

        $response = $this->call($this->service(), 'parseResponse', $body);

        $this->assertSame('US', $response->getCountryCode());
        $this->assertSame('Google LLC', $response->getIsp());
        $this->assertSame('Google LLC', $response->getOrganization());
        $this->assertSame('AS15169 Google LLC', $response->getAs());
    }

    #[Test]
    public function an_object_in_place_of_the_network_name_does_not_fail_the_lookup(): void
    {
        $body = json_decode('{"ip":"8.8.8.8","country_code":"US","asn":"15169","as":{"number":"15169","name":"Google LLC"}}');

        $response = $this->call($this->service(), 'parseResponse', $body);

        $this->assertSame('US', $response->getCountryCode());
        $this->assertSame('Google LLC', $response->getIsp());
        $this->assertSame('AS15169 Google LLC', $response->getAs());

        $body = json_decode('{"ip":"8.8.8.8","country_code":"US","asn":"15169","as":{"number":"15169"},"as_info":{"as_name":"Google LLC"}}');

        $this->assertSame('Google LLC', $this->call($this->service(), 'parseResponse', $body)->getIsp());
    }

    #[Test]
    public function insufficient_credits_fails_for_every_address(): void
    {
        $service = $this->service();

        $this->assertTrue($this->call($service, 'failsForEveryAddress', 402));
        $this->assertTrue($this->call($service, 'failsForEveryAddress', 401));
        $this->assertFalse($this->call($service, 'failsForEveryAddress', 400));
    }

    #[Test]
    public function its_saved_rows_are_kept_for_30_days(): void
    {
        $this->assertSame('https://api.ip2location.io', IP2LocationIO::savedDataProvider());
        $this->assertSame(30, IP2LocationIO::retentionDays());
    }
}
