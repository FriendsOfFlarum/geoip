<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Provider;

use Flarum\Foundation\AbstractServiceProvider;
use FoF\GeoIP\Api\IPInfoIdKey;

class IPInfoIdKeyProvider extends AbstractServiceProvider
{
    public function register()
    {
        $this->container->singleton(IPInfoIdKey::class);
    }
}
