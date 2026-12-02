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

    public function __construct(protected SettingsRepositoryInterface $settings, protected LoggerInterface $logger, protected Cache $cache, protected UrlGenerator $url)
    {
        $this->client = new Client([
            'base_uri' => $this->host,
            'headers'  => [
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

    public function get(string $ip): ?ServiceResponse
    {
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
            try {
                $response = $this->client->get($url, $options);
            } catch (TransferException $e) {
                throw new TransferException($this->redactedMessage($e, $apiKey), (int) $e->getCode());
            }

            $status = $response->getStatusCode();
            $contents = $response->getBody()->getContents();
            $body = json_decode($contents);

            if ($status === 200 && $this->isRateLimited()) {
                $this->updateRateLimitsFromResponse($response);
            }

            if (!is_object($body)) {
                $this->logFailedRequest("Unexpected response from {$this->host}", $status, $contents, $url, $options, $apiKey);

                return GeoIP::setError($this->serviceName(), "Unexpected response (HTTP $status)");
            }

            $failedStatus = ($status < 200 || $status >= 300) && !$this->isResultDespiteStatus($response, $body);

            if ($failedStatus || $this->hasError($response, $body)) {
                $this->logFailedRequest("Error detected in response from {$this->host}", $status, $contents, $url, $options, $apiKey);

                return $this->handleError($response, $body);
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
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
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

            if ($response->getStatusCode() !== 200 || !is_array($body)) {
                $this->logFailedRequest("Error detected in response from {$this->host}", $response->getStatusCode(), $contents, $url, $options, $apiKey);
                GeoIP::setError($this->serviceName(), "Batch lookup failed (HTTP {$response->getStatusCode()})");

                return [];
            }

            return $this->parseBatchResponse($body);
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
