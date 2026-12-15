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

use Flarum\Post\CommentPost;
use Flarum\Testing\integration\TestCase;
use FoF\GeoIP\Api\ServiceResponse;
use FoF\GeoIP\Api\Services\IPApi;
use FoF\GeoIP\Command\FetchIPInfo;
use FoF\GeoIP\Concerns\ServiceInterface;
use FoF\GeoIP\Jobs\RetrieveIP;
use FoF\GeoIP\Repositories\GeoIPRepository;
use Illuminate\Contracts\Bus\Dispatcher;

class InvalidAddressLookupTest extends TestCase
{
    private ServiceInterface $provider;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-geoip');
        $this->setting('fof-geoip.service', 'ipapi');

        $this->provider = new class() implements ServiceInterface {
            public array $asked = [];

            public function get(string $ip): ?ServiceResponse
            {
                $this->asked[] = $ip;

                return (new ServiceResponse('test'))->setIP($ip)->setCountryCode('FR');
            }

            public function getBatch(array $ips)
            {
                return [];
            }

            public function batchSupported(): bool
            {
                return false;
            }
        };

        $this->app()->getContainer()->instance(IPApi::class, $this->provider);
    }

    public function invalidAddresses(): array
    {
        return [
            'another path' => ['/example.com/'],
            'a hostname'   => ['example.com'],
            'a query'      => ['1.2.3.4?x=1'],
            'empty'        => [''],
        ];
    }

    /**
     * @test
     *
     * @dataProvider invalidAddresses
     */
    public function an_invalid_address_never_reaches_the_provider(string $address)
    {
        $record = $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfo($address, null, true));

        $this->assertSame([], $this->provider->asked);
        $this->assertFalse($record->exists);
        $this->assertSame($address, $record->address);
    }

    /**
     * @test
     */
    public function a_valid_address_is_looked_up_and_stored()
    {
        $record = $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new FetchIPInfo('2001:db8::1'));

        $this->assertSame(['2001:db8::1'], $this->provider->asked);
        $this->assertTrue($record->exists);
        $this->assertSame('2001:db8::1', $record->address);
    }

    /**
     * @test
     */
    public function the_endpoint_does_not_find_an_invalid_address()
    {
        $response = $this->send(
            $this->request('GET', '/api/ip_info/%2Fexample.com%2F', ['authenticatedAs' => 1])
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->provider->asked);
    }

    /**
     * @test
     */
    public function the_first_lookup_returns_the_same_id_as_later_ones()
    {
        $id = fn () => json_decode((string) $this->send(
            $this->request('GET', '/api/ip_info/8.8.4.4', ['authenticatedAs' => 1])
        )->getBody(), true)['data']['id'];

        $first = $id();

        $this->assertSame(['8.8.4.4'], $this->provider->asked);
        $this->assertSame($first, $id());
    }

    /**
     * @test
     */
    public function viewing_a_post_with_an_invalid_address_queues_no_lookup()
    {
        $queued = count(RetrieveIP::$queued);

        $record = $this->app()->getContainer()->make(GeoIPRepository::class)
            ->retrieveForPost((new CommentPost())->forceFill(['ip_address' => 'unknown']));

        $this->assertNull($record);
        $this->assertCount($queued, RetrieveIP::$queued);
    }
}
