<?php

namespace Xepress\Plugins\WorldClock;

use Xepress\Plugin\Api;
use Xepress\Plugin\Plugin;

/**
 * An example plugin: a "clock" component (a time zone, a label, digital or analog), plugin settings, an admin page,
 * and assets that keep the clocks ticking. docs/PLUGINS.md walks through it.
 */
final class WorldClock implements Plugin
{
    public function Register(Api $api): void
    {
        $zones = Zones::Options();

        $api->Settings([
            ['key' => 'hour12', 'label' => 'Use a 12-hour clock (3:00 PM)', 'type' => 'toggle'],
            ['key' => 'default_zone', 'label' => 'Time zone for new clocks', 'type' => 'select', 'options' => $zones, 'default' => 'UTC'],
            ['key' => 'favorites', 'label' => 'Your clocks (on this plugin\'s page)', 'type' => 'textarea', 'default' => "Europe/London\nAmerica/New_York\nAsia/Tokyo", 'help' => 'One time zone per line, like Europe/Paris.'],
        ]);

        $api->Component('clock', 'World clock', [
            ['key' => 'zone', 'label' => 'Time zone', 'type' => 'select', 'options' => $zones, 'default' => (string)$api->Setting('default_zone')],
            ['key' => 'label', 'label' => 'Label', 'type' => 'text', 'placeholder' => 'The city', 'help' => 'Leave empty to use the city of the time zone.'],
            ['key' => 'style', 'label' => 'Face', 'type' => 'select', 'options' => ['digital' => 'Digital', 'analog' => 'Analog']],
            ['key' => 'seconds', 'label' => 'Show seconds', 'type' => 'toggle'],
            ['key' => 'show_date', 'label' => 'Show the date', 'type' => 'toggle'],
        ], fn(array $values, Api $api) => Zones::Now($values['zone'], (bool)$api->Setting('hour12'), (bool)$values['seconds'], $values['label']),
            'The time anywhere in the world, ticking live.', '🕑');

        $api->AdminPage('World Clock', 'index', function ($request, Api $api) {
            $clocks = [];
            foreach (preg_split('/\R/', (string)$api->Setting('favorites')) as $zone)
                if (Zones::Valid(trim($zone)))
                    $clocks[] = ['id' => 'wc-admin-' . count($clocks), 'zone' => trim($zone), 'style' => 'analog', 'seconds' => true, 'show_date' => true]
                        + Zones::Now(trim($zone), (bool)$api->Setting('hour12'), true, '');
            return ['clocks' => $clocks, 'zoneCount' => count(Zones::Options())];
        });

        $api->SiteAsset('clock.css')->SiteAsset('clock.js');
        $api->EditorAsset('clock.css');
    }
}
