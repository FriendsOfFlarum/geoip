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

use Flarum\Testing\integration\TestCase;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\Services\IPInfoLite;
use FoF\GeoIP\Tests\fixtures\FakeHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;

class TestGeoipEffectiveKeyTest extends TestCase
{
    private const LOOKUP = '{"ip":"8.8.8.8","asn":"AS15169","as_name":"Google LLC","as_domain":"google.com","country_code":"US","country":"United States"}';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-geoip');

        GeoIP::$forced = null;
        GeoIP::$configured = [];
    }

    protected function tearDown(): void
    {
        GeoIP::$configured = [];

        parent::tearDown();
    }

    private function fakeIPInfoLite(): FakeHttp
    {
        $container = $this->app()->getContainer();
        $service = $container->make(IPInfoLite::class);
        $fake = FakeHttp::attach($service, [new Response(200, [], self::LOOKUP), new Response(200, [], self::LOOKUP)]);
        $container->instance(IPInfoLite::class, $service);

        return $fake;
    }

    /**
     * @return array<string, mixed>
     */
    private function runTest(): array
    {
        $response = $this->send(
            $this->request('GET', '/api/geoip/test', ['authenticatedAs' => 1])
                ->withQueryParams(['ip' => '8.8.8.8'])
        );

        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    #[Test]
    public function the_tester_uses_a_key_pinned_in_code()
    {
        $this->setting('fof-geoip.service', 'ipinfo-lite');
        $this->setting('fof-geoip.services.ipinfo-lite.access_key', 'stale-setting-key');
        GeoIP::configure('ipinfo-lite', ['access_key' => 'pinned-key']);

        $fake = $this->fakeIPInfoLite();
        $attributes = $this->runTest();

        $this->assertNotEmpty($fake->history);

        foreach ($fake->history as $exchange) {
            $this->assertStringContainsString('token=pinned-key', $exchange['request']->getUri()->getQuery());
        }

        $this->assertTrue($attributes['success']);
        $this->assertStringNotContainsString('pinned-key', json_encode($attributes));
    }

    #[Test]
    public function the_tester_sends_one_request()
    {
        $this->setting('fof-geoip.service', 'ipinfo-lite');
        $this->setting('fof-geoip.services.ipinfo-lite.access_key', 'setting-key');

        $fake = $this->fakeIPInfoLite();
        $attributes = $this->runTest();

        $this->assertCount(1, $fake->history);
        $this->assertTrue($attributes['success']);
        $this->assertSame(200, $attributes['http_status_code']);
        $this->assertSame(self::LOOKUP, $attributes['raw_http_response']);
        $this->assertSame('US', $attributes['processed_response']['country_code']);
    }

    #[Test]
    public function the_tester_reports_a_lookup_that_made_no_request_as_a_failure()
    {
        $this->setting('fof-geoip.service', 'ipinfo-lite');

        $fake = $this->fakeIPInfoLite();
        $attributes = $this->runTest();

        $this->assertCount(0, $fake->history);
        $this->assertFalse($attributes['success']);
        $this->assertStringStartsWith('No request was made', $attributes['error']);
        $this->assertNull($attributes['http_status_code']);
    }

    #[Test]
    public function a_key_the_provider_echoes_in_json_is_masked()
    {
        $key = 'pinned/key+1';
        $this->setting('fof-geoip.service', 'ipinfo-lite');
        GeoIP::configure('ipinfo-lite', ['access_key' => $key]);

        $container = $this->app()->getContainer();
        $service = $container->make(IPInfoLite::class);
        FakeHttp::attach($service, [new Response(403, [], json_encode(['error' => "Unknown token $key"]))]);
        $container->instance(IPInfoLite::class, $service);

        $attributes = $this->runTest();

        $this->assertSame(403, $attributes['http_status_code']);
        $this->assertStringNotContainsString('pinned', json_encode($attributes));
        $this->assertStringNotContainsString('pinned', (string) $attributes['error']);
    }

    #[Test]
    public function the_tester_reports_a_rejected_request_with_its_exchange()
    {
        $this->setting('fof-geoip.service', 'ipinfo-lite');
        $this->setting('fof-geoip.services.ipinfo-lite.access_key', 'setting-key');

        $container = $this->app()->getContainer();
        $service = $container->make(IPInfoLite::class);
        $body = '{"status":403,"error":{"title":"Unknown token","message":"Bad token"}}';
        FakeHttp::attach($service, [new Response(403, [], $body)]);
        $container->instance(IPInfoLite::class, $service);

        $attributes = $this->runTest();

        $this->assertFalse($attributes['success']);
        $this->assertSame(403, $attributes['http_status_code']);
        $this->assertSame($body, $attributes['raw_http_response']);
        $this->assertStringContainsString('https://api.ipinfo.io/lite/8.8.8.8', $attributes['request_url']);
        $this->assertStringNotContainsString('setting-key', json_encode($attributes));
    }

    #[Test]
    public function a_status_the_service_accepts_as_a_result_is_a_success()
    {
        $this->setting('fof-geoip.service', 'ipdata');
        $this->setting('fof-geoip.services.ipdata.access_key', 'setting-key');

        $container = $this->app()->getContainer();
        $service = $container->make(\FoF\GeoIP\Api\Services\IPData::class);
        FakeHttp::attach($service, [new Response(400, [], '{"message":"8.8.8.8 is a reserved IP address."}')]);
        $container->instance(\FoF\GeoIP\Api\Services\IPData::class, $service);

        $attributes = $this->runTest();

        $this->assertTrue($attributes['success']);
        $this->assertNull($attributes['error']);
        $this->assertSame(400, $attributes['http_status_code']);
    }
}
