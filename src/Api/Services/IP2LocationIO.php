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
use FoF\GeoIP\Concerns\ExpiresSavedResults;
use FoF\GeoIP\Util\ReservedRange;
use Psr\Http\Message\ResponseInterface;

class IP2LocationIO extends BaseGeoService implements ExpiresSavedResults
{
    public const HOST = 'https://api.ip2location.io';

    protected string $host = self::HOST;
    protected string $settingPrefix = 'fof-geoip.services.ip2locationio';

    /**
     * The terms of service allow API results to be kept for 30 days from the
     * lookup, after which they must be purged or looked up again.
     */
    public static function savedDataProvider(): string
    {
        return self::HOST;
    }

    public static function retentionDays(): int
    {
        return 30;
    }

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
        $as = $this->asName($body);
        $asn = $this->text($body->asn ?? null);

        return (new ServiceResponse($this->host))
            ->setIP($body->ip)
            ->setCountryCode($this->text($body->country_code ?? null))
            ->setRegion($this->text($body->region_name ?? null))
            ->setCity($this->text($body->city_name ?? null))
            ->setZipCode($this->text($body->zip_code ?? null))
            ->setLatitude($this->text($body->latitude ?? null))
            ->setLongitude($this->text($body->longitude ?? null))
            // The Plus and Security plans send the ISP on its own; the other
            // plans only name the network, which stands in for it.
            ->setIsp($this->text($body->isp ?? null) ?? $as)
            ->setOrganization($as)
            ->setAs($asn === null ? null : trim("AS{$asn} {$as}"));
    }

    /**
     * The documented `as` is a string on every plan, and the Security plan
     * adds the details in a separate `as_info` object. An object in `as`
     * itself is read for its name rather than failing the lookup.
     */
    private function asName(object $body): ?string
    {
        $as = $body->as ?? null;

        if (is_object($as)) {
            $as = $as->name ?? $as->as_name ?? null;
        }

        return $this->text($as) ?? $this->text($body->as_info->as_name ?? null);
    }

    protected function parseBatchResponse(array $body): array
    {
        // Not supported by this provider
        return [];
    }

    protected function handleError(ResponseInterface $response, object $body): ?ServiceResponse
    {
        $message = $body->error->error_message ?? null;
        $message = is_string($message) ? $message : json_encode($body);

        // A used quota (error 10007) holds until it resets: at 00:00 UTC
        // without a key, and at the next billing cycle for a Free plan key,
        // whose date the API does not report. Either way, the few minutes the
        // base class has paused for would only repeat a failing request and
        // its logged error, so lookups wait until the next UTC day. For a key
        // that means at most one failing request a day until the quota
        // resets. A 429 with Retry-After is a burst, and keeps the short pause.
        if ($response->getStatusCode() === 429 && !$response->hasHeader('Retry-After')) {
            GeoIP::pause('ip2locationio', $this->secondsUntilNextUtcDay());

            $resets = $this->apiKey() === null
                ? 'Lookups resume at 00:00 UTC'
                : 'A Free plan quota resets at the start of the next billing cycle. Lookups are tried again at 00:00 UTC';

            return GeoIP::setError('ip2locationio', "The quota is used up ({$message}). {$resets}, or when the GeoIP settings are saved.");
        }

        return GeoIP::setError('ip2locationio', $message);
    }

    /**
     * Insufficient credits (HTTP 402, error 10006) fails every address until
     * the account is topped up, like a rejected key.
     */
    protected function failsForEveryAddress(int $status): bool
    {
        return $status === 402 || parent::failsForEveryAddress($status);
    }

    protected function hasError(ResponseInterface $response, object $body): bool
    {
        return isset($body->error) || !is_string($body->ip ?? null);
    }

    protected function updateRateLimitsFromResponse(ResponseInterface $response, string $requestType = 'single'): void
    {
    }

    private function secondsUntilNextUtcDay(): int
    {
        $now = Carbon::now('UTC');

        return $now->copy()->addDay()->startOfDay()->getTimestamp() - $now->getTimestamp();
    }

    /**
     * The API reports a field it has no value for as null, or as "-" on some
     * plans. Anything other than a scalar is not a value this reads.
     */
    private function text(mixed $value): ?string
    {
        return !is_scalar($value) || $value === '' || $value === '-' ? null : (string) $value;
    }
}
