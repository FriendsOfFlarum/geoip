<?php

/*
 * This file is part of fof/geoip.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\GeoIP\Listeners;

use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\Event\Saving;

class ValidateMapSettings
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function handle(Saving $event): void
    {
        $urlKey = 'fof-geoip.tileUrl';
        $attributionKey = 'fof-geoip.tileAttribution';

        if (array_key_exists($urlKey, $event->settings)) {
            $url = $event->settings[$urlKey];

            if (!is_string($url) || !$this->isValidTemplate(trim($url))) {
                throw new ValidationException([
                    $urlKey => $this->translator->trans('fof-geoip.admin.settings.tile_url_invalid'),
                ]);
            }

            $event->settings[$urlKey] = trim($url);
        }

        if (array_key_exists($attributionKey, $event->settings)) {
            $attribution = $event->settings[$attributionKey];

            if (!is_string($attribution)) {
                throw new ValidationException([
                    $attributionKey => $this->translator->trans('fof-geoip.admin.settings.tile_attribution_invalid'),
                ]);
            }

            $event->settings[$attributionKey] = trim($attribution);
        }
    }

    private function isValidTemplate(string $template): bool
    {
        if ($template === '') {
            return true;
        }

        if (str_contains($template, '#') || !str_contains($template, '{z}') || !str_contains($template, '{x}')
            || (!str_contains($template, '{y}') && !str_contains($template, '{-y}'))) {
            return false;
        }

        $sampleUrl = strtr($template, ['{z}' => '5', '{x}' => '1', '{y}' => '2', '{-y}' => '29', '{s}' => 'a', '{r}' => '']);
        if (preg_match('~[{}\\\\\x00-\x20\x7f]~', $sampleUrl)) {
            return false;
        }

        if (str_starts_with($sampleUrl, '/') && !str_starts_with($sampleUrl, '//')) {
            return true;
        }

        return preg_match('~^https?://~i', $sampleUrl) && filter_var($sampleUrl, FILTER_VALIDATE_URL) !== false;
    }
}
