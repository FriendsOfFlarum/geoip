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

// Rows with an error are failed lookups; removing them lets the addresses be
// looked up again.
return [
    'up' => function (Builder $schema) {
        $schema->getConnection()
            ->table('ip_info')
            ->whereNotNull('error')
            ->delete();
    },
    'down' => function (Builder $schema) {
        //
    },
];
