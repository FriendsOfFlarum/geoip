<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Tests\integration\Api;

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\Services\InternetData;
use FoF\GeoIP\Command\FetchIPInfo;
use FoF\GeoIP\Model\IPInfo;
use FoF\GeoIP\Tests\fixtures\FakeHttp;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Bus\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

class InternetDataLookupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-geoip');

        GeoIP::$forced = null;
        GeoIP::$configured = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param Response[] $responses
     */
    private function fakeService(array $responses, ?string $key = null): FakeHttp
    {
        $this->setting('fof-geoip.service', 'internetdata');

        if ($key !== null) {
            $this->setting('fof-geoip.services.internetdata.access_key', $key);
        }

        $container = $this->app()->getContainer();
        $service = $container->make(InternetData::class);
        $fake = FakeHttp::attach($service, $responses);
        $container->instance(InternetData::class, $service);

        return $fake;
    }

    private function service(): InternetData
    {
        return $this->app()->getContainer()->make(InternetData::class);
    }

    private function storedError(): ?string
    {
        return $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get('fof-geoip.services.internetdata.error');
    }

    private function lookUp(string $ip, bool $refresh = false): IPInfo
    {
        return $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfo($ip, refresh: $refresh));
    }

    /**
     * `GET /8.8.8.8` with no key.
     */
    private function keyless(): string
    {
        return '{"ip":"8.8.8.8","is_bogon":false,"is_tor":false,"is_relay":false,"is_anycast":true,"location":{"continent":"NA","continent_name":"North America","country":"US","country_name":"United States","timezone":"America/Los_Angeles","currency_code":"USD","currency_name":"Dollar","currency_symbol":"$","flag_emoji":"🇺🇸","flag_unicode":"U+1F1FA U+1F1F8"},"tor":{},"relay":{},"asn":{"asn":15169,"name":"Google LLC","domain":"google.com","prefix":"8.8.8.0/24","country":"US","rpki_status":"valid"},"hostname":"dns.google"}';
    }

    /**
     * A lookup of another address with a key, shaped as in the API's OpenAPI example.
     */
    private function keyed(): string
    {
        return '{"ip":"146.70.116.130","is_bogon":false,"location":{"continent":"EU","continent_name":"Europe","country":"AT","country_name":"Austria","timezone":"Europe/Vienna","region":"Vienna","region_code":"AT-9","city":"Vienna","postal_code":"1230","latitude":48.20849,"longitude":16.37208},"asn":{"asn":9009,"name":"M247 Europe SRL","domain":"m247global.com","prefix":"146.70.116.0/24","country":"RO","type":"hosting"},"company":{"name":"M247 LTD Vienna Infrastructure","domain":"m247.ro","type":"hosting","country":"AT"}}';
    }

    private function capped(): string
    {
        return '{"ip":"146.70.116.130","is_bogon":false,"cap_reached":true,"location":{"continent":"EU","continent_name":"Europe","country":"AT","country_name":"Austria","timezone":"Europe/Vienna"},"asn":{"asn":9009,"name":"M247 Europe SRL","domain":"m247global.com","prefix":"146.70.116.0/24","country":"RO"}}';
    }

    #[Test]
    public function a_lookup_without_a_key_sends_no_credentials(): void
    {
        $fake = $this->fakeService([new Response(200, [], $this->keyless())]);

        $response = $this->service()->get('8.8.8.8');

        $this->assertFalse($response->fake);
        $this->assertSame('US', $response->getCountryCode());
        $this->assertSame('AS15169 Google LLC', $response->getAs());
        $this->assertCount(1, $fake->history);
        $request = $fake->history[0]['request'];
        $this->assertSame('/8.8.8.8', $request->getUri()->getPath());
        $this->assertSame('api.internetdata.io', $request->getUri()->getHost());
        $this->assertFalse($request->hasHeader('Authorization'));
    }

    #[Test]
    public function a_configured_key_goes_with_the_lookup(): void
    {
        $fake = $this->fakeService([new Response(200, [], $this->keyed())], ' abc123 ');

        $response = $this->service()->get('146.70.116.130');

        $this->assertSame('Vienna', $response->getCity());
        $this->assertSame('M247 LTD Vienna Infrastructure', $response->getOrganization());
        $this->assertSame('Bearer abc123', $fake->history[0]['request']->getHeaderLine('Authorization'));
        $this->assertStringNotContainsString('abc123', (string) $fake->history[0]['request']->getUri());
    }

    #[Test]
    public function a_private_address_is_answered_without_a_request(): void
    {
        $fake = $this->fakeService([]);

        $info = $this->lookUp('10.0.0.1');

        $this->assertSame('private range', $info->isp);
        $this->assertSame('private range', $info->organization);
        $this->assertNull($info->country_code);
        $this->assertSame('private range', IPInfo::query()->find('10.0.0.1')->isp);
        $this->assertCount(0, $fake->history);
    }

    #[Test]
    public function a_reserved_address_is_answered_without_a_request(): void
    {
        $fake = $this->fakeService([]);

        $response = $this->service()->get('127.0.0.1');

        $this->assertFalse($response->fake);
        $this->assertSame('reserved range', $response->getIsp());
        $this->assertNull($this->service()->lastExchange());
        $this->assertCount(0, $fake->history);
    }

    #[Test]
    public function an_ipv4_mapped_public_address_is_looked_up_with_the_full_address(): void
    {
        $fake = $this->fakeService([new Response(200, [], str_replace('"ip":"8.8.8.8"', '"ip":"::ffff:8.8.8.8"', $this->keyless()))]);

        $info = $this->lookUp('::ffff:8.8.8.8');

        $this->assertCount(1, $fake->history);
        $this->assertSame('/::ffff:8.8.8.8', rawurldecode($fake->history[0]['request']->getUri()->getPath()));
        $this->assertSame('US', $info->country_code);
        $this->assertSame('AS15169 Google LLC', $info->as);
        $this->assertSame('Google LLC', IPInfo::query()->find('::ffff:8.8.8.8')->isp);
    }

    #[Test]
    public function an_ipv4_mapped_private_address_is_answered_without_a_request(): void
    {
        $fake = $this->fakeService([]);

        $private = $this->service()->get('::ffff:10.0.0.1');
        $loopback = $this->service()->get('::ffff:127.0.0.1');

        $this->assertSame('private range', $private->getIsp());
        $this->assertSame('reserved range', $loopback->getIsp());
        $this->assertCount(0, $fake->history);
    }

    #[Test]
    public function a_failed_lookup_is_not_stored_as_the_address_record(): void
    {
        $this->fakeService([new Response(429, [], '{"error":"quota exceeded"}')]);

        $info = $this->lookUp('8.8.8.8');

        $this->assertFalse($info->exists);
        $this->assertNull(IPInfo::query()->where('address', '8.8.8.8')->first());
        $this->assertSame('quota exceeded', $this->storedError());
    }

    #[Test]
    public function a_body_without_an_ip_is_reported_rather_than_crashing(): void
    {
        $this->fakeService([new Response(200, [], '{"location":{"country":"US"}}')]);

        $info = $this->lookUp('8.8.8.8');

        $this->assertFalse($info->exists);
        $this->assertNotNull($this->storedError());
    }

    #[Test]
    public function a_capped_answer_is_not_stored(): void
    {
        $this->fakeService([new Response(200, [], $this->capped())], 'abc123');

        $info = $this->lookUp('146.70.116.130');

        $this->assertFalse($info->exists);
        $this->assertNull(IPInfo::query()->find('146.70.116.130'));
        $this->assertStringContainsString('daily allowance', $this->storedError());
    }

    #[Test]
    public function a_capped_refresh_keeps_the_stored_details(): void
    {
        $this->fakeService([new Response(200, [], $this->capped())], 'abc123');
        IPInfo::query()->create(['address' => '146.70.116.130', 'country_code' => 'AT', 'city' => 'Vienna', 'latitude' => '48.20849', 'data_provider' => 'test']);

        $this->lookUp('146.70.116.130', refresh: true);

        $stored = IPInfo::query()->find('146.70.116.130');
        $this->assertSame('Vienna', $stored->city);
        $this->assertSame('48.20849', $stored->latitude);
    }

    #[Test]
    public function lookups_wait_for_the_next_day_once_a_key_is_capped(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 22:00:00', 'UTC'));
        $fake = $this->fakeService([new Response(200, [], $this->capped()), new Response(200, [], $this->keyed())], 'abc123');

        $this->lookUp('146.70.116.130');
        $this->lookUp('146.70.116.131');
        $this->assertCount(1, $fake->history);
        $this->assertTrue(GeoIP::isPaused('internetdata'));

        Carbon::setTestNow(Carbon::parse('2026-12-03 23:59:00', 'UTC'));
        $this->assertTrue(GeoIP::isPaused('internetdata'));

        Carbon::setTestNow(Carbon::parse('2026-12-04 00:00:01', 'UTC'));
        $this->assertFalse(GeoIP::isPaused('internetdata'));
    }

    #[Test]
    public function the_daily_limit_of_a_keyless_server_pauses_lookups_until_the_next_utc_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:00:00', 'UTC'));
        $fake = $this->fakeService([new Response(429, [], '{"error":"quota exceeded"}'), new Response(200, [], $this->keyless())]);

        $this->lookUp('8.8.8.8');
        $this->lookUp('1.1.1.1');
        $this->assertCount(1, $fake->history);

        Carbon::setTestNow(Carbon::parse('2026-12-03 23:59:00', 'UTC'));
        $this->assertTrue(GeoIP::isPaused('internetdata'));

        Carbon::setTestNow(Carbon::parse('2026-12-04 00:00:01', 'UTC'));
        $this->assertFalse(GeoIP::isPaused('internetdata'));
    }

    #[Test]
    public function a_429_without_retry_after_pauses_a_keyed_server_for_the_usual_few_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:00:00', 'UTC'));
        $this->fakeService([new Response(429, [], '{"error":"rate limited"}')], 'abc123');

        $this->lookUp('8.8.8.8');
        $this->assertTrue(GeoIP::isPaused('internetdata'));

        Carbon::setTestNow(Carbon::parse('2026-12-03 18:06:00', 'UTC'));
        $this->assertFalse(GeoIP::isPaused('internetdata'));
    }

    #[Test]
    public function a_burst_limit_with_retry_after_pauses_for_the_usual_few_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:00:00', 'UTC'));
        $this->fakeService([new Response(429, ['Retry-After' => '2'], '{"error":"rate limited"}')], 'abc123');

        $this->lookUp('8.8.8.8');
        $this->assertTrue(GeoIP::isPaused('internetdata'));

        Carbon::setTestNow(Carbon::parse('2026-12-03 18:06:00', 'UTC'));
        $this->assertFalse(GeoIP::isPaused('internetdata'));
    }
}
