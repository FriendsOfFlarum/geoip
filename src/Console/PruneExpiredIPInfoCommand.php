<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Console;

use Carbon\Carbon;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Concerns\ExpiresSavedResults;
use FoF\GeoIP\Model\IPInfo;
use Illuminate\Console\Command;

/**
 * Scheduled daily. Only touches rows from services whose terms limit how long
 * results may be kept; rows from every other service are left as they are.
 */
class PruneExpiredIPInfoCommand extends Command
{
    protected $signature = 'fof:geoip:prune';

    protected $description = 'Delete saved lookups older than their service allows them to be kept.';

    public function handle(): int
    {
        foreach (GeoIP::$services as $name => $class) {
            if (!is_a($class, ExpiresSavedResults::class, true)) {
                continue;
            }

            $deleted = IPInfo::query()
                ->where('data_provider', $class::savedDataProvider())
                ->where('updated_at', '<', Carbon::now()->subDays($class::retentionDays()))
                ->delete();

            $this->info("$name: deleted $deleted saved lookups older than {$class::retentionDays()} days.");
        }

        return Command::SUCCESS;
    }
}
