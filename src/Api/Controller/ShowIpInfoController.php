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

use Flarum\Api\Controller\AbstractShowController;
use Flarum\Http\AccessToken;
use Flarum\Http\Exception\RouteNotFoundException;
use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\Serializer\BasicIPInfoSerializer;
use FoF\GeoIP\Api\Serializer\IPInfoSerializer;
use FoF\GeoIP\Command\FetchIPInfo;
use FoF\GeoIP\Model\IPInfo;
use FoF\GeoIP\Repositories\GeoIPRepository;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;
use Tobscure\JsonApi\Document;

class ShowIpInfoController extends AbstractShowController
{
    public $serializer = BasicIPInfoSerializer::class;

    public function __construct(
        protected GeoIP $geoIP,
        protected Dispatcher $bus,
        protected SettingsRepositoryInterface $settings,
        protected GeoIPRepository $repository
    ) {
    }

    /**
     * Get the IP information, either from the database or by performing a lookup.
     *
     * @param ServerRequestInterface $request
     * @param Document               $document
     *
     * @return IPInfo
     */
    public function data(ServerRequestInterface $request, Document $document): IPInfo
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        $ip = urldecode(Arr::get($request->getQueryParams(), 'ip'));

        // The id returned is the one on posts, so answering for a guessed address
        // would confirm whose it is to an actor who may not view IP addresses.
        if ($actor->hasPermission('discussion.viewIpsPosts')) {
            $this->serializer = IPInfoSerializer::class;
        } elseif (!$actor->can('fof-geoip.canSeeCountry') || !$this->isShownOnSession($actor, $ip)) {
            throw new PermissionDeniedException();
        }

        if (!$this->repository->isValidIP($ip)) {
            throw new RouteNotFoundException();
        }

        return $this->bus->dispatch(new FetchIPInfo($ip, $actor));
    }

    private function isShownOnSession(User $actor, string $ip): bool
    {
        return AccessToken::query()
            ->whereVisibleTo($actor)
            ->where('last_ip_address', $ip)
            ->exists();
    }
}
