# Calendar (bundled WYSite plugin)

Shows a public calendar on site pages as a list of upcoming events, in the site's own style, instead of an embedded
iframe. Google Calendar's public iCal address works, and so does any public iCalendar (`.ics`) feed.

## What it does

- About once an hour it fetches the calendar's iCal address and works out every occurrence for the next 27 weeks. It
  stores them in `edit/storage/plugins/calendar/feed.json`.
- It then re-renders the pages that embed the calendar. A page is written only when its output has changed: the
  calendar changed, a day passed, or an event ended.
- If a fetch fails, the last good copy stays on the pages, and the plugin's page shows the problem.
- Each listed event carries its end time (`data-ends`, UTC). A small script (`public/calendar.js`) hides events that
  have ended, and days left with none. When everything has ended it shows "Nothing is scheduled". So a page served
  just before the next refresh never shows past events. Without JavaScript the list stays as it was rendered.

It understands what Google Calendar puts in a feed:

- **Repeating events:** daily, weekly, monthly and yearly, with intervals ("every other Tuesday"), counts and end
  dates. It also handles "1st Wednesday", "last Sunday" and "2nd Sunday in March".
- **Changed dates:** skipped dates, extra dates, and single dates that were moved, retitled or cancelled.
- **Times:** time zones (each event is shown in the calendar's chosen time zone, across clock changes), all-day
  events, and multi-day seasons ("Day 5 of 10 · through Thursday, March 19").

It shows only titles, times and places. Descriptions, attendees, organizers and conference links are never read.
Private and cancelled events are left out.

**Checked against Google:** the reader was first written for a parish's busy liturgical calendar. In December 2026
its events for seven windows matched Google's own embedded agenda, event for event. The windows covered clock
changes, a moveable feast season, and moved and cancelled services. The one difference is cosmetic: Google repeats
an event that runs past midnight on both days, while the plugin lists it once.

## Using it

1. Enable it: Settings → Plugins → Calendar → Enable, or `php edit/cli.php plugins enable calendar`.
2. Open **Calendar** in the Studio menu and enter the calendar's iCal address. In Google Calendar: Settings → the
   calendar → *Public address in iCal format*. `webcal://` addresses work too.
3. Put it on a page: in the editor, **Embed → Calendar**. Choose either the upcoming events (the number of weeks set
   on the plugin page) or "This week".

Refreshing needs nothing else: WYSite's scheduled work runs from page views (see "Scheduled work" in
`edit/docs/plugins.md`). Server cron (`php edit/cli.php cron`) also works, and so does **Refresh now** on the plugin's
page.

## Settings (Calendar page)

| Setting | Default |
|---|---|
| Calendar feed | none: the plugin asks for one |
| Heading | "Upcoming events". Use "Upcoming services" or anything else, or leave empty when the page has its own heading. |
| "Full calendar" link | empty (no link) |
| Weeks to show | 4 (1–26) |
| Time zone | the server's PHP default time zone |
| Show locations | *Only when not the usual place*. The place used by most events is not repeated under each one. |

## Moving from the earlier `parish-calendar` plugin

- Pages that embed `parish-calendar` keep working. While that plugin is enabled it renders them itself. Once it is
  disabled, Calendar renders them (the embed type is an alias), with the classes below.
- The first time Calendar is enabled, it copies the earlier plugin's settings and stored feed, once. Enable Calendar
  *while the earlier plugin is still enabled*, so that its defaults come along too, and then disable the earlier
  plugin. The heading is left empty for imported settings, because those pages already have their own.
- The list's classes are `wysite-agenda*` (previously a theme-specific prefix). A theme that styled the old classes
  needs the same rules for the new ones.

## Markup and styling

`<div class="wysite-agenda-wrap">` holds an optional `h2.wysite-agenda__heading`, then `ol.wysite-agenda` with one
`li.wysite-agenda__day` per day (`.wysite-agenda__today` for today). Each day has a `.wysite-agenda__date` and a
`ul.wysite-agenda__events`, whose `li.wysite-agenda__event` items hold `.wysite-agenda__time`,
`.wysite-agenda__title` and `.wysite-agenda__where`. Last come `p.wysite-agenda__empty` and
`p.wysite-agenda__updated`. `public/agenda.css` gives a plain layout using `:where()`, so any theme rule overrides it.

## Files

- `plugin.php`: settings, fetch, schedule, embed (and the `parish-calendar` alias), the one-time import, and the
  admin page.
- `lib/IcsAgenda.php`: the iCalendar reader and recurrence expander.
- `lib/AgendaView.php`: the HTML for the list.
- `public/agenda.css`, `public/calendar.js`: the plain styles and the script that hides ended events.

Tests: `edit/tests/suites/calendar.php` (with `edit/tests/fixtures/calendar/*.ics`) and
`edit/tests/js/calendar-ended.test.mjs`.
