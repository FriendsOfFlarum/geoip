<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Api\Controller;

use Carbon\Carbon;
use Flarum\Http\RequestUtil;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\Services\BaseGeoService;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class TestGeoipController implements RequestHandlerInterface
{
    public function __construct(
        protected GeoIP $geoIP
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $ip = trim(urldecode(Arr::get($request->getQueryParams(), 'ip', '')));

        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return new JsonResponse([
                'errors' => [
                    [
                        'status' => '400',
                        'title'  => 'Bad Request',
                        'detail' => 'Invalid IP address provided',
                    ],
                ],
            ], 400);
        }

        $service = $this->geoIP->getService();
        $serviceName = $this->geoIP->getServiceName();

        if (!$service) {
            return new JsonResponse([
                'errors' => [
                    [
                        'status' => '500',
                        'title'  => 'Internal Server Error',
                        'detail' => 'No GeoIP service configured',
                    ],
                ],
            ], 500);
        }

        // An offline driver performs no HTTP request, so it reports the
        // databases it consulted instead.
        if ($service instanceof \FoF\GeoIP\Concerns\OfflineServiceInterface) {
            return $this->testOfflineService($service, $serviceName, $ip);
        }

        try {
            $startTime = microtime(true);
            $response = $service->get($ip);
            $endTime = microtime(true);

            $rawHttpResponse = $service instanceof BaseGeoService ? ($service->lastExchange() ?? []) : [];

            // The service itself decides which statuses carry a result, such as ipdata's 400 for a reserved address.
            $isSuccess = $response !== null && ($service instanceof BaseGeoService ? !$response->fake : $this->isResponseSuccessful($rawHttpResponse, $response));
            $errorMessage = $isSuccess ? null : $this->getErrorMessage($rawHttpResponse, $response);

            if ($response === null && $errorMessage === null) {
                $errorMessage = $service instanceof BaseGeoService && $rawHttpResponse === []
                    ? 'No request was made: the service has no API key, or its rate limit is used up.'
                    : 'The service returned no result. See the forum log for details.';
            }

            return new JsonResponse([
                'data' => [
                    'type'       => 'geoip-test',
                    'id'         => 'test',
                    'attributes' => [
                        'success'            => $isSuccess,
                        'service'            => $serviceName,
                        'ip'                 => $ip,
                        'response_time_ms'   => round(($endTime - $startTime) * 1000, 2),
                        'processed_response' => $response ? $response->toJSON() : null,
                        'service_response'   => $response ? $response->jsonSerialize() : null,
                        'raw_http_response'  => $rawHttpResponse['body'] ?? null,
                        'response_headers'   => $rawHttpResponse['headers'] ?? [],
                        'http_status_code'   => $rawHttpResponse['status_code'] ?? null,
                        'request_url'        => $rawHttpResponse['url'] ?? null,
                        'request_options'    => $rawHttpResponse['request_options'] ?? null,
                        'error'              => $errorMessage,
                        'timestamp'          => Carbon::now()->toISOString(),
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            return new JsonResponse([
                'data' => [
                    'type'       => 'geoip-test',
                    'id'         => 'test',
                    'attributes' => [
                        'success'    => false,
                        'service'    => $serviceName,
                        'ip'         => $ip,
                        'error'      => $e->getMessage(),
                        'error_code' => $e->getCode(),
                        'timestamp'  => Carbon::now()->toISOString(),
                    ],
                ],
            ]);
        }
    }

    /**
     * Report an offline lookup in terms of what it actually does: which
     * databases are configured, which answered, and what they returned.
     */
    private function testOfflineService(
        \FoF\GeoIP\Concerns\OfflineServiceInterface $service,
        ?string $serviceName,
        string $ip
    ): ResponseInterface {
        $databases = $service->databaseStatus();

        $startTime = microtime(true);
        $response = $service->get($ip);
        $elapsed = round((microtime(true) - $startTime) * 1000, 2);

        $error = null;
        $notice = null;

        if (!$service->isAvailable()) {
            $configured = array_filter($databases, fn (array $db) => $db['configured']);

            $error = $configured === []
                ? 'No databases are configured. Set at least one database path above.'
                : 'No configured database could be opened. See the status of each database above.';
        } elseif ($response === null) {
            // A public address the databases do not cover — worth flagging, as
            // it may mean a stale or wrong edition.
            $error = "No database contains an entry for $ip. The database may be out of date, or of an edition that does not cover this address.";
        } elseif ($response->getCountryCode() === null && $response->getIsp() !== null) {
            // Private and reserved ranges resolved correctly; they simply have
            // no location. The configuration works, so this is a success with
            // an explanation rather than a red failure.
            $notice = "{$ip} is a {$response->getIsp()} address, so it has no geographic location. The lookup itself worked correctly.";
        }

        return new JsonResponse([
            'data' => [
                'type'       => 'geoip-test',
                'id'         => 'test',
                'attributes' => [
                    'success'            => $error === null,
                    'service'            => $serviceName,
                    'ip'                 => $ip,
                    'response_time_ms'   => $elapsed,
                    'processed_response' => $response?->toJSON(),
                    'service_response'   => $response?->jsonSerialize(),
                    'databases'          => $databases,
                    'error'              => $error,
                    'notice'             => $notice,
                    'timestamp'          => Carbon::now()->toISOString(),
                ],
            ],
        ]);
    }

    private function isResponseSuccessful(array $rawHttpResponse, ?\FoF\GeoIP\Api\ServiceResponse $serviceResponse): bool
    {
        // Check HTTP status code first
        $httpStatus = $rawHttpResponse['status_code'] ?? null;
        if ($httpStatus && ($httpStatus < 200 || $httpStatus >= 300)) {
            return false;
        }

        // Check if service response indicates an error
        if ($serviceResponse && $serviceResponse->getError()) {
            return false;
        }

        // Check raw response body for common error indicators
        if (isset($rawHttpResponse['body'])) {
            try {
                $body = json_decode($rawHttpResponse['body'], true);
                if ($body) {
                    if (isset($body['status']) && $body['status'] === 'fail') {
                        return false;
                    }
                    if (isset($body['success']) && $body['success'] === false) {
                        return false;
                    }
                    if (isset($body['error'])) {
                        return false;
                    }
                }
                /** @phpstan-ignore-next-line */
            } catch (\Exception $e) {
                // Ignore JSON parsing errors
            }
        }

        return true;
    }

    private function getErrorMessage(array $rawHttpResponse, ?\FoF\GeoIP\Api\ServiceResponse $serviceResponse): ?string
    {
        // First check service response error
        if ($serviceResponse && $serviceResponse->getError()) {
            return $serviceResponse->getError();
        }

        // Check raw response body for error message
        if (isset($rawHttpResponse['body'])) {
            try {
                $body = json_decode($rawHttpResponse['body'], true);
                if ($body) {
                    if (isset($body['message'])) {
                        return $body['message'];
                    }
                    if (isset($body['error'])) {
                        return is_string($body['error']) ? $body['error'] : json_encode($body['error']);
                    }
                }
            } catch (\Exception $e) {
                // Ignore JSON parsing errors
            }
        }

        // Check HTTP status
        $httpStatus = $rawHttpResponse['status_code'] ?? null;
        if ($httpStatus && ($httpStatus < 200 || $httpStatus >= 300)) {
            return "HTTP Error: {$httpStatus}";
        }

        return null;
    }
}
