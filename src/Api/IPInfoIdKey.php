<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Api;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * The key ip_info ids are derived with. Keyed because there are few enough IPv4
 * addresses to hash every one of them, so an unkeyed digest of the address
 * would give it away to anyone shown only the country.
 *
 * Bound as a singleton: a serializer is made per record.
 */
class IPInfoIdKey
{
    public const SETTING = 'fof-geoip.ip_info_id_key';

    protected ?string $key = null;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected ConnectionInterface $db
    ) {
    }

    public function get(): string
    {
        return $this->key ??= $this->settings->get(self::SETTING) ?: $this->create();
    }

    protected function create(): string
    {
        // Written only if absent and read back, so concurrent processes, and
        // ones whose settings cache predates the migration, agree on one key.
        $settings = fn () => $this->db->table('settings')->where('key', self::SETTING);
        $fresh = bin2hex(random_bytes(32));

        $settings()->where(fn ($query) => $query->whereNull('value')->orWhere('value', ''))->update(['value' => $fresh]);
        $this->db->table('settings')->insertOrIgnore(['key' => self::SETTING, 'value' => $fresh]);

        // From the primary, which a read replica may not have caught up with.
        return (string) $settings()->useWritePdo()->value('value');
    }
}
