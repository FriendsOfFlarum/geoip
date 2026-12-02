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
use FoF\GeoIP\Model\IPInfo;
use FoF\GeoIP\Repositories\GeoIPRepository;
use GuzzleHttp\Exception\TransferException;
use Psr\Log\LoggerInterface;

class FetchIPInfoBatchHandler
{
    public function __construct(
        protected GeoIP $geoip,
        protected GeoIPRepository $repository,
        protected LoggerInterface $log
    ) {
    }

    public function handle(FetchIPInfoBatch $command): \Illuminate\Support\Collection
    {
        // remove any duplicates or invalid addresses from the ips array
        $command->ips = array_unique(array_filter($command->ips, fn ($ip) => $this->repository->isValidIP($ip)));

        // query the IPInfo model for all the ips in the command
        // if the ip doesn't exist, create a new IPInfo model

        $ipInfos = IPInfo::query()->whereIn('address', $command->ips)->get();

        // for any ips that don't exist, create a new IPInfo model, create an array of ips to query and call the getBatch() method

        $ipsToQuery = array_diff($command->ips, $ipInfos->pluck('address')->toArray());

        $service = (string) $this->geoip->getServiceName();

        if (count($ipsToQuery) > 0 && ($command->refresh || !GeoIP::isPaused($service))) {
            try {
                $responses = $this->geoip->getBatch($ipsToQuery);
            } catch (TransferException $e) {
                $this->log->error('[fof/geoip] '.$e->getMessage());
                GeoIP::pause($service);
                GeoIP::setError($service, 'Could not reach the service');
                $responses = [];
            }

            foreach ($responses as $response) {
                $ip = $response->getIP();
                $data = $response->toDatabaseAttributes();
                $data['address'] = $ip;

                $ipInfo = IPInfo::query()->updateOrCreate(
                    ['address' => $ip],
                    $data
                );

                // add the new IPInfo model to the collection
                $ipInfos->push($ipInfo);
            }
        }

        return $ipInfos;
    }
}
