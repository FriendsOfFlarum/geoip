<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Concerns;

/**
 * For a service whose terms limit how long its results may be kept. Its saved
 * rows are found by the data provider they carry, so they expire even after
 * the forum has switched to another service.
 */
interface ExpiresSavedResults
{
    /**
     * The data_provider value of the rows this service saves.
     */
    public static function savedDataProvider(): string;

    /**
     * Days a row may be kept after its lookup. Older rows are deleted, and the
     * address is looked up again, with the service then in use, when it is
     * next needed.
     */
    public static function retentionDays(): int;
}
