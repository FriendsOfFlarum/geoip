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
use FoF\GeoIP\Util\ReservedRange;
use Psr\Http\Message\ResponseInterface;

class IP2LocationIO extends BaseGeoService
{
    protected string $host = 'https://api.ip2location.io';
    protected string $settingPrefix = 'fof-geoip.services.ip2locationio';

    /**
     * Without a key the API answers 1,000 lookups a day per server address. A
     * free key raises that to 50,000 a month, with the same fields.
     */
    protected function requiresApiKey(): bool
    {
        return false;
    }

    /**
     * The key is optional, so the field is declared here rather than derived
     * from requiresApiKey().
     */
    public function settings(): array
    {
        return [
            "{$this->settingPrefix}.access_key" => [
                'type'     => 'text',
                'label'    => 'fof-geoip.admin.settings.access_key_label',
                'help'     => 'fof-geoip.admin.settings.service_ip2locationio_access_key_help',
                'required' => false,
            ],
        ];
    }

    /**
     * Private and reserved addresses are answered here, so they spend none of
     * the daily or monthly allowance.
     */
    public function get(string $ip): ?ServiceResponse
    {
        $range = ReservedRange::of($ip);

        if ($range === null) {
            return parent::get($ip);
        }

        $this->lastExchange = null;

        return (new ServiceResponse($this->host))
            ->setIP($ip)
            ->setIsp($range)
            ->setOrganization($range);
    }

    /**
     * The API takes the key as a query parameter only. The base class redacts
     * it from the logs and from the admin tester.
     */
    protected function buildUrl(string $ip, ?string $apiKey): string
    {
        $query = ['ip' => $ip, 'format' => 'json'];

        if ($apiKey) {
            $query['key'] = $apiKey;
        }

        return '/?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public function isRateLimited(): bool
    {
        return false;
    }

    protected function buildBatchUrl(array $ips, ?string $apiKey): string
    {
        // Not supported by this provider
        return '';
    }

    protected function getRequestOptions(?string $apiKey, ?array $ips = null): array
    {
        return ['http_errors' => false];
    }

    protected function parseResponse(object $body): ServiceResponse
    {
        $as = $this->text($body->as ?? null);
        $asn = $this->text($body->asn ?? null);

        return (new ServiceResponse($this->host))
            ->setIP($body->ip)
            ->setCountryCode($this->text($body->country_code ?? null))
            ->setRegion($this->text($body->region_name ?? null))
            ->setCity($this->text($body->city_name ?? null))
            ->setZipCode($this->text($body->zip_code ?? null))
            ->setLatitude($this->text($body->latitude ?? null))
            ->setLongitude($this->text($body->longitude ?? null))
            ->setIsp($as)
            ->setOrganization($as)
            ->setAs($asn === null ? null : trim("AS{$asn} {$as}"));
    }

    protected function parseBatchResponse(array $body): array
    {
        // Not supported by this provider
        return [];
    }

    protected function handleError(ResponseInterface $response, object $body): ?ServiceResponse
    {
        $message = $body->error->error_message ?? null;

        return GeoIP::setError('ip2locationio', is_string($message) ? $message : json_encode($body));
    }

    protected function hasError(ResponseInterface $response, object $body): bool
    {
        return isset($body->error) || !is_string($body->ip ?? null);
    }

    protected function updateRateLimitsFromResponse(ResponseInterface $response, string $requestType = 'single'): void
    {
    }

    /**
     * The API reports a field it has no value for as null, or as "-" on some
     * plans.
     */
    private function text(mixed $value): ?string
    {
        return $value === null || $value === '' || $value === '-' ? null : (string) $value;
    }
}
