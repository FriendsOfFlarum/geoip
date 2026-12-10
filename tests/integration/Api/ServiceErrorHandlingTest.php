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

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\Services;
use FoF\GeoIP\Command\FetchIPInfo;
use FoF\GeoIP\Command\FetchIPInfoBatch;
use FoF\GeoIP\Command\FetchIPInfoHandler;
use FoF\GeoIP\Jobs\RetrieveIP;
use FoF\GeoIP\Model\IPInfo;
use FoF\GeoIP\Repositories\GeoIPRepository;
use FoF\GeoIP\Tests\fixtures\FakeHttp;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ServiceErrorHandlingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-geoip');

        GeoIP::$forced = null;
        GeoIP::$configured = [];
    }

    /**
     * @param class-string<Services\BaseGeoService> $class
     * @param Response[]                            $responses
     */
    private function fakeService(string $class, string $name, array $responses): Services\BaseGeoService
    {
        $this->setting('fof-geoip.service', $name);
        $this->setting("fof-geoip.services.$name.access_key", 'test-access-key-123');

        $container = $this->app()->getContainer();
        $service = $container->make($class);
        FakeHttp::attach($service, $responses);
        $container->instance($class, $service);

        return $service;
    }

    private function storedError(string $name): ?string
    {
        return $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get("fof-geoip.services.$name.error");
    }

    /**
     * Error responses: a rejected key, a spent quota, an outage.
     *
     * @return array<string, array{class-string, string, int, string, string}>
     */
    public static function rejectedRequests(): array
    {
        return [
            'ipinfo-lite 403'   => [Services\IPInfoLite::class, 'ipinfo-lite', 403, '{"status":403,"error":{"title":"Unknown token","message":"Please ensure you\'ve entered your token correctly."}}', 'entered your token correctly'],
            'ipapi-pro 403'     => [Services\IPApiPro::class, 'ipapi-pro', 403, '{"status":"fail","message":"invalid/expired key"}', 'invalid/expired key'],
            'ipdata 401'        => [Services\IPData::class, 'ipdata', 401, '{"message": "You have not provided a valid API Key."}', 'not provided a valid API Key'],
            'ipdata 403'        => [Services\IPData::class, 'ipdata', 403, '{"message": "You have exceeded your quota."}', 'exceeded your quota'],
            'ipsevenex 401'     => [Services\IPSevenEx::class, 'ipsevenex', 401, '{"data":"Invalid API key"}', 'Invalid API key'],
            'ipapi 429'         => [Services\IPApi::class, 'ipapi', 429, '', '429'],
            'ipapi 302'         => [Services\IPApi::class, 'ipapi', 302, '{"note":"moved"}', 'moved'],
            'ipdata nested'     => [Services\IPData::class, 'ipdata', 403, '{"message":{"detail":"Quota exceeded"}}', 'Quota exceeded'],
            'iplocation 200'    => [Services\IPLocation::class, 'iplocation', 200, '{"ip":"x","response_code":"400","response_message":"Error: Invalid IP Address"}', 'Invalid IP Address'],
            'ipinfo-lite 502'   => [Services\IPInfoLite::class, 'ipinfo-lite', 502, '<html>Bad Gateway</html>', '502'],
            'internetdata 429'  => [Services\InternetData::class, 'internetdata', 429, '{"error":"quota exceeded"}', 'The quota is used up'],
            'internetdata 400'  => [Services\InternetData::class, 'internetdata', 400, '{"error":"not a valid IP address, AS number or domain"}', 'not a valid IP address'],
            'internetdata 200'  => [Services\InternetData::class, 'internetdata', 200, '{"error":"temporarily unavailable"}', 'temporarily unavailable'],
            'ip2locationio 401' => [Services\IP2LocationIO::class, 'ip2locationio', 401, '{"error":{"error_code":10000,"error_message":"Invalid API key."}}', 'Invalid API key.'],
            'ip2locationio 400' => [Services\IP2LocationIO::class, 'ip2locationio', 400, '{"error":{"error_code":10001,"error_message":"Invalid IP address."}}', 'Invalid IP address.'],
        ];
    }

    #[Test]
    #[DataProvider('rejectedRequests')]
    public function a_rejected_request_is_reported_to_the_admin(string $class, string $name, int $status, string $body, string $expected)
    {
        $service = $this->fakeService($class, $name, [new Response($status, [], $body)]);

        $result = $service->get('8.8.8.8');

        $this->assertNotNull($result);
        $this->assertTrue($result->fake);
        $this->assertStringContainsString($expected, $result->getError());
        $this->assertStringContainsString($expected, $this->storedError($name));
    }

    #[Test]
    public function a_successful_response_that_is_not_json_is_an_error_rather_than_a_crash()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', [new Response(200, [], '<html>captive portal</html>')]);

        $result = $service->get('8.8.8.8');

        $this->assertNotNull($result);
        $this->assertTrue($result->fake);
        $this->assertNotNull($this->storedError('ipinfo-lite'));
    }

    #[Test]
    public function a_successful_response_that_is_a_json_array_is_an_error_rather_than_a_crash()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', [new Response(200, [], '[]')]);

        $result = $service->get('8.8.8.8');

        $this->assertNotNull($result);
        $this->assertTrue($result->fake);
        $this->assertNotNull($this->storedError('ipinfo-lite'));
    }

    #[Test]
    public function a_reserved_address_answered_with_an_ipdata_400_is_still_a_result()
    {
        $service = $this->fakeService(Services\IPData::class, 'ipdata', [new Response(400, [], '{"message": "10.0.0.1 is a reserved IP address"}')]);

        $result = $service->get('10.0.0.1');

        $this->assertNotNull($result);
        $this->assertFalse($result->fake);
        $this->assertStringContainsString('reserved IP address', $result->getIsp());
        $this->assertNull($this->storedError('ipdata'));
    }

    #[Test]
    public function a_successful_lookup_sets_no_error()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', [new Response(200, [], json_encode([
            'ip'           => '8.8.8.8',
            'asn'          => 'AS15169',
            'as_name'      => 'Google LLC',
            'as_domain'    => 'google.com',
            'country_code' => 'US',
            'country'      => 'United States',
        ]))]);

        $result = $service->get('8.8.8.8');

        $this->assertFalse($result->fake);
        $this->assertSame('US', $result->getCountryCode());
        $this->assertNull($this->storedError('ipinfo-lite'));
    }

    #[Test]
    public function a_failed_lookup_is_not_stored_as_the_address_record()
    {
        $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', [new Response(429, [], '{"status":429,"error":{"title":"Rate limit","message":"Too many requests"}}')]);

        $info = $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfo('8.8.8.8'));

        $this->assertFalse($info->exists);
        $this->assertNull(IPInfo::query()->where('address', '8.8.8.8')->first());
        $this->assertStringContainsString('Too many requests', $this->storedError('ipinfo-lite'));
    }

    #[Test]
    public function an_error_reported_with_a_200_is_not_stored_as_the_address_record()
    {
        $this->fakeService(Services\IPApi::class, 'ipapi', [new Response(200, [], '{"status":"fail","message":"invalid query"}')]);

        $info = $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfo('8.8.8.8'));

        $this->assertFalse($info->exists);
        $this->assertNull(IPInfo::query()->where('address', '8.8.8.8')->first());
        $this->assertSame('invalid query', $this->storedError('ipapi'));
    }

    #[Test]
    public function a_failed_batch_returns_nothing_rather_than_crashing()
    {
        $service = $this->fakeService(Services\IPApi::class, 'ipapi', [new Response(503, [], 'Service Unavailable')]);

        $this->assertSame([], $service->getBatch(['8.8.8.8', '1.1.1.1']));
    }

    #[Test]
    public function a_batch_answered_with_something_other_than_a_json_array_returns_nothing()
    {
        $service = $this->fakeService(Services\IPApi::class, 'ipapi', [new Response(200, [], '{"status":"fail","message":"invalid query"}')]);

        $this->assertSame([], $service->getBatch(['8.8.8.8', '1.1.1.1']));
    }

    #[Test]
    public function a_failed_batch_is_reported_to_the_admin()
    {
        $service = $this->fakeService(Services\IPApi::class, 'ipapi', [new Response(503, [], 'Service Unavailable')]);

        $service->getBatch(['8.8.8.8']);

        $this->assertStringContainsString('503', $this->storedError('ipapi'));
    }

    #[Test]
    public function a_failed_refresh_keeps_the_stored_record()
    {
        $this->fakeService(Services\IPApi::class, 'ipapi', [new Response(200, [], '{"status":"fail","message":"invalid query"}')]);
        IPInfo::query()->create(['address' => '8.8.8.8', 'country_code' => 'US', 'data_provider' => 'test']);

        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfo('8.8.8.8', refresh: true));

        $stored = IPInfo::query()->where('address', '8.8.8.8')->first();
        $this->assertSame('US', $stored->country_code);
        $this->assertNull($stored->error);
    }

    #[Test]
    public function a_failed_address_is_not_looked_up_again_straight_away()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', []);
        $fake = FakeHttp::attach($service, [new Response(503, [], 'Service Unavailable'), new Response(503, [], 'Service Unavailable')]);
        $bus = $this->app()->getContainer()->make(Dispatcher::class);

        $bus->dispatch(new FetchIPInfo('8.8.8.8'));
        $bus->dispatch(new FetchIPInfo('8.8.8.8'));
        $this->assertCount(1, $fake->history);

        $bus->dispatch(new FetchIPInfo('8.8.8.8', refresh: true));
        $this->assertCount(2, $fake->history);
    }

    #[Test]
    public function the_lookup_job_releases_an_address_whose_lookup_failed()
    {
        $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', [new Response(503, [], 'Service Unavailable')]);
        RetrieveIP::$retrieving = [];

        $this->app()->getContainer()->call([new RetrieveIP('8.8.8.8'), 'handle']);

        $this->assertFalse(RetrieveIP::isRetrieving('8.8.8.8'));
    }

    #[Test]
    public function the_show_endpoint_does_not_retry_a_failed_address_straight_away()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', []);
        $fake = FakeHttp::attach($service, [new Response(503, [], 'Service Unavailable'), new Response(503, [], 'Service Unavailable')]);

        foreach ([1, 2] as $_) {
            $response = $this->send($this->request('GET', '/api/ip_info/8.8.8.8', ['authenticatedAs' => 1]));
            $this->assertSame(200, $response->getStatusCode());
        }

        $this->assertCount(1, $fake->history);
        $this->assertNull(IPInfo::query()->find('8.8.8.8'));
    }

    #[Test]
    public function a_failed_address_is_not_queued_again_straight_away()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', []);
        $fake = FakeHttp::attach($service, [new Response(503, [], 'Service Unavailable'), new Response(503, [], 'Service Unavailable')]);
        $repository = $this->app()->getContainer()->make(GeoIPRepository::class);

        $repository->lookupForAddress('8.8.8.8');
        RetrieveIP::$queued = [];
        $repository->lookupForAddress('8.8.8.8');

        $this->assertCount(1, $fake->history);
    }

    #[Test]
    public function an_unreachable_provider_is_reported_rather_than_raised()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', []);
        $fake = FakeHttp::attach($service, [new ConnectException('cURL error 6', new Request('GET', 'https://api.ipinfo.io'))]);
        RetrieveIP::$retrieving = [];

        $this->app()->getContainer()->call([new RetrieveIP('8.8.8.8'), 'handle']);

        $this->assertFalse(RetrieveIP::isRetrieving('8.8.8.8'));
        $this->assertSame('Could not reach the service', $this->storedError('ipinfo-lite'));
        $this->assertNull(IPInfo::query()->find('8.8.8.8'));
        $this->assertTrue($this->app()->getContainer()->make(Cache::class)->has(FetchIPInfoHandler::cooldownKey('ipinfo-lite', '8.8.8.8')));
        $this->assertCount(1, $fake->history);
    }

    #[Test]
    public function a_lookup_that_throws_still_releases_the_address_and_cools_down()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', []);
        // Not a RuntimeException, which the assertion failure below would also be.
        $fake = FakeHttp::attach($service, [new \LogicException('Unexpected')]);
        RetrieveIP::$retrieving = [];

        try {
            $this->app()->getContainer()->call([new RetrieveIP('8.8.8.8'), 'handle']);
            $this->fail('Expected the failure to propagate');
        } catch (\LogicException) {
        }

        $this->assertFalse(RetrieveIP::isRetrieving('8.8.8.8'));
        $this->assertTrue($this->app()->getContainer()->make(Cache::class)->has(FetchIPInfoHandler::cooldownKey('ipinfo-lite', '8.8.8.8')));
        $this->assertCount(1, $fake->history);
    }

    #[Test]
    public function other_addresses_wait_while_the_service_is_failing()
    {
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', []);
        $fake = FakeHttp::attach($service, [new Response(403, [], '{"error":{"message":"Unknown token"}}'), new Response(403, [], '{"error":{"message":"Unknown token"}}')]);
        $bus = $this->app()->getContainer()->make(Dispatcher::class);

        $bus->dispatch(new FetchIPInfo('8.8.8.8'));
        $bus->dispatch(new FetchIPInfo('1.1.1.1'));
        RetrieveIP::$queued = [];
        $this->app()->getContainer()->make(GeoIPRepository::class)->lookupForAddress('9.9.9.9');

        $this->assertCount(1, $fake->history);
        $this->assertFalse(RetrieveIP::isQueued('9.9.9.9'));
    }

    #[Test]
    public function a_rejection_of_one_address_does_not_hold_back_the_others()
    {
        $service = $this->fakeService(Services\IPLocation::class, 'iplocation', []);
        $fake = FakeHttp::attach($service, [
            new Response(200, [], '{"response_code":"400","response_message":"Invalid IP Address"}'),
            new Response(200, [], '{"response_code":"400","response_message":"Invalid IP Address"}'),
        ]);
        $bus = $this->app()->getContainer()->make(Dispatcher::class);

        $bus->dispatch(new FetchIPInfo('8.8.8.8'));
        $bus->dispatch(new FetchIPInfo('1.1.1.1'));

        $this->assertCount(2, $fake->history);
    }

    #[Test]
    public function an_unreachable_provider_during_a_batch_is_reported_rather_than_raised()
    {
        $service = $this->fakeService(Services\IPApi::class, 'ipapi', []);
        FakeHttp::attach($service, [new ConnectException('cURL error 28', new Request('POST', 'http://ip-api.com/batch'))]);

        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfoBatch(['8.8.8.8', '1.1.1.1']));

        $this->assertSame('Could not reach the service', $this->storedError('ipapi'));
    }

    #[Test]
    public function ipdata_error_responses_leave_its_quota_alone()
    {
        $body = '{"ip":"8.8.8.8","country_code":"US","asn":{"asn":"AS15169","name":"Google"},"carrier":null,"threat":{"is_threat":false,"is_known_abuser":false,"is_known_attacker":false},"count":"10","postal":"","latitude":0,"longitude":0,"city":null,"region":null}';
        $service = $this->fakeService(Services\IPData::class, 'ipdata', []);
        $fake = FakeHttp::attach($service, [
            new Response(400, [], '{"message":"127.0.0.1 is a private IP address"}'),
            new Response(400, [], '{"message":"10.0.0.1 is a private IP address"}'),
            new Response(200, [], $body),
        ]);

        $service->get('127.0.0.1');
        $service->get('10.0.0.1');
        $service->get('8.8.8.8');

        $this->assertCount(3, $fake->history);
    }

    #[Test]
    public function an_error_body_the_key_mask_would_break_is_still_reported()
    {
        $this->setting('fof-geoip.service', 'ipinfo-lite');
        $this->setting('fof-geoip.services.ipinfo-lite.access_key', 'error');

        $container = $this->app()->getContainer();
        $service = $container->make(Services\IPInfoLite::class);
        FakeHttp::attach($service, [new Response(403, [], '{"error":{"message":"Unknown token error"}}')]);

        $result = $service->get('8.8.8.8');

        $this->assertTrue($result->fake);
        $this->assertSame('Unknown token [redacted]', $this->storedError('ipinfo-lite'));
    }

    #[Test]
    public function a_successful_batch_clears_the_admin_error()
    {
        $this->setting('fof-geoip.services.ipapi.error', 'Batch lookup failed (HTTP 503)');
        $this->setting('fof-geoip.services.ipapi.last_error_time', (string) time());
        $service = $this->fakeService(Services\IPApi::class, 'ipapi', [new Response(200, [], '[{"status":"success","query":"8.8.8.8","countryCode":"US","zip":"","lat":0,"lon":0,"isp":"Google","org":"Google","as":"AS15169","mobile":false}]')]);

        $service->getBatch(['8.8.8.8']);

        $this->assertNull($this->storedError('ipapi'));
    }

    #[Test]
    public function a_throttled_single_lookup_records_the_rate_limit()
    {
        $service = $this->fakeService(Services\IPApi::class, 'ipapi', [new Response(429, ['X-Rl' => '0', 'X-Ttl' => '30'], '{"status":"fail","message":"too many requests"}')]);

        $service->get('8.8.8.8');

        $this->assertSame(0, $this->app()->getContainer()->make(Cache::class)->get('fof-geoip.services.ipapi.single'));
    }

    #[Test]
    public function a_successful_lookup_clears_the_admin_error()
    {
        $this->setting('fof-geoip.services.ipinfo-lite.error', 'Unknown token');
        $this->setting('fof-geoip.services.ipinfo-lite.last_error_time', (string) time());
        $service = $this->fakeService(Services\IPInfoLite::class, 'ipinfo-lite', [new Response(200, [], '{"ip":"8.8.8.8","asn":"AS15169","as_name":"Google LLC","as_domain":"google.com","country_code":"US"}')]);

        $service->get('8.8.8.8');

        $this->assertNull($this->storedError('ipinfo-lite'));
    }

    #[Test]
    public function an_unchanged_error_is_not_rewritten_within_a_minute()
    {
        $then = (string) (time() - 30);
        $this->setting('fof-geoip.services.ipapi.error', 'invalid query');
        $this->setting('fof-geoip.services.ipapi.last_error_time', $then);
        $this->app();

        GeoIP::setError('ipapi', 'invalid query');

        $this->assertSame($then, (string) $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get('fof-geoip.services.ipapi.last_error_time'));
    }

    #[Test]
    public function a_changed_error_is_rewritten()
    {
        $this->setting('fof-geoip.services.ipapi.error', 'invalid query');
        $this->setting('fof-geoip.services.ipapi.last_error_time', (string) (time() - 30));
        $this->app();

        GeoIP::setError('ipapi', 'quota exceeded');

        $this->assertSame('quota exceeded', $this->storedError('ipapi'));
    }

    #[Test]
    public function the_migration_removes_stored_failures_only()
    {
        $this->app();
        IPInfo::query()->create(['address' => '8.8.8.8', 'country_code' => 'US', 'data_provider' => 'test']);
        IPInfo::query()->create(['address' => '8.8.4.4', 'error' => 'invalid query', 'data_provider' => 'ipapi']);

        $migration = require __DIR__.'/../../../migrations/2026_12_02_000000_remove_failed_lookups_from_ip_info.php';
        $migration['up']($this->app()->getContainer()->make(ConnectionInterface::class)->getSchemaBuilder());

        $this->assertSame(['8.8.8.8'], IPInfo::query()->pluck('address')->all());
    }
}
