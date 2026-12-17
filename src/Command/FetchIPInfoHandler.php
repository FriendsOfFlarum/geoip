<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Command;

use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Concerns\OfflineServiceInterface;
use FoF\GeoIP\Model\IPInfo;
use FoF\GeoIP\Repositories\GeoIPRepository;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Log\LoggerInterface;

class FetchIPInfoHandler
{
    public function __construct(
        protected GeoIP $geoip,
        protected GeoIPRepository $repository,
        protected LoggerInterface $log,
        protected Cache $cache
    ) {
    }

    /**
     * Failures are not stored, so without this every view of the address
     * would ask the provider again.
     */
    public const FAILURE_COOLDOWN = 300;

    /**
     * Per service, so switching to another one is not held back by failures
     * of the last.
     */
    public static function cooldownKey(?string $service, string $ip): string
    {
        return "fof-geoip.failed.$service.$ip";
    }

    public function handle(FetchIPInfo $command): IPInfo
    {
        if (!$this->repository->isValidIP($command->ip)) {
            $this->log->info('Invalid IP address: '.$command->ip);

            return IPInfo::query()->firstOrNew(['address' => $command->ip]);
        }

        $cooldownKey = self::cooldownKey($this->geoip->getServiceName(), $command->ip);

        if (!$command->refresh && ($this->cache->has($cooldownKey) || GeoIP::isPaused($this->geoip->getServiceName()))) {
            return IPInfo::query()->firstOrNew(['address' => $command->ip]);
        }

        $ipInfo = IPInfo::query()->firstOrNew(['address' => $command->ip]);

        if (!$ipInfo->exists || $command->refresh) {
            // A service that is selected but unusable — an offline driver with
            // no readable database — fails for every address alike. Report the
            // configuration fault once rather than logging a lookup failure per
            // address, which buries the real cause and never stops.
            if (!$this->geoip->isAvailable()) {
                $this->log->warning('[fof/geoip] The configured lookup service is not available; check its configuration in the admin panel.');

                return $ipInfo;
            }

            try {
                $response = $this->geoip->get($command->ip);
            } catch (TransferException $e) {
                // An unreachable provider is reported like a rejection, not raised into the request that saved a post.
                $this->log->error('[fof/geoip] '.$e->getMessage());
                $service = (string) $this->geoip->getServiceName();
                GeoIP::pause($service);
                // Without the address and timings, so repeats are recognised as the same error.
                $response = GeoIP::setError($service, 'Could not reach the service');
            } catch (\Throwable $e) {
                $this->coolDown($cooldownKey);

                throw $e;
            }

            if (!$response || $response->fake) {
                $this->log->error("Unable to fetch IP information for IP: {$command->ip}", $response ? $response->toJSON() : []);
                $this->coolDown($cooldownKey);
            }

            if ($response && !$response->fake) {
                $data = $response->toDatabaseAttributes();
                // The address looked up, not whatever the service echoed back.
                $data['address'] = $command->ip;

                $ipInfo = IPInfo::query()->updateOrCreate(
                    ['address' => $command->ip],
                    $data
                );

                // A refresh that found nothing changed saves nothing, so the
                // row is touched to record when it was last looked up, which
                // is what the retention of saved lookups counts from.
                if (!$ipInfo->wasRecentlyCreated && !$ipInfo->wasChanged()) {
                    $ipInfo->touch();
                }
            }
        }

        return $ipInfo;
    }

    /**
     * Only for hosted providers, whose quota it spares. An offline database has
     * none, and one replaced by a wider database should answer straight away.
     */
    protected function coolDown(string $key): void
    {
        if (!$this->geoip->getService() instanceof OfflineServiceInterface) {
            $this->cache->put($key, true, self::FAILURE_COOLDOWN);
        }
    }
}
