<?php

namespace Xepress\Plugins\WorldClock;

/** Time zones, and what a clock shows for one right now. */
final class Zones
{
    /** @return array<string, string> identifier => "Region / City" */
    public static function Options(): array
    {
        static $options = null;
        if ($options === null)
        {
            $options = ['UTC' => 'UTC (Coordinated Universal Time)'];
            foreach (\DateTimeZone::listIdentifiers() as $zone)
                if ($zone !== 'UTC')
                    $options[$zone] = str_replace(['/', '_'], [' / ', ' '], $zone);
        }
        return $options;
    }

    public static function Valid(string $zone): bool
    {
        return isset(self::Options()[$zone]);
    }

    /** @return array{city: string, time: string, date: string, offset: string, iso: string, hour12: bool, hourAngle: float, minuteAngle: float, secondAngle: float} */
    public static function Now(string $zone, bool $hour12, bool $seconds, string $label): array
    {
        $tz = new \DateTimeZone(self::Valid($zone) ? $zone : 'UTC');
        $now = new \DateTimeImmutable('now', $tz);
        $offset = $tz->getOffset($now);
        $sign = $offset < 0 ? '−' : '+';
        $hours = intdiv(abs($offset), 3600);
        $minutes = intdiv(abs($offset) % 3600, 60);
        $h = (int)$now->format('G');
        $m = (int)$now->format('i');
        $s = (int)$now->format('s');
        return [
            'city' => $label !== '' ? $label : str_replace('_', ' ', basename(str_replace('\\', '/', $tz->getName()))),
            'time' => $now->format(($hour12 ? 'g:i' : 'H:i') . ($seconds ? ':s' : '') . ($hour12 ? ' A' : '')),
            'date' => $now->format('D j M'),
            'offset' => 'UTC' . ($offset === 0 ? '' : $sign . $hours . ($minutes ? ':' . str_pad((string)$minutes, 2, '0', STR_PAD_LEFT) : '')),
            'iso' => $now->format(DATE_ATOM),
            'hour12' => $hour12,
            'hourAngle' => round(($h % 12) * 30 + $m * 0.5, 2),
            'minuteAngle' => round($m * 6 + $s * 0.1, 2),
            'secondAngle' => $s * 6,
        ];
    }
}
