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
use Flarum\Audit\AuditLog;
use Flarum\Audit\AuditLogger;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\GeoIP\Api\GeoIP;
use FoF\GeoIP\Api\Services\IPInfoLite;
use FoF\GeoIP\Model\IPInfo;
use FoF\GeoIP\Tests\fixtures\FakeHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A lookup spends the forum's quota with the provider.
 */
class ShowIPLookupPermissionTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const OWN_SESSION_IP = '9.9.9.9';
    private const AUDITED_IP = '7.7.7.7';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-audit', 'flarum-messages', 'fof-geoip');

        // Otherwise audit logs its own enabling outside the test transaction.
        AuditLogger::$testMode = true;

        GeoIP::$forced = null;
        GeoIP::$configured = [];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'countryviewer', 'email' => 'cv@example.com', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'moderator', 'email' => 'mod@example.com', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'tagmod', 'email' => 'tagmod@example.com', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'messagemod', 'email' => 'msgmod@example.com', 'is_email_confirmed' => 1],
                ['id' => 7, 'username' => 'sessionmod', 'email' => 'sessmod@example.com', 'is_email_confirmed' => 1],
                ['id' => 8, 'username' => 'auditor', 'email' => 'auditor@example.com', 'is_email_confirmed' => 1],
                ['id' => 9, 'username' => 'limitedauditor', 'email' => 'limited@example.com', 'is_email_confirmed' => 1],
            ],
            'groups' => [
                ['id' => 10, 'name_singular' => 'Country Viewer', 'name_plural' => 'Country Viewers', 'color' => null, 'icon' => null, 'is_hidden' => 0],
                ['id' => 11, 'name_singular' => 'Tag Mod', 'name_plural' => 'Tag Mods', 'color' => null, 'icon' => null, 'is_hidden' => 0],
                ['id' => 12, 'name_singular' => 'Message Mod', 'name_plural' => 'Message Mods', 'color' => null, 'icon' => null, 'is_hidden' => 0],
                ['id' => 13, 'name_singular' => 'Session Mod', 'name_plural' => 'Session Mods', 'color' => null, 'icon' => null, 'is_hidden' => 0],
                ['id' => 14, 'name_singular' => 'Auditor', 'name_plural' => 'Auditors', 'color' => null, 'icon' => null, 'is_hidden' => 0],
                ['id' => 15, 'name_singular' => 'Limited Auditor', 'name_plural' => 'Limited Auditors', 'color' => null, 'icon' => null, 'is_hidden' => 0],
            ],
            'group_permission' => [
                ['group_id' => 10, 'permission' => 'fof-geoip.canSeeCountry'],
                ['group_id' => 4, 'permission' => 'discussion.viewIpsPosts'],
                ['group_id' => 11, 'permission' => 'tag5.discussion.viewIpsPosts'],
                ['group_id' => 12, 'permission' => 'dialog.viewIps'],
                ['group_id' => 13, 'permission' => 'moderateAccessTokens'],
                ['group_id' => 14, 'permission' => 'flarum-audit.view'],
                ['group_id' => 15, 'permission' => 'flarum-audit.viewLimited'],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 10],
                ['user_id' => 4, 'group_id' => 4],
                ['user_id' => 5, 'group_id' => 11],
                ['user_id' => 6, 'group_id' => 12],
                ['user_id' => 7, 'group_id' => 13],
                ['user_id' => 8, 'group_id' => 14],
                ['user_id' => 9, 'group_id' => 15],
            ],
            AccessToken::class => [
                ['id' => 10, 'token' => 'membertoken', 'user_id' => 2, 'last_activity_at' => Carbon::now(), 'type' => 'session', 'last_ip_address' => self::OWN_SESSION_IP],
            ],
            AuditLog::class => [
                ['id' => 1, 'actor_id' => 2, 'client' => 'session', 'ip_address' => self::AUDITED_IP, 'action' => 'cache_cleared', 'created_at' => Carbon::now()->toDateTimeString()],
            ],
            IPInfo::class => [
                ['address' => '1.2.3.4', 'country_code' => 'DE', 'data_provider' => 'test'],
            ],
        ]);

        $this->setting('fof-geoip.service', 'ipinfo-lite');
        $this->setting('fof-geoip.services.ipinfo-lite.access_key', 'key');
    }

    protected function tearDown(): void
    {
        AuditLogger::$testMode = false;

        parent::tearDown();
    }

    private function fakeProvider(): FakeHttp
    {
        $container = $this->app()->getContainer();
        $service = $container->make(IPInfoLite::class);
        $fake = FakeHttp::attach($service, [new Response(200, [], '{"ip":"8.8.8.8","asn":"AS15169","as_name":"Google LLC","as_domain":"google.com","country_code":"US"}')]);
        $container->instance(IPInfoLite::class, $service);

        return $fake;
    }

    private function show(int $userId, string $ip): int
    {
        return $this->send($this->request('GET', '/api/ip_info/'.urlencode($ip), ['authenticatedAs' => $userId]))->getStatusCode();
    }

    /**
     * @return array<string, array{int}>
     */
    public static function actorsNotShownAddresses(): array
    {
        return [
            'member'         => [2],
            'country viewer' => [3],
        ];
    }

    #[Test]
    #[DataProvider('actorsNotShownAddresses')]
    public function an_actor_not_shown_addresses_cannot_start_a_lookup(int $userId)
    {
        $fake = $this->fakeProvider();

        $this->assertSame(403, $this->show($userId, '8.8.8.8'));
        $this->assertCount(0, $fake->history);
        $this->assertNull(IPInfo::query()->find('8.8.8.8'));
    }

    #[Test]
    #[DataProvider('actorsNotShownAddresses')]
    public function an_actor_not_shown_addresses_cannot_probe_stored_records(int $userId)
    {
        $this->fakeProvider();

        $this->assertSame(403, $this->show($userId, '1.2.3.4'));
    }

    #[Test]
    public function a_member_can_look_up_the_address_of_their_own_session()
    {
        $fake = $this->fakeProvider();

        $this->assertSame(200, $this->show(2, self::OWN_SESSION_IP));
        $this->assertCount(1, $fake->history);
    }

    #[Test]
    public function a_member_cannot_look_up_the_address_of_someone_elses_session()
    {
        $fake = $this->fakeProvider();

        $this->assertSame(403, $this->show(3, self::OWN_SESSION_IP));
        $this->assertCount(0, $fake->history);
    }

    #[Test]
    public function a_moderator_of_access_tokens_can_look_up_the_address_of_a_members_session()
    {
        $this->fakeProvider();

        $this->assertSame(200, $this->show(7, self::OWN_SESSION_IP));
        $this->assertSame(403, $this->show(7, '8.8.8.8'));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function ipViewers(): array
    {
        return [
            'moderator'                  => [4],
            'moderator of a single tag'  => [5],
            'moderator of message ips'   => [6],
            'admin'                      => [1],
        ];
    }

    #[Test]
    #[DataProvider('ipViewers')]
    public function an_ip_viewer_can_look_up_any_address(int $userId)
    {
        $fake = $this->fakeProvider();

        $this->assertSame(200, $this->show($userId, '8.8.8.8'));
        $this->assertCount(1, $fake->history);
    }

    #[Test]
    public function an_audit_viewer_can_look_up_an_address_in_the_log()
    {
        $this->fakeProvider();

        $this->assertSame(200, $this->show(8, self::AUDITED_IP));
        $this->assertSame(403, $this->show(8, '8.8.8.8'));
    }

    #[Test]
    public function a_limited_audit_viewer_is_refused_while_the_forum_hides_addresses_from_them()
    {
        $this->fakeProvider();

        $this->assertSame(403, $this->show(9, self::AUDITED_IP));
    }

    #[Test]
    public function a_limited_audit_viewer_can_look_up_an_address_in_the_log_when_the_forum_shows_it()
    {
        $this->setting('flarum-audit.limitedIpAddress', '1');
        $this->fakeProvider();

        $this->assertSame(200, $this->show(9, self::AUDITED_IP));
    }

    #[Test]
    public function a_limited_audit_viewer_is_refused_for_an_entry_hidden_from_them()
    {
        $this->setting('flarum-audit.limitedIpAddress', '1');
        $this->setting('flarum-audit.limitedActions', 'discussion.*');
        $fake = $this->fakeProvider();

        $this->assertSame(403, $this->show(9, self::AUDITED_IP));
        $this->assertCount(0, $fake->history);
    }
}
