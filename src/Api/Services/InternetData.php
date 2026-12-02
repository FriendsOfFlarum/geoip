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

use Carbon\Carbon;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\ServiceResponse;
use Psr\Http\Message\ResponseInterface;

class InternetData extends BaseGeoService
{
    protected string $host = 'https://api.internetdata.io';
    protected string $settingPrefix = 'fof-geoip.services.internetdata';

    /**
     * Answers without a key: the country, and the ASN number and name. A key
     * is optional and adds the company that holds the network, the city, the
     * region, the postal code and the coordinates.
     */
    protected function requiresApiKey(): bool
    {
        return false;
    }

    /**
     * The access key field is declared here rather than derived from
     * requiresApiKey(), since the key is optional.
     */
    public function settings(): array
    {
        return [
            "{$this->settingPrefix}.access_key" => [
                'type'     => 'text',
                'label'    => 'fof-geoip.admin.settings.access_key_label',
                'help'     => 'fof-geoip.admin.settings.service_internetdata_access_key_help',
                'required' => false,
            ],
        ];
    }

    /**
     * Private and reserved addresses are answered here, so they spend none of
     * the daily allowance.
     */
    public function get(string $ip): ?ServiceResponse
    {
        $range = $this->reservedRange($ip);

        if ($range === null) {
            return parent::get($ip);
        }

        $this->lastExchange = null;

        return $this->rangeResponse($ip, $range);
    }

    protected function buildUrl(string $ip, ?string $apiKey): string
    {
        $ip = urlencode($ip);

        return "/{$ip}";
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
        $options = [];

        $options['http_errors'] = false;

        if ($apiKey) {
            $options['headers']['Authorization'] = "Bearer {$apiKey}";
        }

        return $options;
    }

    protected function parseResponse(object $body): ServiceResponse
    {
        // An address the API calls a bogon answers 200 with every field empty.
        if ($body->is_bogon ?? false) {
            return $this->rangeResponse($body->ip, 'reserved range');
        }

        $location = $body->location ?? null;
        $asn = $body->asn ?? null;
        $company = $body->company ?? null;
        $asName = $this->text($asn->name ?? null);

        // The fields below the country are only present with a key, so each is
        // read as optional.
        return (new ServiceResponse($this->host))
            ->setIP($body->ip)
            ->setCountryCode($this->text($location->country ?? null))
            ->setCity($location->city ?? null)
            ->setRegion($location->region ?? null)
            ->setZipCode($this->text($location->postal_code ?? null))
            ->setLatitude($this->text($location->latitude ?? null))
            ->setLongitude($this->text($location->longitude ?? null))
            ->setIsp($asName)
            ->setOrganization($this->text($company->name ?? null))
            ->setAs(empty($asn->asn) ? null : trim("AS{$asn->asn} {$asName}"));
    }

    protected function parseBatchResponse(array $body): array
    {
        // Not supported by this provider
        return [];
    }

    protected function handleError(ResponseInterface $response, object $body): ?ServiceResponse
    {
        // A capped answer holds only the basics, and storing it would stop the
        // address from ever being looked up in full. The cap holds for every
        // address, so lookups wait for the next day.
        if (($body->cap_reached ?? false) === true) {
            GeoIP::pause('internetdata', $this->secondsUntilNextUtcDay());

            return GeoIP::setError('internetdata', 'The daily allowance is used up, so the answer holds only the country and the network. Full answers resume at 00:00 UTC.');
        }

        // Only the daily limit of a server without a key is answered without Retry-After.
        if ($response->getStatusCode() === 429 && !$response->hasHeader('Retry-After')) {
            GeoIP::pause('internetdata', $this->secondsUntilNextUtcDay());
        }

        $error = $body->error ?? null;

        return GeoIP::setError('internetdata', is_string($error) ? $error : json_encode($body));
    }

    protected function hasError(ResponseInterface $response, object $body): bool
    {
        return isset($body->error) || !is_string($body->ip ?? null) || ($body->cap_reached ?? false) === true;
    }

    protected function updateRateLimitsFromResponse(ResponseInterface $response, string $requestType = 'single'): void
    {
    }

    private function secondsUntilNextUtcDay(): int
    {
        return Carbon::now('UTC')->addDay()->startOfDay()->getTimestamp() - Carbon::now()->getTimestamp();
    }

    /**
     * "private range" or "reserved range", the wording IP-API uses, or null
     * for a public address and for anything that is not an address.
     */
    private function reservedRange(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return null;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false ? 'private range' : 'reserved range';
    }

    /**
     * A record saying what the address is, so it is stored rather than asked
     * about again.
     */
    private function rangeResponse(string $ip, string $range): ServiceResponse
    {
        return (new ServiceResponse($this->host))
            ->setIP($ip)
            ->setIsp($range)
            ->setOrganization($range);
    }

    private function text(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
