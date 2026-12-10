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
use FoF\GeoIP\Api\Services\IP2LocationIO;
use FoF\GeoIP\Command\FetchIPInfo;
use FoF\GeoIP\Model\IPInfo;
use FoF\GeoIP\Tests\fixtures\FakeHttp;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Bus\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

class IP2LocationIOLookupTest extends TestCase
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
        $this->setting('fof-geoip.service', 'ip2locationio');

        if ($key !== null) {
            $this->setting('fof-geoip.services.ip2locationio.access_key', $key);
        }

        $container = $this->app()->getContainer();
        $service = $container->make(IP2LocationIO::class);
        $fake = FakeHttp::attach($service, $responses);
        $container->instance(IP2LocationIO::class, $service);

        return $fake;
    }

    private function service(): IP2LocationIO
    {
        return $this->app()->getContainer()->make(IP2LocationIO::class);
    }

    private function storedError(): ?string
    {
        return $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get('fof-geoip.services.ip2locationio.error');
    }

    private function lookUp(string $ip): IPInfo
    {
        return $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfo($ip));
    }

    /**
     * @return array<string, string>
     */
    private function query(FakeHttp $fake, int $index = 0): array
    {
        parse_str($fake->history[$index]['request']->getUri()->getQuery(), $query);

        return $query;
    }

    /**
     * `GET /?ip=8.8.8.8&format=json` without a key, as the live API answered it.
     */
    private function keyless(): string
    {
        return '{"ip":"8.8.8.8","country_code":"US","country_name":"United States of America","region_name":"California","city_name":"Mountain View","latitude":37.38605,"longitude":-122.08385,"zip_code":"94043","time_zone":"-08:00","asn":"15169","as":"Google LLC","is_proxy":false,"message":"Limit to 1,000 queries per day. Sign up for a Free plan at https://www.ip2location.io to get 50K queries per month."}';
    }

    #[Test]
    public function a_lookup_without_a_key_is_sent_and_mapped(): void
    {
        $fake = $this->fakeService([new Response(200, [], $this->keyless())]);

        $response = $this->service()->get('8.8.8.8');

        $this->assertFalse($response->fake);
        $this->assertSame('US', $response->getCountryCode());
        $this->assertSame('California', $response->getRegion());
        $this->assertSame('Mountain View', $response->getCity());
        $this->assertSame('94043', $response->getZipCode());
        $this->assertSame('37.38605', $response->getLatitude());
        $this->assertSame('-122.08385', $response->getLongitude());
        $this->assertSame('Google LLC', $response->getIsp());
        $this->assertSame('Google LLC', $response->getOrganization());
        $this->assertSame('AS15169 Google LLC', $response->getAs());

        $this->assertCount(1, $fake->history);
        $uri = $fake->history[0]['request']->getUri();
        $this->assertSame('https', $uri->getScheme());
        $this->assertSame('api.ip2location.io', $uri->getHost());
        $this->assertSame(['ip' => '8.8.8.8', 'format' => 'json'], $this->query($fake));
    }

    #[Test]
    public function the_quota_notice_in_a_keyless_answer_is_not_an_error(): void
    {
        $this->fakeService([new Response(200, [], $this->keyless())]);

        $info = $this->lookUp('8.8.8.8');

        $this->assertTrue($info->exists);
        $this->assertSame('US', $info->country_code);
        $this->assertNull($this->storedError());
    }

    #[Test]
    public function a_configured_key_goes_with_the_lookup(): void
    {
        $fake = $this->fakeService([new Response(200, [], $this->keyless())], ' abc123 ');

        $this->service()->get('8.8.8.8');

        $this->assertSame(['ip' => '8.8.8.8', 'format' => 'json', 'key' => 'abc123'], $this->query($fake));
    }

    #[Test]
    public function the_key_is_optional_in_the_admin_settings(): void
    {
        $settings = $this->service()->settings();

        $this->assertArrayHasKey('fof-geoip.services.ip2locationio.access_key', $settings);
        $this->assertFalse($settings['fof-geoip.services.ip2locationio.access_key']['required']);
    }

    #[Test]
    public function an_ipv6_address_is_sent_as_is(): void
    {
        $fake = $this->fakeService([new Response(200, [], str_replace('"8.8.8.8"', '"2001:4860:4860::8888"', $this->keyless()))]);

        $response = $this->service()->get('2001:4860:4860::8888');

        $this->assertSame('2001:4860:4860::8888', $this->query($fake)['ip']);
        $this->assertSame('US', $response->getCountryCode());
    }

    #[Test]
    public function a_private_address_is_answered_without_a_request(): void
    {
        $fake = $this->fakeService([]);

        $info = $this->lookUp('10.0.0.1');

        $this->assertSame('private range', $info->isp);
        $this->assertNull($info->country_code);
        $this->assertCount(0, $fake->history);
    }

    #[Test]
    public function a_reserved_address_is_answered_without_a_request(): void
    {
        $fake = $this->fakeService([]);

        $response = $this->service()->get('::ffff:127.0.0.1');

        $this->assertSame('reserved range', $response->getIsp());
        $this->assertNull($this->service()->lastExchange());
        $this->assertCount(0, $fake->history);
    }

    #[Test]
    public function an_invalid_key_is_reported_and_pauses_lookups(): void
    {
        $this->fakeService([new Response(401, [], '{"error":{"error_code":10000,"error_message":"Invalid API key."}}')], 'wrong');

        $info = $this->lookUp('8.8.8.8');

        $this->assertFalse($info->exists);
        $this->assertSame('Invalid API key.', $this->storedError());
        $this->assertTrue(GeoIP::isPaused('ip2locationio'));
    }

    #[Test]
    public function a_rejected_address_does_not_pause_lookups(): void
    {
        $this->fakeService([new Response(400, [], '{"error":{"error_code":10001,"error_message":"Invalid IP address."}}')]);

        $this->lookUp('8.8.8.8');

        $this->assertSame('Invalid IP address.', $this->storedError());
        $this->assertFalse(GeoIP::isPaused('ip2locationio'));
    }

    #[Test]
    public function a_body_without_an_ip_is_reported_rather_than_crashing(): void
    {
        $this->fakeService([new Response(200, [], '{"country_code":"US"}')]);

        $info = $this->lookUp('8.8.8.8');

        $this->assertFalse($info->exists);
        $this->assertNotNull($this->storedError());
    }

    #[Test]
    public function insufficient_credits_pauses_lookups(): void
    {
        $fake = $this->fakeService([new Response(402, [], '{"error":{"error_code":10006,"error_message":"Insufficient credits."}}')], 'abc123');

        $this->lookUp('8.8.8.8');
        $this->lookUp('8.8.4.4');

        $this->assertCount(1, $fake->history);
        $this->assertSame('Insufficient credits.', $this->storedError());
        $this->assertTrue(GeoIP::isPaused('ip2locationio'));
    }

    #[Test]
    public function a_used_keyless_quota_pauses_lookups_until_the_next_utc_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:00:00', 'UTC'));
        $fake = $this->fakeService([new Response(429, [], '{"error":{"error_code":10007,"error_message":"Daily quota exceeded"}}'), new Response(200, [], $this->keyless())]);

        $this->lookUp('8.8.8.8');
        $this->lookUp('8.8.4.4');

        $this->assertCount(1, $fake->history);
        $this->assertSame('The quota is used up (Daily quota exceeded). Lookups resume at 00:00 UTC, or when the GeoIP settings are saved.', $this->storedError());

        Carbon::setTestNow(Carbon::parse('2026-12-03 23:59:00', 'UTC'));
        $this->assertTrue(GeoIP::isPaused('ip2locationio'));

        Carbon::setTestNow(Carbon::parse('2026-12-04 00:00:01', 'UTC'));
        $this->assertFalse(GeoIP::isPaused('ip2locationio'));
    }

    #[Test]
    public function a_used_free_plan_quota_is_tried_again_at_the_next_utc_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:00:00', 'UTC'));
        $this->fakeService([new Response(429, [], '{"error":{"error_code":10007,"error_message":"Monthly quota exceeded"}}')], 'abc123');

        $this->lookUp('8.8.8.8');

        $this->assertStringContainsString('resets at the start of the next billing cycle', $this->storedError());
        $this->assertStringContainsString('tried again at 00:00 UTC', $this->storedError());

        Carbon::setTestNow(Carbon::parse('2026-12-03 23:59:00', 'UTC'));
        $this->assertTrue(GeoIP::isPaused('ip2locationio'));
    }

    #[Test]
    public function a_burst_limit_with_retry_after_keeps_the_usual_few_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:00:00', 'UTC'));
        $this->fakeService([new Response(429, ['Retry-After' => '2'], '{"error":{"error_code":10007,"error_message":"Too many requests"}}')]);

        $this->lookUp('8.8.8.8');
        $this->assertTrue(GeoIP::isPaused('ip2locationio'));

        Carbon::setTestNow(Carbon::parse('2026-12-03 18:06:00', 'UTC'));
        $this->assertFalse(GeoIP::isPaused('ip2locationio'));
    }

    #[Test]
    public function a_refresh_that_changes_nothing_still_records_when_it_was_looked_up(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00', 'UTC'));
        $this->fakeService([new Response(200, [], $this->keyless()), new Response(200, [], $this->keyless())]);
        $this->lookUp('8.8.8.8');

        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfo('8.8.8.8', refresh: true));

        $this->assertSame('2026-12-03 12:00:00', IPInfo::query()->find('8.8.8.8')->updated_at->toDateTimeString());
    }
}
