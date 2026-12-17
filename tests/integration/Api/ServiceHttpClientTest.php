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
use FoF\GeoIP\Api\Services;
use FoF\GeoIP\Tests\fixtures\FakeHttp;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Cache\Repository as Cache;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ServiceHttpClientTest extends TestCase
{
    private const KEY = 'sekret key+0123/456=789';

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

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function keyedServices(): array
    {
        return [
            'ipapi-pro'     => [Services\IPApiPro::class, 'ipapi-pro'],
            'ipdata'        => [Services\IPData::class, 'ipdata'],
            'ipinfo-lite'   => [Services\IPInfoLite::class, 'ipinfo-lite'],
            'ipsevenex'     => [Services\IPSevenEx::class, 'ipsevenex'],
            'ip2locationio' => [Services\IP2LocationIO::class, 'ip2locationio'],
        ];
    }

    /**
     * @param class-string<Services\BaseGeoService> $class
     */
    private function makeService(string $class, string $name, TestHandler $handler): Services\BaseGeoService
    {
        $this->setting("fof-geoip.services.$name.access_key", self::KEY);

        return $this->app()->getContainer()->make($class, [
            'logger' => new Logger('test', [$handler]),
        ]);
    }

    private function assertKeyNotLogged(TestHandler $handler, FakeHttp $fake): void
    {
        $this->assertCount(1, $fake->history);
        $this->assertStringContainsString(rawurlencode(self::KEY), (string) $fake->history[0]['request']->getUri());
        $this->assertNoRecordHasKey($handler);
    }

    private function assertNoRecordHasKey(TestHandler $handler): void
    {
        $this->assertNotEmpty($handler->getRecords(), 'Expected the failed lookup to be logged');

        foreach ($handler->getRecords() as $record) {
            $logged = [$record->message];
            $context = $record->context;
            array_walk_recursive($context, function (mixed $value) use (&$logged) {
                $logged[] = (string) $value;
            });

            foreach ([self::KEY, rawurlencode(self::KEY), urlencode(self::KEY), substr(json_encode(self::KEY), 1, -1)] as $form) {
                $this->assertStringNotContainsString($form, implode("\n", $logged));
            }
        }
    }

    #[Test]
    #[DataProvider('keyedServices')]
    public function a_failed_lookup_does_not_log_the_api_key(string $class, string $name)
    {
        $handler = new TestHandler();
        $service = $this->makeService($class, $name, $handler);
        $fake = FakeHttp::attach($service, [new Response(500, [], '{"message":"Internal error"}')]);

        $service->get('8.8.8.8');

        $this->assertKeyNotLogged($handler, $fake);
    }

    #[Test]
    public function a_failed_lookup_does_not_log_a_key_sent_in_a_header()
    {
        $handler = new TestHandler();
        $service = $this->makeService(Services\InternetData::class, 'internetdata', $handler);
        $fake = FakeHttp::attach($service, [new Response(500, [], '{"error":"Internal error"}')]);

        $service->get('8.8.8.8');

        $this->assertCount(1, $fake->history);
        $this->assertSame('Bearer '.self::KEY, $fake->history[0]['request']->getHeaderLine('Authorization'));
        $this->assertStringNotContainsString(rawurlencode(self::KEY), (string) $fake->history[0]['request']->getUri());
        $this->assertNoRecordHasKey($handler);
    }

    #[Test]
    public function a_key_the_provider_echoes_in_json_is_not_logged()
    {
        $handler = new TestHandler();
        $service = $this->makeService(Services\IPInfoLite::class, 'ipinfo-lite', $handler);
        $fake = FakeHttp::attach($service, [new Response(403, [], json_encode(['error' => 'Unknown token '.self::KEY]))]);

        $service->get('8.8.8.8');

        $this->assertKeyNotLogged($handler, $fake);
    }

    #[Test]
    public function a_failed_batch_lookup_does_not_log_the_api_key()
    {
        $handler = new TestHandler();
        $service = $this->makeService(Services\IPApiPro::class, 'ipapi-pro', $handler);
        $fake = FakeHttp::attach($service, [new Response(500, [], '[]')]);

        $this->assertSame([], $service->getBatch(['8.8.8.8', '1.1.1.1']));
        $this->assertKeyNotLogged($handler, $fake);
    }

    #[Test]
    public function a_throttled_batch_still_records_the_rate_limit()
    {
        $service = $this->app()->getContainer()->make(Services\IPApi::class);
        FakeHttp::attach($service, [new Response(429, ['X-Rl' => '0', 'X-Ttl' => '30'], '')]);

        $this->assertSame([], $service->getBatch(['8.8.8.8', '1.1.1.1']));
        $this->assertSame(0, $this->app()->getContainer()->make(Cache::class)->get('fof-geoip.services.ipapi.batch'));
    }

    #[Test]
    #[DataProvider('keyedServices')]
    public function a_connection_failure_does_not_carry_the_api_key(string $class, string $name)
    {
        // Show string arguments in traces, as php.ini-development does.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $maxLength = ini_set('zend.exception_string_param_max_len', '1000');

        $service = $this->makeService($class, $name, new TestHandler());
        $uri = 'https://example.test/lookup?key='.rawurlencode(self::KEY);
        $fake = FakeHttp::attach($service, [
            new ConnectException("cURL error 60: SSL certificate problem for $uri", new Request('GET', $uri)),
        ]);

        try {
            $service->get('8.8.8.8');
            $this->fail('Expected the transport failure to propagate');
        } catch (TransferException $e) {
            $this->assertStringContainsString('cURL error 60', $e->getMessage());
            $this->assertStringNotContainsString(rawurlencode(self::KEY), $e->getMessage());
            $this->assertStringNotContainsString(self::KEY, (string) $e);
            $this->assertNull($e->getPrevious());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', (string) $maxLength);
        }

        $this->assertCount(1, $fake->history);
    }

    #[Test]
    public function a_key_pinned_in_code_is_not_logged_either()
    {
        GeoIP::configure('ipinfo-lite', ['access_key' => self::KEY]);

        $handler = new TestHandler();
        $service = $this->app()->getContainer()->make(Services\IPInfoLite::class, [
            'logger' => new Logger('test', [$handler]),
        ]);
        $fake = FakeHttp::attach($service, [new Response(403, [], '{"error":"invalid token '.self::KEY.'"}')]);

        $service->get('8.8.8.8');

        $this->assertKeyNotLogged($handler, $fake);
    }

    #[Test]
    #[DataProvider('keyedServices')]
    public function requests_verify_tls_certificates(string $class, string $name)
    {
        $service = $this->makeService($class, $name, new TestHandler());
        $fake = FakeHttp::attach($service, [new Response(500)]);

        $service->get('8.8.8.8');

        $this->assertCount(1, $fake->history);
        $this->assertNotFalse($fake->history[0]['options']['verify'] ?? true);
    }
}
