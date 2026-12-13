<?php
declare(strict_types=1);

namespace WYSitePlugins\Calendar;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A small iCalendar (RFC 5545) reader for public calendar feeds such as Google Calendar's
 * "public address in iCal format".
 *
 * It supports VEVENTs with RRULE (DAILY, WEEKLY, MONTHLY, YEARLY; INTERVAL, COUNT, UNTIL, WKST,
 * BYDAY including ordinals such as 1WE or -1SU, BYMONTH, BYMONTHDAY, BYSETPOS), RDATE, EXDATE,
 * RECURRENCE-ID overrides (moved, retitled or cancelled occurrences), TZID, UTC and floating
 * times, all-day and multi-day events, and STATUS:CANCELLED.
 *
 * Only what an agenda shows is read: title, location, times and status. Attendees, organizers,
 * descriptions and conference links are ignored on purpose, and CLASS:PRIVATE or CONFIDENTIAL
 * events are dropped.
 */
final class IcsAgenda
{
    private const WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];
    private const MAX_PERIODS = 60000;

    /** @var array<string, ?DateTimeZone> */
    private static array $zones = [];

    /**
     * @return array{name: string, timezone: string, events: list<array<string, mixed>>}
     */
    public static function parse(string $ics, string $fallbackTimezone): array
    {
        $ics = preg_replace('/\r\n[ \t]|\n[ \t]|\r[ \t]/', '', $ics) ?? $ics;
        $lines = preg_split('/\r\n|\n|\r/', $ics) ?: [];

        $name = '';
        $calTzId = null;
        $raw = [];
        $stack = [];
        $current = null;
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $p = self::parseLine($line);
            if ($p === null) {
                continue;
            }
            [$prop, $params, $value] = $p;
            if ($prop === 'BEGIN') {
                $stack[] = strtoupper(trim($value));
                if (end($stack) === 'VEVENT' && count($stack) === 2) {
                    $current = [];
                }
                continue;
            }
            if ($prop === 'END') {
                $top = array_pop($stack);
                if ($top === 'VEVENT' && $current !== null && count($stack) === 1) {
                    $raw[] = $current;
                    $current = null;
                }
                continue;
            }
            $depth = count($stack);
            if ($depth === 1) {
                if ($prop === 'X-WR-TIMEZONE') {
                    $calTzId = trim($value);
                } elseif ($prop === 'X-WR-CALNAME') {
                    $name = self::text($value);
                }
            } elseif ($depth === 2 && $current !== null && end($stack) === 'VEVENT') {
                $current[] = [$prop, $params, $value];
            }
        }

        $calTz = self::zone($calTzId) ?? self::zone($fallbackTimezone) ?? new DateTimeZone('UTC');
        $events = [];
        foreach ($raw as $props) {
            $ev = self::event($props, $calTz);
            if ($ev !== null) {
                $events[] = $ev;
            }
        }
        return ['name' => $name, 'timezone' => $calTz->getName(), 'events' => $events];
    }

    /**
     * Expand events into the occurrences that overlap [$from, $to).
     *
     * Each occurrence: s/e (ISO 8601 start/end in $tz), a (all day), d/de (all-day start date and
     * exclusive end date, Y-m-d), t (title), l (location). Sorted by start, all-day first.
     *
     * @param list<array<string, mixed>> $events
     * @return list<array{s: string, e: string, a: bool, d: string, de: string, t: string, l: string}>
     */
    public static function occurrences(array $events, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $tz): array
    {
        $fromDate = $from->setTimezone($tz)->format('Y-m-d');
        $toDate = $to->setTimezone($tz)->format('Y-m-d');

        // Occurrences replaced by a RECURRENCE-ID override (moved, changed or cancelled).
        $overridden = [];
        foreach ($events as $e) {
            if ($e['recurrenceId'] !== null) {
                $overridden[$e['uid']][self::key($e['recurrenceId']['dt'], $e['recurrenceId']['allDay'])] = true;
            }
        }

        $out = [];
        $seen = [];
        foreach ($events as $e) {
            if ($e['status'] === 'CANCELLED' || in_array($e['class'], ['PRIVATE', 'CONFIDENTIAL'], true) || $e['summary'] === '') {
                continue;
            }
            /** @var DateTimeImmutable $start */
            $start = $e['start'];
            /** @var DateTimeImmutable $end */
            $end = $e['end'];
            $allDay = (bool) $e['allDay'];
            $spanDays = $allDay ? max(1, (int) round(($end->getTimestamp() - $start->getTimestamp()) / 86400)) : 0;
            $spanSecs = $allDay ? 0 : max(0, $end->getTimestamp() - $start->getTimestamp());

            $starts = [$start];
            $isSeries = $e['recurrenceId'] === null && $e['rrule'] !== null;
            if ($isSeries) {
                $rule = self::parseRule((string) $e['rrule'], $start);
                if ($rule !== null) {
                    $lookBack = $allDay ? $from->modify('-' . ($spanDays + 1) . ' days') : $from->modify('-' . ($spanSecs + 86400) . ' seconds');
                    $starts = self::expand($start, $rule, $lookBack, $to);
                }
            }
            if ($e['recurrenceId'] === null) {
                foreach ($e['rdates'] as $rd) {
                    $starts[] = $rd['dt'];
                }
            }

            $exdates = [];
            foreach ($e['exdates'] as $x) {
                $exdates[self::key($x['dt'], $x['allDay'])] = true;
            }

            foreach ($starts as $s) {
                $k = self::key($s, $allDay);
                if ($e['recurrenceId'] === null) {
                    if (isset($exdates[$k]) || isset($overridden[$e['uid']][$k])) {
                        continue;
                    }
                    if (!$allDay && isset($exdates['D' . $s->format('Y-m-d')])) {
                        continue;
                    }
                }
                if ($allDay) {
                    $d = $s->format('Y-m-d');
                    $de = $s->modify('+' . $spanDays . ' days')->format('Y-m-d');
                    if ($de <= $fromDate || $d >= $toDate) {
                        continue;
                    }
                    $sLocal = new DateTimeImmutable($d . ' 00:00:00', $tz);
                    $eLocal = new DateTimeImmutable($de . ' 00:00:00', $tz);
                } else {
                    $sLocal = $s->setTimezone($tz);
                    $eLocal = $s->modify('+' . $spanSecs . ' seconds')->setTimezone($tz);
                    if (max($eLocal->getTimestamp(), $sLocal->getTimestamp() + 1) <= $from->getTimestamp() || $sLocal >= $to) {
                        continue;
                    }
                    $d = $sLocal->format('Y-m-d');
                    $de = $eLocal->format('Y-m-d');
                }
                $dedupe = $e['uid'] . '|' . $sLocal->getTimestamp() . '|' . $e['summary'];
                if (isset($seen[$dedupe])) {
                    continue;
                }
                $seen[$dedupe] = true;
                $out[] = [
                    's' => $sLocal->format('c'),
                    'e' => $eLocal->format('c'),
                    'a' => $allDay,
                    'd' => $d,
                    'de' => $de,
                    't' => $e['summary'],
                    'l' => $e['location'],
                ];
            }
        }

        usort($out, static function (array $x, array $y): int {
            return [$x['d'], $x['a'] ? 0 : 1, $x['s'], $x['t']] <=> [$y['d'], $y['a'] ? 0 : 1, $y['s'], $y['t']];
        });
        return $out;
    }

    // ------------------------------------------------------------------ parsing

    /** @return array{0: string, 1: array<string, string>, 2: string}|null */
    private static function parseLine(string $line): ?array
    {
        if (!preg_match('/^([A-Za-z0-9-]+)((?:;[A-Za-z0-9-]+=(?:"[^"]*"|[^";:])*)*):(.*)$/s', $line, $m)) {
            return null;
        }
        $params = [];
        if ($m[2] !== '' && preg_match_all('/;([A-Za-z0-9-]+)=((?:"[^"]*"|[^";:])*)/', $m[2], $pm, PREG_SET_ORDER)) {
            foreach ($pm as $x) {
                $params[strtoupper($x[1])] = trim($x[2], '"');
            }
        }
        return [strtoupper($m[1]), $params, $m[3]];
    }

    private static function text(string $v): string
    {
        $v = strtr($v, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
        return trim(preg_replace('/\s+/u', ' ', $v) ?? $v);
    }

    public static function zone(?string $id): ?DateTimeZone
    {
        $id = trim((string) $id, " \t\"");
        if ($id === '') {
            return null;
        }
        if (!array_key_exists($id, self::$zones)) {
            try {
                self::$zones[$id] = new DateTimeZone($id);
            } catch (\Exception) {
                self::$zones[$id] = null;
            }
        }
        return self::$zones[$id];
    }

    /**
     * @param array<string, string> $params
     * @return array{dt: DateTimeImmutable, allDay: bool}|null
     */
    private static function dateValue(string $value, array $params, DateTimeZone $calTz): ?array
    {
        $v = trim($value);
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', "{$m[1]}-{$m[2]}-{$m[3]}", $calTz);
            return $dt ? ['dt' => $dt, 'allDay' => true] : null;
        }
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/i', $v, $m)) {
            return null;
        }
        $tz = $m[7] !== '' ? new DateTimeZone('UTC') : (self::zone($params['TZID'] ?? null) ?? $calTz);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}", $tz);
        return $dt ? ['dt' => $dt, 'allDay' => false] : null;
    }

    private static function duration(string $v): ?DateInterval
    {
        if (!preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/i', trim($v), $m) || trim($v) === 'P') {
            return null;
        }
        $days = (int) ($m[2] ?? 0) * 7 + (int) ($m[3] ?? 0);
        try {
            return new DateInterval(sprintf('P%dDT%dH%dM%dS', $days, (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0)));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param list<array{0: string, 1: array<string, string>, 2: string}> $props
     * @return array<string, mixed>|null
     */
    private static function event(array $props, DateTimeZone $calTz): ?array
    {
        $e = [
            'uid' => '', 'summary' => '', 'location' => '', 'status' => '', 'class' => '',
            'start' => null, 'end' => null, 'allDay' => false, 'duration' => null,
            'rrule' => null, 'exdates' => [], 'rdates' => [], 'recurrenceId' => null,
        ];
        foreach ($props as [$prop, $params, $value]) {
            switch ($prop) {
                case 'UID':
                    $e['uid'] = trim($value);
                    break;
                case 'SUMMARY':
                    $e['summary'] = self::text($value);
                    break;
                case 'LOCATION':
                    $e['location'] = self::text($value);
                    break;
                case 'STATUS':
                    $e['status'] = strtoupper(trim($value));
                    break;
                case 'CLASS':
                    $e['class'] = strtoupper(trim($value));
                    break;
                case 'DTSTART':
                    $d = self::dateValue($value, $params, $calTz);
                    if ($d !== null) {
                        $e['start'] = $d['dt'];
                        $e['allDay'] = $d['allDay'];
                    }
                    break;
                case 'DTEND':
                    $d = self::dateValue($value, $params, $calTz);
                    if ($d !== null) {
                        $e['end'] = $d['dt'];
                    }
                    break;
                case 'DURATION':
                    $e['duration'] = self::duration($value);
                    break;
                case 'RRULE':
                    $e['rrule'] = trim($value);
                    break;
                case 'EXDATE':
                case 'RDATE':
                    if (strtoupper($params['VALUE'] ?? '') === 'PERIOD') {
                        break;
                    }
                    foreach (explode(',', $value) as $one) {
                        $d = self::dateValue($one, $params, $calTz);
                        if ($d !== null) {
                            $e[$prop === 'EXDATE' ? 'exdates' : 'rdates'][] = $d;
                        }
                    }
                    break;
                case 'RECURRENCE-ID':
                    $e['recurrenceId'] = self::dateValue($value, $params, $calTz);
                    break;
            }
        }
        if (!$e['start'] instanceof DateTimeImmutable) {
            return null;
        }
        if (!$e['end'] instanceof DateTimeImmutable || $e['end'] < $e['start']) {
            if ($e['duration'] instanceof DateInterval) {
                $e['end'] = $e['start']->add($e['duration']);
            } else {
                $e['end'] = $e['allDay'] ? $e['start']->modify('+1 day') : $e['start'];
            }
        }
        if ($e['uid'] === '') {
            $e['uid'] = sha1($e['summary'] . '|' . $e['start']->format('c'));
        }
        unset($e['duration']);
        return $e;
    }

    private static function key(DateTimeImmutable $dt, bool $allDay): string
    {
        return $allDay ? 'D' . $dt->format('Y-m-d') : 'T' . $dt->getTimestamp();
    }

    // ------------------------------------------------------------------ recurrence

    /** @return array<string, mixed>|null */
    private static function parseRule(string $value, DateTimeImmutable $start): ?array
    {
        $r = [
            'FREQ' => '', 'INTERVAL' => 1, 'COUNT' => null, 'UNTIL' => null,
            'BYDAY' => [], 'BYMONTH' => [], 'BYMONTHDAY' => [], 'BYSETPOS' => [], 'WKST' => 1,
        ];
        foreach (explode(';', strtoupper(trim($value))) as $part) {
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            switch ($k) {
                case 'FREQ':
                    $r['FREQ'] = $v;
                    break;
                case 'INTERVAL':
                    $r['INTERVAL'] = max(1, (int) $v);
                    break;
                case 'COUNT':
                    $r['COUNT'] = max(0, (int) $v);
                    break;
                case 'UNTIL':
                    $u = self::dateValue($v, [], $start->getTimezone());
                    if ($u !== null) {
                        $r['UNTIL'] = $u['allDay'] ? $u['dt']->setTime(23, 59, 59) : $u['dt'];
                    }
                    break;
                case 'BYDAY':
                    foreach (explode(',', $v) as $d) {
                        if (preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', trim($d), $m)) {
                            $r['BYDAY'][] = [($m[1] ?? '') === '' ? 0 : (int) $m[1], self::WEEKDAYS[$m[2]]];
                        }
                    }
                    break;
                case 'BYMONTH':
                    $r['BYMONTH'] = self::ints($v, 1, 12, false);
                    break;
                case 'BYMONTHDAY':
                    $r['BYMONTHDAY'] = self::ints($v, -31, 31, true);
                    break;
                case 'BYSETPOS':
                    $r['BYSETPOS'] = self::ints($v, -366, 366, true);
                    break;
                case 'WKST':
                    if (isset(self::WEEKDAYS[$v])) {
                        $r['WKST'] = self::WEEKDAYS[$v];
                    }
                    break;
            }
        }
        return in_array($r['FREQ'], ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true) ? $r : null;
    }

    /** @return list<int> */
    private static function ints(string $v, int $min, int $max, bool $signed): array
    {
        $out = [];
        foreach (explode(',', $v) as $x) {
            if (preg_match($signed ? '/^[+-]?\d+$/' : '/^\d+$/', trim($x))) {
                $n = (int) $x;
                if ($n >= $min && $n <= $max && $n !== 0) {
                    $out[] = $n;
                }
            }
        }
        return $out;
    }

    /**
     * Occurrence starts of a series from DTSTART, in order. COUNT is counted from DTSTART; only
     * starts at or after $from (and before $to) are returned.
     *
     * @param array<string, mixed> $r
     * @return list<DateTimeImmutable>
     */
    private static function expand(DateTimeImmutable $start, array $r, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $tz = $start->getTimezone();
        $time = $start->format('H:i:s');
        $utc = new DateTimeZone('UTC');
        $first = new DateTimeImmutable($start->format('Y-m-d'), $utc);
        $info = ['dom' => (int) $first->format('j'), 'month' => (int) $first->format('n'), 'dow' => (int) $first->format('N')];

        $period = match ($r['FREQ']) {
            'DAILY' => $first,
            'WEEKLY' => $first->modify('-' . (($info['dow'] - $r['WKST'] + 7) % 7) . ' days'),
            'MONTHLY' => $first->modify('first day of this month'),
            default => $first->setDate((int) $first->format('Y'), 1, 1),
        };
        $step = match ($r['FREQ']) {
            'DAILY' => '+' . $r['INTERVAL'] . ' days',
            'WEEKLY' => '+' . ($r['INTERVAL'] * 7) . ' days',
            'MONTHLY' => '+' . $r['INTERVAL'] . ' months',
            default => '+' . $r['INTERVAL'] . ' years',
        };
        $toDate = $to->setTimezone($tz)->format('Y-m-d');

        $out = [];
        $count = 0;
        for ($i = 0; $i < self::MAX_PERIODS; $i++) {
            if ($period->format('Y-m-d') > $toDate) {
                break;
            }
            $dates = self::periodDates($period, $r, $info);
            if ($r['BYSETPOS'] !== [] && $dates !== []) {
                $picked = [];
                $n = count($dates);
                foreach ($r['BYSETPOS'] as $pos) {
                    $idx = $pos > 0 ? $pos - 1 : $n + $pos;
                    if ($idx >= 0 && $idx < $n) {
                        $picked[$dates[$idx]] = true;
                    }
                }
                $dates = array_keys($picked);
                sort($dates);
            }
            foreach ($dates as $date) {
                $inst = new DateTimeImmutable($date . ' ' . $time, $tz);
                if ($inst < $start) {
                    continue;
                }
                if ($r['UNTIL'] !== null && $inst > $r['UNTIL']) {
                    return $out;
                }
                if ($r['COUNT'] !== null && $count >= $r['COUNT']) {
                    return $out;
                }
                $count++;
                if ($inst >= $to) {
                    return $out;
                }
                if ($inst >= $from) {
                    $out[] = $inst;
                }
            }
            $period = $period->modify($step);
        }
        return $out;
    }

    /**
     * The dates (Y-m-d, sorted) of one period that match the rule.
     *
     * @param array<string, mixed> $r
     * @param array{dom: int, month: int, dow: int} $info
     * @return list<string>
     */
    private static function periodDates(DateTimeImmutable $p, array $r, array $info): array
    {
        $year = (int) $p->format('Y');
        $dates = [];
        switch ($r['FREQ']) {
            case 'DAILY':
                if (self::matches($p, $r)) {
                    $dates[] = $p->format('Y-m-d');
                }
                break;

            case 'WEEKLY':
                $days = $r['BYDAY'] !== [] ? array_unique(array_map(static fn(array $d): int => $d[1], $r['BYDAY'])) : [$info['dow']];
                foreach ($days as $wd) {
                    $d = $p->modify('+' . (($wd - $r['WKST'] + 7) % 7) . ' days');
                    if ($r['BYMONTH'] === [] || in_array((int) $d->format('n'), $r['BYMONTH'], true)) {
                        $dates[] = $d->format('Y-m-d');
                    }
                }
                break;

            case 'MONTHLY':
                $month = (int) $p->format('n');
                if ($r['BYMONTH'] === [] || in_array($month, $r['BYMONTH'], true)) {
                    $dates = self::monthDates($year, $month, $r['BYDAY'], $r['BYMONTHDAY'], $info['dom']);
                }
                break;

            default: // YEARLY
                if ($r['BYDAY'] !== [] && $r['BYMONTH'] === [] && $r['BYMONTHDAY'] === []) {
                    $dates = self::yearWeekdays($year, $r['BYDAY']);
                    break;
                }
                $months = $r['BYMONTH'] !== [] ? $r['BYMONTH']
                    : ($r['BYMONTHDAY'] !== [] || $r['BYDAY'] !== [] ? range(1, 12) : [$info['month']]);
                foreach ($months as $month) {
                    foreach (self::monthDates($year, $month, $r['BYDAY'], $r['BYMONTHDAY'], $info['dom']) as $d) {
                        $dates[] = $d;
                    }
                }
                break;
        }
        $dates = array_values(array_unique($dates));
        sort($dates);
        return $dates;
    }

    /** DAILY filters: BYMONTH, BYMONTHDAY and plain BYDAY. @param array<string, mixed> $r */
    private static function matches(DateTimeImmutable $d, array $r): bool
    {
        if ($r['BYMONTH'] !== [] && !in_array((int) $d->format('n'), $r['BYMONTH'], true)) {
            return false;
        }
        if ($r['BYMONTHDAY'] !== []) {
            $dom = (int) $d->format('j');
            $len = (int) $d->format('t');
            $ok = false;
            foreach ($r['BYMONTHDAY'] as $md) {
                if ($md === $dom || ($md < 0 && $len + $md + 1 === $dom)) {
                    $ok = true;
                }
            }
            if (!$ok) {
                return false;
            }
        }
        if ($r['BYDAY'] !== []) {
            $wd = (int) $d->format('N');
            foreach ($r['BYDAY'] as [, $day]) {
                if ($day === $wd) {
                    return true;
                }
            }
            return false;
        }
        return true;
    }

    /**
     * @param list<array{0: int, 1: int}> $byDay
     * @param list<int> $byMonthDay
     * @return list<string>
     */
    private static function monthDates(int $year, int $month, array $byDay, array $byMonthDay, int $defaultDom): array
    {
        $len = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new DateTimeZone('UTC')))->format('t');
        $fromDays = null;
        if ($byMonthDay !== []) {
            $fromDays = [];
            foreach ($byMonthDay as $md) {
                $dom = $md > 0 ? $md : $len + $md + 1;
                if ($dom >= 1 && $dom <= $len) {
                    $fromDays[$dom] = true;
                }
            }
        }
        $fromWeekdays = null;
        if ($byDay !== []) {
            $fromWeekdays = [];
            $firstDow = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new DateTimeZone('UTC')))->format('N');
            foreach ($byDay as [$nth, $wd]) {
                $firstDom = 1 + (($wd - $firstDow + 7) % 7);
                $all = range($firstDom, $len, 7);
                if ($nth === 0) {
                    foreach ($all as $dom) {
                        $fromWeekdays[$dom] = true;
                    }
                } else {
                    $idx = $nth > 0 ? $nth - 1 : count($all) + $nth;
                    if (isset($all[$idx])) {
                        $fromWeekdays[$all[$idx]] = true;
                    }
                }
            }
        }
        if ($fromDays === null && $fromWeekdays === null) {
            $doms = $defaultDom <= $len ? [$defaultDom] : [];
        } elseif ($fromDays !== null && $fromWeekdays !== null) {
            $doms = array_keys(array_intersect_key($fromDays, $fromWeekdays));
        } else {
            $doms = array_keys($fromDays ?? $fromWeekdays ?? []);
        }
        sort($doms);
        return array_map(static fn(int $dom): string => sprintf('%04d-%02d-%02d', $year, $month, $dom), $doms);
    }

    /**
     * YEARLY;BYDAY=… without BYMONTH: ordinals count weeks of the year (20MO = 20th Monday).
     *
     * @param list<array{0: int, 1: int}> $byDay
     * @return list<string>
     */
    private static function yearWeekdays(int $year, array $byDay): array
    {
        $utc = new DateTimeZone('UTC');
        $jan1 = new DateTimeImmutable(sprintf('%04d-01-01', $year), $utc);
        $len = (int) $jan1->format('L') === 1 ? 366 : 365;
        $out = [];
        foreach ($byDay as [$nth, $wd]) {
            $firstDoy = ($wd - (int) $jan1->format('N') + 7) % 7;
            $all = range($firstDoy, $len - 1, 7);
            $pick = $nth === 0 ? $all : (isset($all[$nth > 0 ? $nth - 1 : count($all) + $nth]) ? [$all[$nth > 0 ? $nth - 1 : count($all) + $nth]] : []);
            foreach ($pick as $doy) {
                $out[] = $jan1->modify('+' . $doy . ' days')->format('Y-m-d');
            }
        }
        return $out;
    }
}

