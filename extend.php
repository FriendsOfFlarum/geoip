<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Frontend\Document;
use Flarum\Post\Post;
use Flarum\Settings\Event\Deserializing;
use Flarum\Settings\Event\Saving;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\GeoIP\Api\GeoIP;

return [
    (new Extend\ServiceProvider())
        ->register(Provider\ResolverProvider::class),

    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/resources/less/forum.less'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/resources/less/admin.less')
        ->content(function (Document $document) {
            $document->payload['fof-geoip.services'] = array_keys(GeoIP::$services);

            /** @var GeoIP $geoip */
            $geoip = resolve(GeoIP::class);

            // Whether an extender pinned the driver, so the admin selector can
            // show what is actually in effect rather than offering a choice
            // that would be ignored.
            $document->payload['fof-geoip.forcedService'] = GeoIP::$forced;

            // Rendering from what services declare means a service is
            // configurable by adding one PHP class, with no list to keep in sync.
            $document->payload['fof-geoip.serviceSettings'] = $geoip->allServiceSettings();

            // Per-database diagnostics: type, build date and any error, read
            // from the files themselves. This is what makes a wrong path or a
            // stale database visible instead of silently degrading.
            $service = $geoip->getService();

            if ($service instanceof Concerns\OfflineServiceInterface) {
                $document->payload['fof-geoip.databaseStatus'] = $service->databaseStatus();
            }

            // A service can be selected but unusable — an offline driver with
            // no readable database. Nothing else surfaces that: the forum keeps
            // working and posts simply never get flags, so the admin page says
            // so rather than leaving it to be discovered.
            $document->payload['fof-geoip.serviceUnavailable'] = !$geoip->isAvailable();
            $document->payload['fof-geoip.checkedService'] = $geoip->getServiceName();
        }),

    (new Extend\Frontend('common'))
        ->jsDirectory(__DIR__.'/js/dist/common'),

    (new Extend\Model(Post::class))
        ->relationship('ip_info', Model\IPInfoRelationship::class),

    (new Extend\ModelVisibility(Model\IPInfo::class))
        ->scope(Access\ScopeIPInfoVisibility::class),

    new Extend\Locales(__DIR__.'/resources/locale'),

    (new Extend\Event())
        ->listen(Saving::class, Listeners\ValidateMapSettings::class)
        ->listen(Saving::class, Listeners\RemoveErrorsOnSettingsUpdate::class)
        ->listen(Deserializing::class, Listeners\RemoveIdKeyFromAdminPayload::class)
        ->subscribe(Listeners\RetrieveIP::class),

    (new Extend\ApiResource(Resource\PostResource::class))
        ->fields(fn () => [
            Schema\Relationship\ToOne::make('ipInfo')
                ->type('ip_info')
                ->property('ip_info')
                ->includable()
                ->visible(function (Post $post, Context $context) {
                    $actor = $context->getActor();

                    // Full IP info for users with viewIps permission
                    if ($actor->can('viewIps', $post)) {
                        $visible = true;
                    } elseif ($actor->can('fof-geoip.canSeeCountry')) {
                        // Basic country info for users with the canSeeCountry permission.
                        $visible = true;
                    } elseif (!resolve(SettingsRepositoryInterface::class)->get('fof-geoip.showFlag')) {
                        // ...or, when the showFlag feature is enabled, if the post's
                        // author opted in via their showIPCountry preference.
                        //
                        // Evaluated last and short-circuited so the author preference
                        // is only consulted when it is actually decisive (showFlag on,
                        // and the actor lacks the broader permissions above). This
                        // preserves the original decision
                        // `viewCountry || (showFlag && authorPref)` exactly.
                        $visible = false;
                    } else {
                        // Resolve the author preference via the memoizing resolver
                        // rather than $post->user, which would lazy-load one user per
                        // post during serialization (firstPost, lastPost, and every
                        // post in a stream) — an N+1 on the hottest endpoints. The
                        // resolver reads the post's eager-loaded `user` relation when
                        // present (no query), and only falls back to a lookup for a
                        // post whose author was not loaded alongside it.
                        $visible = (bool) resolve(Repositories\AuthorFlagPreferenceResolver::class)
                            ->wantsFlagFor($post);
                    }

                    // Self-heal missing lookups: when the (eager-loaded) relation
                    // shows this post has no stored ip_info, queue a retrieval.
                    // This replaces the relationship's previous withDefault, whose
                    // closure Laravel invoked once per post BEFORE the batched
                    // relation query even ran — one wasted query per post on every
                    // list. Here the miss is only observed on the loaded relation.
                    if ($visible && $post->ip_address && $post->relationLoaded('ip_info') && !$post->getRelation('ip_info')) {
                        $info = resolve(Repositories\GeoIPRepository::class)->lookupForPost($post);

                        // With the sync queue driver the lookup already ran, so
                        // serialize the fresh data right away.
                        if ($info) {
                            $post->setRelation('ip_info', $info);
                        }
                    }

                    return $visible;
                }),
        ])
        ->endpoint(['show', 'index', 'update', 'create'], function (Endpoint\Show|Endpoint\Index|Endpoint\Update|Endpoint\Create $endpoint): Endpoint\Show|Endpoint\Index|Endpoint\Update|Endpoint\Create {
            // Eager load the relation alongside the posts: included to-one
            // relations are otherwise resolved one post at a time during
            // serialization — one ip_info query per post on the post stream.
            //
            // `create` included so the response that creates a post already
            // carries its ip_info. With an offline service the address is
            // resolved during the request, so the data exists by the time the
            // response is serialized and the flag renders on first paint.
            return $endpoint
                ->addDefaultInclude(['ipInfo'])
                ->eagerLoad(['ip_info']);
        }),

    (new Extend\ApiResource(Resource\DiscussionResource::class))
        ->endpoint(['show', 'index'], function (Endpoint\Show|Endpoint\Index $endpoint): Endpoint\Show|Endpoint\Index {
            // Batched loads for clients that explicitly include post
            // relations on discussion endpoints. No default include: nothing
            // on the discussion list displays ip_info (flags render in the
            // post stream, fed by the posts endpoint), and default-including
            // firstPost.ipInfo forced every first post to be fully serialized
            // — rendered HTML and per-post policies — on every index view.
            $endpoint = $endpoint
                ->eagerLoadWhenIncluded([
                    'firstPost' => ['firstPost.ip_info'],
                    'lastPost'  => ['lastPost.ip_info'],
                ]);

            // When the showFlag feature is on, the ip_info visibility check
            // needs each post author's showIPCountry preference. Load the
            // authors alongside the posts so the resolver reads them without
            // a query — otherwise it falls back to one lookup per distinct
            // author. Gated on the setting because with the flag off the
            // visibility decision never consults the author at all, and the
            // extra relation would be a wasted query.
            if ((bool) resolve(SettingsRepositoryInterface::class)->get('fof-geoip.showFlag')) {
                $endpoint = $endpoint->eagerLoadWhenIncluded([
                    'firstPost' => ['firstPost.user'],
                    'lastPost'  => ['lastPost.user'],
                ]);
            }

            return $endpoint;
        }),

    (new Extend\ApiResource(Resource\ForumResource::class))
        ->fields(fn () => [
            // Whether the current actor can see any ip_info data. Used by the
            // frontend to decide whether to include ipInfo in post list requests.
            Schema\Boolean::make('fofGeoipCanSeeIpInfo')
                ->get(fn (mixed $_, Context $context) => resolve(Access\CanSeeIPInfo::class)($context->getActor())),
            Schema\Str::make('geoipTileUrl')
                ->visible(fn (mixed $_, Context $context) => $context->getActor()->can('discussion.viewIpsPosts'))
                ->get(fn () => resolve(SettingsRepositoryInterface::class)->get('fof-geoip.tileUrl')),
            Schema\Str::make('geoipTileAttribution')
                ->visible(fn (mixed $_, Context $context) => $context->getActor()->can('discussion.viewIpsPosts'))
                ->get(fn () => resolve(SettingsRepositoryInterface::class)->get('fof-geoip.tileAttribution')),
        ]),

    (new Extend\Settings())
        ->default('fof-geoip.service', 'ipapi')
        ->default('fof-geoip.showFlag', true)
        ->default('fof-geoip.allowCustomFlag', false)
        ->default('fof-geoip.tileUrl', '')
        ->default('fof-geoip.tileAttribution', '')
        ->serializeToForum('fof-geoip.showFlag', 'fof-geoip.showFlag', 'boolval')
        ->serializeToForum('fof-geoip.allowCustomFlag', 'fof-geoip.allowCustomFlag', 'boolval'),

    (new Extend\Console())
        ->command(Console\LookupUnknownIPsCommand::class),

    (new Extend\User())
        ->registerPreference('showIPCountry', 'boolval', false)
        // Self-selected ISO 3166-1 alpha-2 country code, or null for none.
        ->registerPreference('customFlagCountry', [Util\CountryCode::class, 'sanitize'], null),

    (new Extend\ApiResource(Resource\UserResource::class))
        ->fields(fn () => [
            Schema\Boolean::make('showIPCountry')
                ->visible(function () {
                    $settings = resolve(SettingsRepositoryInterface::class);

                    return (bool) $settings->get('fof-geoip.showFlag');
                })
                ->get(fn (\Flarum\User\User $user) => (bool) $user->getPreference('showIPCountry')),
            // The self-disclosed custom flag is public: it is intentionally
            // chosen by the user and is not derived from their IP, so it carries
            // no canSeeCountry gate. Only exposed while the feature is enabled;
            // if the admin later disables it, the field is omitted and the
            // frontend falls back to today's IP-based behaviour.
            Schema\Str::make('customFlagCountry')
                ->nullable()
                ->visible(function () {
                    $settings = resolve(SettingsRepositoryInterface::class);

                    return (bool) $settings->get('fof-geoip.allowCustomFlag');
                })
                ->get(fn (\Flarum\User\User $user) => Util\CountryCode::sanitize($user->getPreference('customFlagCountry'))),
            Schema\Boolean::make('canSeeCountry')
                ->visible(fn (\Flarum\User\User $user, Context $context) => $user->id === $context->getActor()->id)
                ->get(
                    fn (mixed $_, Context $context) => $context->getActor()->can('fof-geoip.canSeeCountry')
                ),
        ]),

    (new Extend\Conditional())
        ->whenExtensionEnabled('fof-default-user-preferences', fn () => [
            (new \FoF\DefaultUserPreferences\Extend\RegisterUserPreferenceDefault())
                ->default('showIPCountry', false, 'bool'),
            (new \FoF\DefaultUserPreferences\Extend\RegisterUserPreferenceDefault())
                ->default('customFlagCountry', '', 'string'),
        ]),

    // The audit log renders an IP per row but carries no ip_info of its own,
    // so each row fetched its own record after the page had painted. Attaching
    // the relation and eager loading it means one batched query serves the
    // whole page and the records ship with it, exactly as for posts.
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-audit', fn () => [
            (new Extend\Model(\Flarum\Audit\AuditLog::class))
                ->relationship('ip_info', Model\IPInfoRelationship::class),

            // Look up the address as the entry is recorded, so a new row
            // arrives with its data rather than waiting for the console
            // command. flarum/audit publishes no events of its own, but
            // AuditLogger persists via $log->save(), so the Eloquent model
            // event fires.
            (new Extend\Event())
                ->listen('eloquent.created: '.\Flarum\Audit\AuditLog::class, Listeners\RetrieveAuditIP::class),

            (new Extend\ApiResource(\Flarum\Audit\Api\Resource\AuditLogResource::class))
                ->fields(fn () => [
                    Schema\Relationship\ToOne::make('ipInfo')
                        ->type('ip_info')
                        ->property('ip_info')
                        ->includable()
                        // Audit access is already restricted to administrators,
                        // but the field-level gating on IPInfoResource still
                        // applies to what each attribute exposes.
                        ->visible(function (object $log, Context $context) {
                            if (!$context->getActor()->can('viewIps', $log)) {
                                return false;
                            }

                            // Self-heal, as the post resource does: when the
                            // eager-loaded relation shows no stored record,
                            // resolve it now so the row is populated on this
                            // response rather than staying bare until the
                            // console command next runs.
                            //
                            // Only entries predating the created listener
                            // reach this, so it drains rather than recurring.
                            // The miss is read from the loaded relation, never
                            // queried per row.
                            if ($log->ip_address && $log->relationLoaded('ip_info') && !$log->getRelation('ip_info')) {
                                $info = resolve(Repositories\GeoIPRepository::class)->lookupForAddress($log->ip_address);

                                if ($info) {
                                    $log->setRelation('ip_info', $info);
                                }
                            }

                            return true;
                        }),
                ])
                // Index only: the audit resource exposes no show endpoint.
                ->endpoint('index', fn (Endpoint\Index $endpoint) => $endpoint
                    ->addDefaultInclude(['ipInfo'])
                    ->eagerLoad(['ip_info'])),
        ]),

    // Private messages (flarum/messages) record the sender's address as posts
    // do, and show it, through core's IPAddress component, to holders of
    // `dialog.viewIps`. The same relation, batched load and lookup-on-send as
    // posts and audit entries get, so the address arrives placed rather than
    // bare until a lazy lookup catches up.
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-messages', fn () => [
            (new Extend\Model(\Flarum\Messages\DialogMessage::class))
                ->relationship('ip_info', Model\IPInfoRelationship::class),

            (new Extend\Event())
                ->listen(\Flarum\Messages\DialogMessage\Event\Created::class, Listeners\RetrieveMessageIP::class),

            (new Extend\ApiResource(\Flarum\Messages\Api\Resource\DialogMessageResource::class))
                ->fields(fn () => [
                    Schema\Relationship\ToOne::make('ipInfo')
                        ->type('ip_info')
                        ->property('ip_info')
                        ->includable()
                        // The same rule as for a post, with the message
                        // permission in place of the post one: those who may
                        // see the address, those who may see countries, and
                        // otherwise — with flags on — the audience the sender
                        // opted into.
                        ->visible(function (object $message, Context $context) {
                            $actor = $context->getActor();

                            if ($actor->can('dialog.viewIps') || $actor->can('fof-geoip.canSeeCountry')) {
                                $visible = true;
                            } elseif (!resolve(SettingsRepositoryInterface::class)->get('fof-geoip.showFlag')) {
                                $visible = false;
                            } else {
                                $visible = resolve(Repositories\AuthorFlagPreferenceResolver::class)->wantsFlagForAuthorOf($message);
                            }

                            if (!$visible) {
                                return false;
                            }

                            // Self-heal, as the post resource does: a message
                            // sent before this integration has no record, so
                            // resolve it now rather than leaving it bare.
                            if ($message->ip_address && $message->relationLoaded('ip_info') && !$message->getRelation('ip_info')) {
                                $info = resolve(Repositories\GeoIPRepository::class)->lookupForAddress($message->ip_address);

                                if ($info) {
                                    $message->setRelation('ip_info', $info);
                                }
                            }

                            return true;
                        }),
                ])
                ->endpoint(['show', 'index', 'create'], fn (Endpoint\Show|Endpoint\Index|Endpoint\Create $endpoint) => $endpoint
                    ->addDefaultInclude(['ipInfo'])
                    ->eagerLoad(['ip_info'])),
        ]),

    new Extend\ApiResource(Api\Resource\IPInfoResource::class),

    (new Extend\Routes('api'))
        ->get('/geoip/test', 'fof-geoip.test', Api\Controller\TestGeoipController::class)
        ->get('/geoip/nominatim', 'fof-geoip.nominatim', Api\Controller\NominatimController::class),
];
