<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Audit\AuditLog;
use Flarum\Extension\ExtensionManager;
use Flarum\Http\AccessToken;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use FoF\GeoIP\Command\FetchIPInfo;
use FoF\GeoIP\Model\IPInfo;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Tobyz\JsonApiServer\Context as OriginalContext;

/**
 * @extends Resource\AbstractDatabaseResource<IPInfo>
 */
class IPInfoResource extends Resource\AbstractDatabaseResource
{
    public const ID_KEY_SETTING = 'fof-geoip.ip_info_id_key';

    protected ?string $idKey = null;

    public function __construct(
        protected Dispatcher $bus,
        protected ExtensionManager $extensions,
        protected SettingsRepositoryInterface $settings,
        protected ConnectionInterface $db
    ) {
    }

    public function type(): string
    {
        return 'ip_info';
    }

    public function model(): string
    {
        return IPInfo::class;
    }

    public function getId(object $model, OriginalContext $context): string
    {
        /** @var IPInfo $model */
        return hash_hmac('sha256', (string) $model->address, $this->idKey());
    }

    /**
     * Keyed because there are few enough IPv4 addresses to hash every one of
     * them, so an unkeyed digest of the address would give it away to anyone
     * shown only the country.
     */
    protected function idKey(): string
    {
        if ($this->idKey !== null) {
            return $this->idKey;
        }

        $key = $this->settings->get(self::ID_KEY_SETTING);

        if (!$key) {
            // Written only if absent and read back, so concurrent processes, and
            // ones whose settings cache predates the migration, agree on one key.
            $settings = fn () => $this->db->table('settings')->where('key', self::ID_KEY_SETTING);
            $fresh = bin2hex(random_bytes(32));

            $settings()->where(fn ($query) => $query->whereNull('value')->orWhere('value', ''))->update(['value' => $fresh]);
            $this->db->table('settings')->insertOrIgnore(['key' => self::ID_KEY_SETTING, 'value' => $fresh]);

            // From the primary, which a read replica may not have caught up with.
            $key = (string) $settings()->useWritePdo()->value('value');
        }

        return $this->idKey = $key;
    }

    public function scope(Builder $query, OriginalContext $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    public function find(string $id, OriginalContext $context): ?object
    {
        $actor = $context->getActor();

        if (!$actor->exists) {
            throw new PermissionDeniedException();
        }

        // The ID is the IP address (URL encoded)
        $ip = urldecode($id);

        // Reject invalid IPs to prevent abuse and unnecessary external API calls
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if (!$this->isShownAddress($actor, $ip)) {
            throw new PermissionDeniedException();
        }

        // Try to find existing record first
        $ipInfo = IPInfo::query()->where('address', $ip)->first();

        if ($ipInfo) {
            return $ipInfo;
        }

        // If not found, fetch from external service
        return $this->bus->dispatch(new FetchIPInfo($ip, $actor));
    }

    /**
     * A lookup spends the forum's quota with the provider, so it is open only
     * to IP viewers and to those shown this particular address.
     */
    protected function isShownAddress(User $actor, string $ip): bool
    {
        return $actor->hasPermissionLike('discussion.viewIpsPosts')
            // Group permissions outlive a disabled extension.
            || ($this->extensions->isEnabled('flarum-messages') && $actor->can('dialog.viewIps'))
            || $this->isShownInAuditLog($actor, $ip)
            // Last: last_ip_address has no index, and a moderator's scope spans every user's tokens.
            || AccessToken::query()
                ->whereVisibleTo($actor)
                ->where('last_ip_address', $ip)
                ->exists();
    }

    /**
     * Mirrors AuditLogResource::ipAddress(), which decides who sees the address on a log entry.
     */
    protected function isShownInAuditLog(User $actor, string $ip): bool
    {
        if (!$this->extensions->isEnabled('flarum-audit')) {
            return false;
        }

        if (!$actor->hasPermission('flarum-audit.view') && !$this->settings->get('flarum-audit.limitedIpAddress')) {
            return false;
        }

        return AuditLog::query()
            ->whereVisibleTo($actor)
            ->where('ip_address', $ip)
            ->exists();
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Show::make()
                ->authenticated(),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('countryCode')
                ->visible(),

            // Full details - only for users who can view IPs
            Schema\Str::make('ip')
                ->property('address')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('zipCode')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            // Location data, gated exactly as zipCode and coordinates are: it
            // narrows a user's whereabouts well beyond the country flag that
            // canSeeCountry actors are permitted to see.
            Schema\Str::make('city')
                ->nullable()
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('region')
                ->nullable()
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('latitude')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('longitude')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('isp')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('organization')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('as')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Boolean::make('mobile')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('threatLevel')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('threatType')
                ->property('threat_types')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('error')
                ->nullable()
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\Str::make('dataProvider')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\DateTime::make('createdAt')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
            Schema\DateTime::make('updatedAt')
                ->visible(fn (IPInfo $ipInfo, Context $context) => $context->getActor()->can('discussion.viewIpsPosts')),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('createdAt'),
            SortColumn::make('updatedAt'),
        ];
    }
}
