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

use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\ServiceResponse;
use FoF\GeoIP\Concerns\ServiceInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

abstract class BaseGeoService implements ServiceInterface
{
    /**
     * @var Client
     */
    protected $client;

    protected string $host;
    protected string $settingPrefix;
    protected mixed $requestFields;

    protected int $singleLookupsRemaining = 1;
    protected int $batchLookupsRemaining = 1;

    /**
     * @var array{status_code: int, headers: array<string, string[]>, body: string, url: string, request_options: array<string, mixed>}|null
     */
    protected ?array $lastExchange = null;

    public function __construct(protected SettingsRepositoryInterface $settings, protected LoggerInterface $logger, protected Cache $cache, protected UrlGenerator $url)
    {
        $this->client = new Client([
            'base_uri'        => $this->host,
            // Lookups can run inside a page request on the sync queue.
            'connect_timeout' => 5,
            'timeout'         => 10,
            'headers'         => [
                'Accept'     => 'application/json',
                'Origin'     => $this->url->to('forum')->base(),
            ],
        ]);
    }

    /**
     * Requires a prefix of the form "fof-geoip.services.<name>".
     */
    protected function serviceName(): string
    {
        return substr($this->settingPrefix, strrpos($this->settingPrefix, '.') + 1);
    }

    /**
     * The API key, resolved through GeoIP so a value pinned by the Services
     * extender takes precedence over the stored setting.
     */
    protected function apiKey(): ?string
    {
        $apiKey = resolve(GeoIP::class)->config($this->serviceName(), 'access_key');

        // Guard against whitespace pasted in alongside the key.
        return $apiKey === null ? null : (trim($apiKey) ?: null);
    }

    /**
     * The HTTP request and response of the last single lookup, for the admin
     * tester, or null when no response was received.
     *
     * @return array{status_code: int, headers: array<string, string[]>, body: string, url: string, request_options: array<string, mixed>}|null
     */
    public function lastExchange(): ?array
    {
        return $this->lastExchange;
    }

    public function get(string $ip): ?ServiceResponse
    {
        $this->lastExchange = null;
        $apiKey = $this->apiKey();

        if ($this->requiresApiKey() && !$apiKey) {
            $this->logger->error("No API key found for {$this->host}");

            return null;
        }

        if ($this->isRateLimited()) {
            $this->initRateLimitsFromCache();
        }

        /** @phpstan-ignore-next-line */
        if (!$this->isRateLimited() || ($this->isRateLimited() && $this->singleLookupsRemaining > 0)) {
            $url = $this->buildUrl($ip, $apiKey);
            $options = $this->getRequestOptions($apiKey);
            $effectiveUri = null;

            try {
                $response = $this->client->get($url, $options + [
                    'on_stats' => function (TransferStats $stats) use (&$effectiveUri) {
                        $effectiveUri = $stats->getEffectiveUri();
                    },
                ]);
            } catch (TransferException $e) {
                throw new TransferException($this->redactedMessage($e, $apiKey), (int) $e->getCode());
            }

            $status = $response->getStatusCode();
            // Buffered rather than rewound, since a body need not be seekable.
            $contents = (string) $response->getBody();
            $response = $response->withBody(Utils::streamFor($contents));
            $body = json_decode($contents);

            // A key pinned in code is not for the admin to see, so the tester shows none.
            $this->lastExchange = $this->redact([
                'status_code'     => $status,
                'headers'         => $response->getHeaders(),
                'body'            => $contents,
                'url'             => (string) ($effectiveUri ?? $url),
                'request_options' => $options,
            ], $apiKey);

            if ($this->isRateLimited()) {
                $this->updateRateLimitsFromResponse($response);
            }

            if (!is_object($body)) {
                $this->logFailedRequest("Unexpected response from {$this->host}", $status, $contents, $url, $options, $apiKey);

                return GeoIP::setError($this->serviceName(), "Unexpected response (HTTP $status)");
            }

            $failedStatus = ($status < 200 || $status >= 300) && !$this->isResultDespiteStatus($response, $body);

            if ($failedStatus && $this->failsForEveryAddress($status)) {
                GeoIP::pause($this->serviceName());
            }

            if ($failedStatus || $this->hasError($response, $body)) {
                $this->logFailedRequest("Error detected in response from {$this->host}", $status, $contents, $url, $options, $apiKey);

                return $this->handleError($response, $this->redactedBody($contents, $apiKey));
            }

            GeoIP::clearError($this->serviceName());

            return $this->parseResponse($body);
        } else {
            $this->storeForLaterLookup($ip);

            return null;
        }
    }

    protected function requiresApiKey(): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function logFailedRequest(string $message, int $status, string $body, string $url, array $options, #[\SensitiveParameter] ?string $apiKey): void
    {
        $this->logger->error($message, $this->redact([
            'status'         => $status,
            'body'           => $body,
            'requestUrl'     => $url,
            'requestOptions' => $options,
        ], $apiKey));
    }

    /**
     * A rejected key, an exhausted quota or a server error, as opposed to a
     * rejection of the one address asked about.
     */
    protected function failsForEveryAddress(int $status): bool
    {
        return in_array($status, [401, 403, 429], true) || $status >= 500;
    }

    /**
     * The error reaches the admin page, where a key pinned in code must not
     * appear. Masked after decoding, so the mask cannot break the JSON.
     */
    protected function redactedBody(string $contents, #[\SensitiveParameter] ?string $apiKey): object
    {
        $body = json_decode($contents, true);
        $body = json_decode((string) json_encode(is_array($body) ? $this->redact($body, $apiKey) : []));

        return is_object($body) ? $body : (object) $body;
    }

    /**
     * Guzzle's transport errors carry the full request URI. Callers throw a
     * new exception with this message rather than chaining the original, and
     * build it themselves so the key is not among the arguments in its trace.
     */
    protected function redactedMessage(TransferException $e, #[\SensitiveParameter] ?string $apiKey): string
    {
        return $this->redact([$e->getMessage()], $apiKey)[0];
    }

    /**
     * Matched by value, so a key in a header, the path or an echoed error body is caught too.
     *
     * @template T of array
     *
     * @param T $data
     *
     * @return T
     */
    protected function redact(array $data, #[\SensitiveParameter] ?string $apiKey): array
    {
        if ($apiKey === null || $apiKey === '') {
            return $data;
        }

        // A provider may echo the key back inside a JSON body, with its slashes escaped.
        $forms = array_unique([$apiKey, rawurlencode($apiKey), urlencode($apiKey), substr((string) json_encode($apiKey), 1, -1)]);

        array_walk_recursive($data, function (mixed &$value) use ($forms) {
            if (is_string($value)) {
                $value = str_replace($forms, '[redacted]', $value);
            }
        });

        return $data;
    }

    /**
     * An access key field for the services that need one, derived from
     * requiresApiKey() so the two can never disagree.
     */
    public function settings(): array
    {
        if (!$this->requiresApiKey()) {
            return [];
        }

        return [
            "{$this->settingPrefix}.access_key" => [
                'type'     => 'text',
                'label'    => 'fof-geoip.admin.settings.access_key_label',
                'required' => true,
            ],
        ];
    }

    public function batchSupported(): bool
    {
        return false;
    }

    public function getBatch(array $ips): array
    {
        $apiKey = $this->apiKey();

        if ($this->requiresApiKey() && !$apiKey) {
            $this->logger->error("No API key found for {$this->host}");

            return [];
        }

        if ($this->isRateLimited()) {
            $this->initRateLimitsFromCache();
        }

        /** @phpstan-ignore-next-line */
        if (!$this->isRateLimited() || ($this->isRateLimited() && $this->batchLookupsRemaining > 0)) {
            $url = $this->buildBatchUrl($ips, $apiKey);
            $options = $this->getRequestOptions($apiKey, $ips);

            try {
                $response = $this->client->post($url, $options);
            } catch (TransferException $e) {
                throw new TransferException($this->redactedMessage($e, $apiKey), (int) $e->getCode());
            }

            $contents = $response->getBody()->getContents();
            $body = json_decode($contents);

            if ($this->isRateLimited()) {
                $this->updateRateLimitsFromResponse($response, 'batch');
            }

            if ($this->failsForEveryAddress($response->getStatusCode())) {
                GeoIP::pause($this->serviceName());
            }

            if ($response->getStatusCode() !== 200 || !is_array($body)) {
                $this->logFailedRequest("Error detected in response from {$this->host}", $response->getStatusCode(), $contents, $url, $options, $apiKey);
                GeoIP::setError($this->serviceName(), "Batch lookup failed (HTTP {$response->getStatusCode()})");

                return [];
            }

            $results = $this->parseBatchResponse($body);

            if ($results !== []) {
                GeoIP::clearError($this->serviceName());
            }

            return $results;
        } else {
            $this->storeForLaterLookup($ips);

            return [];
        }
    }

    protected function storeForLaterLookup(string|array $ip): void
    {
        // TODO: implement this, and a way to process stored IPs when the rate limit is reset.

        //dd($ip, 'Rate limit reached');
    }

    protected function initRateLimitsFromCache(): void
    {
        $this->singleLookupsRemaining = $this->cache->get("{$this->settingPrefix}.single", $this->singleLookupsRemaining);
        $this->batchLookupsRemaining = $this->cache->get("{$this->settingPrefix}.batch", $this->batchLookupsRemaining);
    }

    abstract public function isRateLimited(): bool;

    abstract protected function updateRateLimitsFromResponse(ResponseInterface $response, string $requestType = 'single'): void;

    abstract protected function buildUrl(string $ip, ?string $apiKey): string;

    abstract protected function buildBatchUrl(array $ips, ?string $apiKey): string;

    abstract protected function getRequestOptions(?string $apiKey, ?array $ips = null): array;

    /**
     * Whether a JSON body sent with a non-2xx status is nevertheless a lookup
     * result, such as a provider answering a reserved address with a 400.
     */
    protected function isResultDespiteStatus(ResponseInterface $response, object $body): bool
    {
        return false;
    }

    /**
     * Called for a JSON object body sent with a 2xx status, or with another
     * status that isResultDespiteStatus() accepts; any other status is an
     * error without asking.
     */
    abstract protected function hasError(ResponseInterface $response, object $body): bool;

    /**
     * Report through {@see GeoIP::setError()}, which is what shows the error
     * on the admin page.
     */
    abstract protected function handleError(ResponseInterface $response, object $body): ?ServiceResponse;

    abstract protected function parseResponse(object $body): ServiceResponse;

    abstract protected function parseBatchResponse(array $body): array;
}
