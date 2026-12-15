<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        // Keeps a key a request has already generated and used.
        $schema->getConnection()->table('settings')->insertOrIgnore(['key' => 'fof-geoip.ip_info_id_key', 'value' => bin2hex(random_bytes(32))]);
    },
    'down' => function (Builder $schema) {
        $schema->getConnection()->table('settings')->where('key', 'fof-geoip.ip_info_id_key')->delete();
    },
];
