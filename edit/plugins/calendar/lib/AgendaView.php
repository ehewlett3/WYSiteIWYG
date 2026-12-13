<?php
declare(strict_types=1);

namespace WYSitePlugins\Calendar;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Renders stored occurrences as the `.wysite-agenda` list. public/agenda.css gives it a plain layout that themes
 * can restyle; public/calendar.js hides events that have ended (each carries `data-ends`, UTC), so a page served
 * before the next refresh never shows past events.
 */
final class AgendaView
{
    /**
     * @param list<array{s: string, e: string, a: bool, d: string, de: string, t: string, l: string}> $occurrences
     * @param array{days: int, locations: string, calendar_url: string, ok_at: int, heading?: string} $opts
     */
    public static function render(array $occurrences, array $opts, DateTimeImmutable $now): string
    {
        $tz = $now->getTimezone();
        $today = $now->format('Y-m-d');
        $endDate = $now->modify('+' . max(1, $opts['days']) . ' days')->format('Y-m-d');

        $byDay = [];
        $locCounts = [];
        foreach ($occurrences as $o) {
            if ($o['a']) {
                if ($o['de'] <= $today || $o['d'] >= $endDate) {
                    continue;
                }
                $day = max($o['d'], $today);
            } else {
                $s = (new DateTimeImmutable($o['s']))->setTimezone($tz);
                $e = (new DateTimeImmutable($o['e']))->setTimezone($tz);
                if (max($e->getTimestamp(), $s->getTimestamp() + 1) <= $now->getTimestamp()) {
                    continue;
                }
                $day = max($s->format('Y-m-d'), $today);
                if ($day >= $endDate) {
                    continue;
                }
            }
            $byDay[$day][] = $o;
            $loc = self::normLocation($o['l']);
            if ($loc !== '') {
                $locCounts[$loc] = ($locCounts[$loc] ?? 0) + 1;
            }
        }
        ksort($byDay);

        // The usual place (most events, at least two, and at least half of those with a place) is not repeated.
        $usual = '';
        if ($locCounts !== []) {
            arsort($locCounts);
            $top = (string) array_key_first($locCounts);
            if ($locCounts[$top] >= 2 && $locCounts[$top] * 2 >= array_sum($locCounts)) {
                $usual = $top;
            }
        }

        $weeks = (int) round($opts['days'] / 7);
        $emptyText = $opts['ok_at'] > 0
            ? 'Nothing is scheduled in the next ' . ($opts['days'] <= 7 ? 'week' : $weeks . ' weeks') . '.'
            : 'The calendar has not been loaded yet.';
        $heading = trim((string) ($opts['heading'] ?? ''));

        $html = '<div class="wysite-agenda-wrap">';
        if ($heading !== '') {
            $html .= '<h2 class="wysite-agenda__heading">' . self::e($heading) . '</h2>';
        }
        if ($byDay === []) {
            $html .= '<p class="wysite-agenda__empty">' . $emptyText . '</p>';
        } else {
            $html .= '<ol class="wysite-agenda"' . ($heading !== '' ? ' aria-label="' . self::e($heading) . '"' : '') . '>';
            foreach ($byDay as $day => $items) {
                $d = new DateTimeImmutable($day . ' 12:00:00', $tz);
                $html .= '<li class="wysite-agenda__day' . ($day === $today ? ' wysite-agenda__today' : '') . '">'
                    . '<div class="wysite-agenda__date"><time datetime="' . $day . '">'
                    . '<span class="wysite-agenda__weekday">' . $d->format('D') . '</span> '
                    . '<span class="wysite-agenda__num">' . $d->format('j') . '</span> '
                    . '<span class="wysite-agenda__month">' . $d->format('M') . '</span>'
                    . '</time></div><ul class="wysite-agenda__events">';
                foreach ($items as $o) {
                    $html .= self::event($o, $day, $tz, $opts['locations'], $usual);
                }
                $html .= '</ul></li>';
            }
            $html .= '</ol>';
            // Shown by calendar.js once every listed event has ended.
            $html .= '<p class="wysite-agenda__empty" hidden>' . $emptyText . '</p>';
        }
        $html .= '<p class="wysite-agenda__updated">';
        if ($opts['ok_at'] > 0) {
            $html .= 'Updated ' . (new DateTimeImmutable('@' . $opts['ok_at']))->setTimezone($tz)->format('F j');
        }
        if ($opts['calendar_url'] !== '') {
            $html .= ($opts['ok_at'] > 0 ? ' · ' : '') . '<a href="' . self::e($opts['calendar_url']) . '">Full calendar</a>';
        }
        return $html . '</p></div>';
    }

    /** When an occurrence ends, as UTC ISO 8601 (all-day: midnight after its last day, in the site's time zone). */
    public static function endsUtc(array $o, DateTimeZone $tz): string
    {
        $utc = new DateTimeZone('UTC');
        if ($o['a']) {
            return (new DateTimeImmutable($o['de'] . ' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
        }
        $s = new DateTimeImmutable($o['s']);
        $e = new DateTimeImmutable($o['e']);
        return ($e > $s ? $e : $s->modify('+1 second'))->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
    }

    /** @param array{s: string, e: string, a: bool, d: string, de: string, t: string, l: string} $o */
    private static function event(array $o, string $day, DateTimeZone $tz, string $locMode, string $usual): string
    {
        $notes = [];
        if ($o['a']) {
            $time = '<span class="wysite-agenda__time">All day</span>';
            $start = new DateTimeImmutable($o['d'] . ' 12:00:00', $tz);
            $last = (new DateTimeImmutable($o['de'] . ' 12:00:00', $tz))->modify('-1 day');
            $total = (int) $start->diff($last)->days + 1;
            if ($total > 1) {
                $n = (int) $start->diff(new DateTimeImmutable($day . ' 12:00:00', $tz))->days + 1;
                $notes[] = ($n > 1 ? 'Day ' . $n . ' of ' . $total . ' · through ' : 'Through ') . $last->format('l, F j');
            }
        } else {
            $s = (new DateTimeImmutable($o['s']))->setTimezone($tz);
            $time = '<time class="wysite-agenda__time" datetime="' . $s->format('Y-m-d\TH:iP') . '">' . $s->format('g:i A') . '</time>';
            if ($s->format('Y-m-d') < $day) {
                $notes[] = 'Continuing from ' . $s->format('l');
            }
        }
        $loc = trim($o['l']);
        if ($loc !== '' && ($locMode === 'all' || ($locMode === 'unusual' && self::normLocation($loc) !== $usual))) {
            $notes[] = preg_match('#^https?://#i', $loc)
                ? '<a href="' . self::e($loc) . '">Online</a>'
                : self::e($loc);
        }
        $class = 'wysite-agenda__event' . ($o['a'] ? ' wysite-agenda__event--allday' : '');
        $html = '<li class="' . $class . '" data-ends="' . self::endsUtc($o, $tz) . '">' . $time
            . ' <span class="wysite-agenda__title">' . self::e($o['t']) . '</span>';
        foreach ($notes as $note) {
            // Notes are built from escaped text or fixed words only.
            $html .= ' <span class="wysite-agenda__where">' . $note . '</span>';
        }
        return $html . '</li>';
    }

    private static function normLocation(string $loc): string
    {
        return strtolower(trim(preg_replace('/\s+/u', ' ', $loc) ?? $loc));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
