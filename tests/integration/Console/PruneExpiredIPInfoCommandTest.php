<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Tests\integration\Console;

use Carbon\Carbon;
use Flarum\Testing\integration\ConsoleTestCase;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Model\IPInfo;
use PHPUnit\Framework\Attributes\Test;

class PruneExpiredIPInfoCommandTest extends ConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-geoip');

        GeoIP::$forced = null;
        GeoIP::$configured = [];

        $old = Carbon::now()->subDays(31)->toDateTimeString();
        $recent = Carbon::now()->subDays(29)->toDateTimeString();

        $this->prepareDatabase([
            IPInfo::class => [
                ['address' => '8.8.8.8', 'country_code' => 'US', 'data_provider' => 'https://api.ip2location.io', 'created_at' => $old, 'updated_at' => $old],
                ['address' => '8.8.4.4', 'country_code' => 'US', 'data_provider' => 'https://api.ip2location.io', 'created_at' => $old, 'updated_at' => $recent],
                ['address' => '1.1.1.1', 'country_code' => 'AU', 'data_provider' => 'http://ip-api.com', 'created_at' => $old, 'updated_at' => $old],
                ['address' => '9.9.9.9', 'country_code' => 'US', 'data_provider' => 'GeoLite2-City', 'created_at' => $old, 'updated_at' => $old],
            ],
        ]);
    }

    #[Test]
    public function it_deletes_only_ip2locationio_rows_older_than_30_days(): void
    {
        $output = $this->runCommand(['command' => 'fof:geoip:prune']);

        $this->assertStringContainsString('ip2locationio: deleted 1 saved lookups older than 30 days.', $output);
        $this->assertNull(IPInfo::query()->find('8.8.8.8'));
        $this->assertNotNull(IPInfo::query()->find('8.8.4.4'));
        $this->assertNotNull(IPInfo::query()->find('1.1.1.1'));
        $this->assertNotNull(IPInfo::query()->find('9.9.9.9'));
    }

    #[Test]
    public function it_applies_after_switching_to_another_service(): void
    {
        $this->setting('fof-geoip.service', 'ipapi');

        $this->runCommand(['command' => 'fof:geoip:prune']);

        $this->assertNull(IPInfo::query()->find('8.8.8.8'));
        $this->assertNotNull(IPInfo::query()->find('1.1.1.1'));
    }
}
