<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Util;

class ReservedRange
{
    /**
     * Classify an address that no location can be found for.
     *
     * Returns "private range" or "reserved range", the wording ip-api uses for
     * the same address, so a record looks the same whichever service produced
     * it. Returns null for a public address and for anything that is not an
     * address.
     *
     * An IPv4-mapped address (::ffff:8.8.8.8) is classified by the IPv4 address
     * it carries: PHP counts the whole ::ffff:0:0/96 block as reserved, which
     * would make every client look reserved on a server that reports them in
     * this form.
     */
    public static function of(string $ip): ?string
    {
        // Not an address at all, so nothing to classify.
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $ip = self::mappedIPv4($ip) ?? $ip;

        // Public, routable addresses are neither private nor reserved.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return null;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false ? 'private range' : 'reserved range';
    }

    /**
     * The IPv4 address inside an IPv4-mapped IPv6 address, in any spelling of
     * it (::ffff:8.8.8.8, ::ffff:808:808), or null for any other address.
     */
    private static function mappedIPv4(string $ip): ?string
    {
        $packed = inet_pton($ip);

        if ($packed === false || strlen($packed) !== 16 || !str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return null;
        }

        $ipv4 = inet_ntop(substr($packed, 12));

        return $ipv4 === false ? null : $ipv4;
    }
}
