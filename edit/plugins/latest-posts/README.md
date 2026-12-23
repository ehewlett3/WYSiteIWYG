# Latest Posts (bundled WYSite plugin)

Shows the newest posts or episodes from a Substack, blog or podcast on site pages as cards, in the site's own style.
Any public RSS 2.0 or Atom feed works.

## What it does

- About once an hour it fetches the feed and stores the title, link, short description, date and audio address of its
  newest 50 posts in `edit/storage/plugins/latest-posts/feed.json`. Post bodies are never read.
- It then re-renders the pages that show the posts. A page is written only when its output has changed.
- If a fetch fails, or the feed is empty, pages keep the posts they have, and the plugin's page shows the problem.
- Audio stays at the feed's host. Nothing is downloaded until a visitor presses play.

## Using it

1. Enable it: Settings → Plugins → Latest Posts → Enable, or `php edit/cli.php plugins enable latest-posts`.
2. Open **Latest Posts** in the Studio menu and enter the feed's address. For Substack, that is the publication's
   address followed by `/feed`.
3. Put it on a page: in the editor, **Embed → Latest Posts**.

Refreshing needs nothing else: WYSite's scheduled work runs from page views (see "Scheduled work" in
`edit/docs/plugins.md`). The visitor whose page view starts a refresh still sees the page as it was; the next one sees
the new post. **Refresh now** on the plugin's page checks at once.

## Settings (Latest Posts page)

| Setting | Default |
|---|---|
| Feed address | none: the plugin asks for one |
| Posts to show | 3 (1–12) |
| Which posts | All posts, or only posts with audio |
| Audio player | Show |
| Link text | "Read more". Leave empty to hide the link; titles are links too. |
| Time zone | the server's PHP default time zone; decides which day a post is dated |

One feed per site.

## Markup and styling

`ul.wysite-latest` holds one `li.wysite-latest__item` per post, each with an `article.wysite-latest__card` containing
`time.wysite-latest__date`, `h3.wysite-latest__title`, `p.wysite-latest__summary`, `audio.wysite-latest__audio` and
`a.wysite-latest__more`. Parts a post doesn't have are left out. `public/posts.css` gives a plain layout using
`:where()`, so any theme rule overrides it.

## Files

- `plugin.php`: settings, fetch, schedule, embed and the admin page.
- `lib/FeedReader.php`: the RSS and Atom reader.
- `lib/PostsView.php`: the HTML for the cards.
- `public/posts.css`: the plain styles.

Tests: `edit/tests/suites/latest-posts.php`.
