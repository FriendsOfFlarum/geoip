<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Listeners;

use Flarum\Settings\Event\Deserializing;
use FoF\GeoIP\Api\Resource\IPInfoResource;

/**
 * Anyone holding the key can test guessed addresses against the ids guests see.
 */
class RemoveIdKeyFromAdminPayload
{
    public function handle(Deserializing $event): void
    {
        unset($event->settings[IPInfoResource::ID_KEY_SETTING]);
    }
}
