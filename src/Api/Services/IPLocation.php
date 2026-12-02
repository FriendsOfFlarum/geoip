<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Api\Services;

use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\ServiceResponse;
use Psr\Http\Message\ResponseInterface;

class IPLocation extends BaseGeoService
{
    protected string $host = 'https://api.iplocation.net';
    protected string $settingPrefix = 'fof-geoip.services.iplocation';

    protected function updateRateLimitsFromResponse(ResponseInterface $response, string $requestType = 'single'): void
    {
        // Not required for this provider.
    }

    protected function buildUrl(string $ip, ?string $apiKey): string
    {
        return "/?ip={$ip}";
    }

    protected function buildBatchUrl(array $ips, ?string $apiKey): string
    {
        // Not supported by this provider
        return '';
    }

    protected function getRequestOptions(?string $apiKey, ?array $ips = null): array
    {
        return [
            'http_errors' => false,
            'delay'       => 100,
            'retries'     => 3,
        ];
    }

    protected function requiresApiKey(): bool
    {
        return false;
    }

    public function isRateLimited(): bool
    {
        return false;
    }

    protected function hasError(ResponseInterface $response, mixed $body): bool
    {
        return ($body->response_code ?? null) !== '200';
    }

    protected function handleError(ResponseInterface $response, object $body): ?ServiceResponse
    {
        $code = $body->response_code ?? null;
        $message = $body->response_message ?? '';

        return GeoIP::setError('iplocation', is_scalar($code) && is_scalar($message) ? trim("$code $message") : $body);
    }

    protected function parseResponse(object $body): ServiceResponse
    {
        return (new ServiceResponse($this->host))
            ->setCountryCode($body->country_code2)
            ->setIsp($body->isp);
    }

    protected function parseBatchResponse(array $body): array
    {
        // Not supported by this provider
        return [];
    }
}
