<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Tests\fixtures;

use FoF\GeoIP\Api\Services\BaseGeoService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * Answers a service's requests from canned responses instead of the network,
 * keeping the client configuration the service built.
 */
class FakeHttp
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface, options: array<string, mixed>}> */
    public array $history = [];

    /**
     * @param array<int, Response|\Throwable> $responses
     */
    public static function attach(BaseGeoService $service, array $responses): self
    {
        $fake = new self();

        $property = new \ReflectionProperty(BaseGeoService::class, 'client');
        /** @var Client $original */
        $original = $property->getValue($service);

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($fake->history));

        /** @phpstan-ignore-next-line getConfig() is deprecated but the only way to copy the configuration */
        $config = $original->getConfig();
        $config['handler'] = $stack;

        $property->setValue($service, new Client($config));

        return $fake;
    }
}
