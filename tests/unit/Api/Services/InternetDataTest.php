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

use Carbon\Carbon;
use Flarum\Http\RouteCollectionUrlGenerator;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\GeoIP\Api\Services\InternetData;
use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class InternetDataTest extends TestCase
{
    /** @var array<string, string> */
    private array $stored = [];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(fn (string $key) => $this->stored[$key] ?? null);
        $settings->method('set')->willReturnCallback(function (string $key, $value) {
            $this->stored[$key] = (string) $value;
        });

        $container = new Container();
        $container->instance('flarum.settings', $settings);
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Container::setInstance(null);

        parent::tearDown();
    }

    private function service(): InternetData
    {
        $forum = $this->createStub(RouteCollectionUrlGenerator::class);
        $forum->method('base')->willReturn('https://forum.example');

        $url = $this->createStub(UrlGenerator::class);
        $url->method('to')->willReturn($forum);

        return new InternetData($this->createStub(SettingsRepositoryInterface::class), new NullLogger(), $this->createStub(Cache::class), $url);
    }

    private function call(InternetData $service, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($service, $method))->invoke($service, ...$args);
    }

    /**
     * `GET /8.8.8.8` with no key.
     */
    private function keyless(): string
    {
        return <<<'JSON'
        {
          "ip": "8.8.8.8",
          "is_bogon": false,
          "is_tor": false,
          "is_relay": false,
          "is_anycast": true,
          "location": {
            "continent": "NA",
            "continent_name": "North America",
            "country": "US",
            "country_name": "United States",
            "timezone": "America/Los_Angeles",
            "currency_code": "USD",
            "currency_name": "Dollar",
            "currency_symbol": "$",
            "flag_emoji": "🇺🇸",
            "flag_unicode": "U+1F1FA U+1F1F8"
          },
          "tor": {},
          "relay": {},
          "asn": {
            "asn": 15169,
            "name": "Google LLC",
            "domain": "google.com",
            "prefix": "8.8.8.0/24",
            "country": "US",
            "rpki_status": "valid"
          },
          "hostname": "dns.google"
        }
        JSON;
    }

    /**
     * A lookup with a key, shaped as in the API's OpenAPI example.
     */
    private function keyed(): string
    {
        return <<<'JSON'
        {
          "ip": "146.70.116.130",
          "is_bogon": false,
          "location": {
            "continent": "EU",
            "continent_name": "Europe",
            "country": "AT",
            "country_name": "Austria",
            "timezone": "Europe/Vienna",
            "region": "Vienna",
            "region_code": "AT-9",
            "city": "Vienna",
            "postal_code": "1230",
            "latitude": 48.20849,
            "longitude": 16.37208
          },
          "asn": {
            "asn": 9009,
            "name": "M247 Europe SRL",
            "domain": "m247global.com",
            "prefix": "146.70.116.0/24",
            "country": "RO",
            "type": "hosting"
          },
          "company": {
            "name": "M247 LTD Vienna Infrastructure",
            "domain": "m247.ro",
            "type": "hosting",
            "country": "AT"
          }
        }
        JSON;
    }

    #[Test]
    public function a_keyless_answer_gives_the_country_and_the_network(): void
    {
        $response = $this->call($this->service(), 'parseResponse', json_decode($this->keyless()));

        $this->assertSame('8.8.8.8', $response->getIP());
        $this->assertSame('US', $response->getCountryCode());
        $this->assertSame('Google LLC', $response->getIsp());
        $this->assertSame('AS15169 Google LLC', $response->getAs());
    }

    #[Test]
    public function a_keyless_answer_leaves_the_key_only_fields_empty(): void
    {
        $response = $this->call($this->service(), 'parseResponse', json_decode($this->keyless()));

        $this->assertNull($response->getCity());
        $this->assertNull($response->getRegion());
        $this->assertNull($response->getZipCode());
        $this->assertNull($response->getLatitude());
        $this->assertNull($response->getLongitude());
        $this->assertNull($response->getOrganization());
    }

    #[Test]
    public function a_keyed_answer_adds_the_city_the_coordinates_and_the_company(): void
    {
        $response = $this->call($this->service(), 'parseResponse', json_decode($this->keyed()));

        $this->assertSame('AT', $response->getCountryCode());
        $this->assertSame('Vienna', $response->getCity());
        $this->assertSame('Vienna', $response->getRegion());
        $this->assertSame('1230', $response->getZipCode());
        $this->assertSame('48.20849', $response->getLatitude());
        $this->assertSame('16.37208', $response->getLongitude());
        $this->assertSame('M247 LTD Vienna Infrastructure', $response->getOrganization());
        $this->assertSame('M247 Europe SRL', $response->getIsp());
        $this->assertSame('AS9009 M247 Europe SRL', $response->getAs());
    }

    /**
     * `GET /10.0.0.1` answers 200 with every field empty and `is_bogon` true.
     */
    #[Test]
    public function an_address_the_api_calls_a_bogon_is_recorded_as_a_reserved_range(): void
    {
        $body = json_decode('{"ip":"10.0.0.1","is_bogon":true,"location":{"country":"","country_name":"","timezone":""},"asn":{"asn":0,"name":"","domain":""}}');

        $response = $this->call($this->service(), 'parseResponse', $body);

        $this->assertNull($response->getCountryCode());
        $this->assertNull($response->getAs());
        $this->assertSame('reserved range', $response->getIsp());
        $this->assertSame('reserved range', $response->getOrganization());
    }

    #[Test]
    public function an_asn_without_a_name_is_stored_as_its_number(): void
    {
        $body = json_decode('{"ip":"8.8.8.8","location":{"country":"US"},"asn":{"asn":15169,"name":""}}');

        $response = $this->call($this->service(), 'parseResponse', $body);

        $this->assertSame('AS15169', $response->getAs());
        $this->assertNull($response->getIsp());
    }

    #[Test]
    #[DataProvider('ranges')]
    public function a_private_or_reserved_address_is_named_by_its_range(string $ip, ?string $range): void
    {
        $this->assertSame($range, $this->call($this->service(), 'reservedRange', $ip));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function ranges(): array
    {
        return [
            'private v4'     => ['10.0.0.1', 'private range'],
            'private v4 b'   => ['192.168.1.20', 'private range'],
            'private v6'     => ['fd00::1', 'private range'],
            'loopback'       => ['127.0.0.1', 'reserved range'],
            'link local'     => ['169.254.1.1', 'reserved range'],
            'loopback v6'    => ['::1', 'reserved range'],
            'public v4'      => ['8.8.8.8', null],
            'public v6'      => ['2001:4860:4860::8888', null],
            'not an address' => ['example.com', null],
        ];
    }

    #[Test]
    public function the_response_saves_as_the_columns_the_table_has(): void
    {
        $response = $this->call($this->service(), 'parseResponse', json_decode($this->keyed()));

        $this->assertSame('https://api.internetdata.io', $response->getDataProvider());
        $this->assertSame('146.70.116.130', $response->toDatabaseAttributes()['address']);
    }

    #[Test]
    public function the_address_goes_in_the_path_encoded(): void
    {
        $service = $this->service();

        $this->assertSame('/8.8.8.8', $this->call($service, 'buildUrl', '8.8.8.8', null));
        $this->assertSame('/2001%3A4860%3A4860%3A%3A8888', $this->call($service, 'buildUrl', '2001:4860:4860::8888', null));
    }

    #[Test]
    public function a_key_is_optional_and_declared_as_such(): void
    {
        $settings = $this->service()->settings();

        $this->assertArrayHasKey('fof-geoip.services.internetdata.access_key', $settings);
        $this->assertFalse($settings['fof-geoip.services.internetdata.access_key']['required']);
        $this->assertFalse($this->call($this->service(), 'requiresApiKey'));
    }

    #[Test]
    public function a_key_is_sent_as_a_bearer_token_and_no_key_sends_none(): void
    {
        $service = $this->service();

        $this->assertArrayNotHasKey('headers', $this->call($service, 'getRequestOptions', null));
        $this->assertSame(['Authorization' => 'Bearer abc123'], $this->call($service, 'getRequestOptions', 'abc123')['headers']);
    }

    #[Test]
    public function an_error_body_is_reported_with_its_message(): void
    {
        $service = $this->service();
        $body = json_decode('{"error":"not a valid IP address, AS number or domain"}');

        $this->assertTrue($this->call($service, 'hasError', new Response(200), $body));

        $response = $this->call($service, 'handleError', new Response(400), $body);

        $this->assertTrue($response->fake);
        $this->assertSame('not a valid IP address, AS number or domain', $response->getError());
        $this->assertSame('not a valid IP address, AS number or domain', $this->stored['fof-geoip.services.internetdata.error']);
    }

    #[Test]
    public function an_answer_with_an_ip_and_no_error_is_not_an_error(): void
    {
        $this->assertFalse($this->call($this->service(), 'hasError', new Response(200), json_decode($this->keyless())));
    }

    #[Test]
    public function a_success_without_an_ip_is_an_error(): void
    {
        $service = $this->service();

        $this->assertTrue($this->call($service, 'hasError', new Response(200), json_decode('{}')));
        $this->assertTrue($this->call($service, 'hasError', new Response(200), json_decode('{"ip":null}')));
        $this->assertTrue($this->call($service, 'hasError', new Response(200), json_decode('{"location":{"country":"US"}}')));
    }

    #[Test]
    public function a_capped_answer_is_an_error(): void
    {
        $body = json_decode('{"ip":"8.8.8.8","cap_reached":true,"location":{"country":"US"},"asn":{"asn":15169,"name":"Google LLC"}}');

        $this->assertTrue($this->call($this->service(), 'hasError', new Response(200), $body));
    }

    #[Test]
    public function the_next_utc_day_starts_at_midnight_utc(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 23:59:30', 'UTC'));
        $this->assertSame(30, $this->call($this->service(), 'secondsUntilNextUtcDay'));

        Carbon::setTestNow(Carbon::parse('2026-12-03 00:00:00', 'UTC'));
        $this->assertSame(86400, $this->call($this->service(), 'secondsUntilNextUtcDay'));
    }
}
