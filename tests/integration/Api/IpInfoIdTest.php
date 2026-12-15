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

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use FoF\GeoIP\Api\IPInfoIdKey;

class IpInfoIdTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const IP = '5.6.7.8';

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-geoip');
        $this->setting('fof-geoip.showFlag', true);

        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            'users' => [
                ['preferences' => json_encode(['showIPCountry' => true])] + $this->normalUser(),
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'IDs', 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => $now, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>post</p></t>', 'ip_address' => self::IP],
            ],
            'ip_info' => [
                ['address' => self::IP, 'country_code' => 'FR', 'data_provider' => 'test', 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
    }

    private function idShownToGuest(): string
    {
        $response = $this->send($this->request('GET', '/api/posts/1'));

        $this->assertSame(200, $response->getStatusCode());

        $records = array_values(array_filter(
            json_decode((string) $response->getBody(), true)['included'] ?? [],
            fn (array $resource) => $resource['type'] === 'ip_info'
        ));

        $this->assertCount(1, $records);
        $this->assertSame(['countryCode' => 'FR'], $records[0]['attributes']);

        return $records[0]['id'];
    }

    private function storedKey(): ?string
    {
        return $this->database()->table('settings')->where('key', IPInfoIdKey::SETTING)->value('value');
    }

    /**
     * @test
     */
    public function the_id_a_guest_receives_does_not_give_the_address_away()
    {
        $id = $this->idShownToGuest();

        // Every IPv4 address can be hashed offline, so an unkeyed digest of
        // the address is as good as the address itself.
        $this->assertNotSame(hash('sha256', self::IP), $id);
        $this->assertStringNotContainsString(self::IP, $id);
        $this->assertSame($id, $this->idShownToGuest(), 'The id must be stable for the store to key records by it');
    }

    /**
     * @test
     */
    public function a_key_another_process_stored_is_used_rather_than_replaced()
    {
        $this->setting(IPInfoIdKey::SETTING, '');
        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get(IPInfoIdKey::SETTING);
        $this->database()->table('settings')->where('key', IPInfoIdKey::SETTING)->update(['value' => 'other-process-key']);

        $this->assertSame(hash_hmac('sha256', self::IP, 'other-process-key'), $this->idShownToGuest());
        $this->assertSame('other-process-key', $this->storedKey());
    }

    /**
     * @test
     */
    public function the_admin_payload_does_not_carry_the_id_key()
    {
        $this->setting(IPInfoIdKey::SETTING, 'admin-payload-key');

        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('admin-payload-key', (string) $response->getBody());
    }

    /**
     * @test
     */
    public function the_migration_keeps_a_key_that_is_already_stored()
    {
        $this->setting(IPInfoIdKey::SETTING, 'key-in-use');
        $this->app();

        $migration = require __DIR__.'/../../../migrations/2026_12_02_000000_add_ip_info_id_key.php';
        $migration['up']($this->database()->getSchemaBuilder());

        $this->assertSame('key-in-use', $this->storedKey());
    }

    /**
     * @test
     */
    public function the_migration_stores_a_key_when_there_is_none()
    {
        $this->app();
        $this->database()->table('settings')->where('key', IPInfoIdKey::SETTING)->delete();

        $migration = require __DIR__.'/../../../migrations/2026_12_02_000000_add_ip_info_id_key.php';
        $migration['up']($this->database()->getSchemaBuilder());

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $this->storedKey());
    }

    /**
     * @test
     */
    public function a_missing_key_is_created_and_stored()
    {
        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->delete(IPInfoIdKey::SETTING);

        $id = $this->idShownToGuest();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $this->storedKey());
        $this->assertSame(hash_hmac('sha256', self::IP, $this->storedKey()), $id);
    }

    /**
     * @test
     */
    public function a_missing_key_is_created_once_for_all_the_records_in_a_response()
    {
        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            'posts' => [
                ['id' => 2, 'discussion_id' => 1, 'number' => 2, 'created_at' => $now, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>post</p></t>', 'ip_address' => '5.6.7.9'],
            ],
            'ip_info' => [
                ['address' => '5.6.7.9', 'country_code' => 'FR', 'data_provider' => 'test', 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->delete(IPInfoIdKey::SETTING);
        $this->database()->enableQueryLog();

        $response = $this->send($this->request('GET', '/api/posts'));

        $included = json_decode((string) $response->getBody(), true)['included'];
        $this->assertCount(2, array_filter($included, fn (array $resource) => $resource['type'] === 'ip_info'));
        $this->assertCount(1, array_filter(
            $this->database()->getQueryLog(),
            fn (array $entry) => str_starts_with($entry['query'], 'insert') && in_array(IPInfoIdKey::SETTING, $entry['bindings'], true)
        ));
    }
}
