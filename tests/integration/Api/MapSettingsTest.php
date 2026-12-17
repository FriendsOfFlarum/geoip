<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Tests\integration\Api;

use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class MapSettingsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-geoip');
    }

    public static function templates(): array
    {
        return [
            'default'                    => ['', 204],
            'same-origin path'           => [' /tiles/{z}/{x}/{y}.png ', 204],
            'absolute with placeholders' => ['https://{s}.example.org/{z}/{x}/{-y}{r}.png', 204],
            'missing coordinate'         => ['/tiles/{z}/{x}.png', 422],
            'unsupported placeholder'    => ['/tiles/{z}/{x}/{y}/{region}.png', 422],
            'fragment coordinates'       => ['/tiles.png#{z}/{x}/{y}', 422],
            'network path'               => ['//example.org/{z}/{x}/{y}.png', 422],
            'non-string'                 => [[], 422],
        ];
    }

    #[Test]
    #[DataProvider('templates')]
    public function validates_tile_templates_on_save(mixed $template, int $status): void
    {
        $response = $this->send($this->request('POST', '/api/settings', [
            'authenticatedAs' => 1,
            'json'            => ['fof-geoip.tileUrl' => $template],
        ]));

        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        if ($status === 204) {
            $stored = $this->database()->table('settings')->where('key', 'fof-geoip.tileUrl')->value('value');
            $this->assertSame(trim($template), $stored);
        }
    }

    #[Test]
    public function only_ip_viewers_receive_tile_settings(): void
    {
        $this->setting('fof-geoip.tileUrl', '/tiles/{z}/{x}/{y}.png');
        $this->setting('fof-geoip.tileAttribution', 'Example Maps');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'mod@example.test', 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'fof-geoip.canSeeCountry'],
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'discussion.viewIpsPosts'],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
            ],
        ]);

        foreach ([null, 2] as $actorId) {
            $attributes = $this->forumAttributes($actorId);
            $this->assertArrayNotHasKey('geoipTileUrl', $attributes);
            $this->assertArrayNotHasKey('geoipTileAttribution', $attributes);
        }

        foreach ([1, 3] as $actorId) {
            $attributes = $this->forumAttributes($actorId);
            $this->assertSame('/tiles/{z}/{x}/{y}.png', $attributes['geoipTileUrl']);
            $this->assertSame('Example Maps', $attributes['geoipTileAttribution']);
        }
    }

    #[Test]
    public function trims_attribution_on_save(): void
    {
        $response = $this->send($this->request('POST', '/api/settings', [
            'authenticatedAs' => 1,
            'json'            => ['fof-geoip.tileAttribution' => ' Example Maps '],
        ]));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $stored = $this->database()->table('settings')->where('key', 'fof-geoip.tileAttribution')->value('value');
        $this->assertSame('Example Maps', $stored);
    }

    private function forumAttributes(?int $actorId): array
    {
        $response = $this->send($this->request('GET', '/api', ['authenticatedAs' => $actorId]));
        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }
}
