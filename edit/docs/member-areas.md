# Member areas

A member area is a folder of members-only pages. A separate membership app serves it, decides who can read
it, and decides who can edit it. WYSite only edits the pages.

WYSite has no visitor accounts of its own, and it doesn't serve these pages. It edits them in place and asks
the membership app, called the **provider** here, whether the person editing may do so.

## Requirements

- **The folder must be outside the public web root,** so the web server can't serve its pages directly.
  The provider serves them at a URL prefix, after its own sign-in check.
- **The PHP user that runs WYSite must be able to write to the folder.** See
  [DEPLOYMENT.md](../../DEPLOYMENT.md#member-areas-file-permissions).
- **The provider must answer two small JSON endpoints.** See *Provider contract* below.

## Setting up (administrators)

Set areas up under **Settings → Member areas**.

**For each area:**

| Field | Example | Notes |
|---|---|---|
| Id | `library` | Lowercase letters, digits and hyphens. |
| Label | `Library` | Shown in the dashboard. |
| Folder | `/srv/members/library` | Absolute; it must exist; not a symlink; outside the web root and `edit/`. |
| URL prefix | `/members/library/` | Where the provider serves the folder. |
| Edit permission | `library.edit` | The permission the provider checks. |
| Default lock | `layout` | `layout`, `none` or `full`; see [site-safeguards.md](site-safeguards.md#locks). Folder and page lock rules (`@library/…`) still apply. |

**For the provider:** the "me" and "can" addresses, the name of its session cookie, and a timeout (1–10
seconds; 3 by default).

Invalid settings are refused with the reason, and nothing is saved. Changing the provider needs your current
password, because the provider receives editors' session cookies.

### Fixing the settings on the server

Someone who gets into an administrator's account could still point an area or the provider somewhere else. To rule
that out, set them in `edit/storage/config.local.php`. The dashboard then shows them but can't change them, and
updates never touch the file. Either key can be left out.

```php
<?php
return [
    'membership_provider' => [
        'me_url' => 'https://example.org/members/api/v1/me',
        'can_url' => 'https://example.org/members/api/v1/can',
        'cookie_name' => 'members_session',
        'timeout_s' => 3,
    ],
    'member_areas' => [
        ['id' => 'library', 'label' => 'Library', 'dir' => '/srv/members/library', 'url_prefix' => '/members/library/',
         'edit_permission' => 'library.edit', 'default_lock' => 'layout'],
    ],
];
```

Make the file readable, but not writable, by the PHP user. This protects against a stolen dashboard password, not
against someone who can already run code as that user.

## Linking accounts

Each WYSite user who should edit member pages links their provider account once:
1. Sign in to the provider in the same browser.
2. Open **Settings → My Account → Link portal account**.

WYSite stores only the provider's stable account id, and the name and email shown for it. Administrators can
see the links under **Settings → Users**, and can unlink anyone. Linking and unlinking are recorded in the
audit log.

## Editing

The **Member areas** screen lists the pages of the areas you may edit and has a **New page** form.

**Opening a page asks the provider, and every save asks again.** People who may only read an area read it at its own
address, not in WYSite.

| WYSite role | Effect on member pages |
|---|---|
| Administrator | No extra rights. |
| Editor | No fewer rights. |

A page opens, and a save goes through, only if all of these are true:
1. The user's account is linked.
2. The provider says the browser is signed in as that same account.
3. The provider allows the area's edit permission on that page's URL.

**When that isn't so, the page doesn't open and WYSite says why:**
- the account isn't linked;
- the browser is signed out of the provider;
- the browser is signed in as someone else;
- the account isn't allowed to edit;
- the provider isn't answering.

**How member pages differ from site pages**
- **Editing modes:** in-place editing and in-place adoption, plus the area's own theme if it has one (see
  *Member-area themes* below). Member pages never take the site theme, menu, tags or blog features. They
  can't be moved, duplicated or unpublished from WYSite, but they can be deleted.
- **Preview:** loads the page's images and styles from its URL, with your
  sign-in to the provider.
- **New pages:** copied from `<folder>/_template.html`, with `{{TITLE}}` (or else the `<title>` text)
  set to the new title. In an area with its own theme they come from the theme instead. Without either,
  the screen explains why it can't create the page.
- **Images:** uploaded while editing go into `<folder>/media/`, with links relative to the page. They
  never go into the site's media library. The image picker shows only that area's media.
- **Ignored files:** names that start with `.` or `_`, the `media/` and `theme/` folders, and symlinks are
  never pages.
- **Kept private:** member pages stay out of the sitemap, feeds, menus, static export, Site Health
  report, and AI features.
- **Backups and history:** backups and page revisions include member pages, so only people who may edit every
  area in a backup can download it.
- **Shared blocks:** a block marked `type="shared"` (a header or footer) can be changed only by an
  administrator. Saving it on one page writes it to every other page in the area that carries the block,
  and to `_template.html`. Each page is checked like any other save and keeps a revision; a page that is
  fully locked, or that the provider won't let you edit, is left as it was and counted in the message.
- **Links:** the link picker lists the area's pages first (title and URL), in the folders the provider
  lets you edit (it asks once per folder, with the folder's URL), then the site's public pages.

### Member-area themes

A member area keeps its own look unless an administrator gives it a theme under **Themes → Member-area
themes**. Then:

- **Where the files go:** the theme's stylesheet (with the customizer's colours and fonts), its `assets/`
  and WYSite's content styles are published into the area's `theme/` folder. The provider serves them at
  `<url prefix>theme/` (for example `/members/library/theme/site.css`), so they need no public address. The
  area's own copy of the theme's page template is kept in `edit/templates/@<area id>/`, which is never
  served.
- **Which pages use it:** only pages adopted into it. On the **Member areas** screen an administrator picks
  **Use the area theme** for a page: its content blocks are kept (with who edited them), and everything else
  comes from the theme. The area's default `layout` lock rules this out until you make an exception for the
  page (a `none` rule under **Settings → Locks**). **Keep its own look** takes a page out again, keeping its
  HTML. New pages in the area come from the theme.
- **Shared blocks and the menu:** the theme's shared blocks (a header, a footer) and its menu are shared by
  the area's themed pages, and only administrators change them. A save on one page reaches the others and
  the area's template, and survives changes of theme. The first time a theme is published for an area, it
  starts with the site's menu and footer.
- **Saving the choice:** takes a backup, publishes the theme into the area, and re-renders the adopted pages
  (each keeps a revision). Pages that are locked, or that the provider won't let you edit, are left as they
  were and counted, so stay signed in to the provider. Going back to *its own look* removes the area's
  templates; the `theme/` folder stays, because pages adopted earlier still use it.
- **What member pages leave out:** no `<base>`, canonical or social-media tags, feed link, public CSP or
  WYSite's inline loader, because the provider serves them under its own (usually strict) CSP. For the same
  reason a theme whose page template has inline scripts, `on…=` attributes or `javascript:` links is refused
  for a member area. Load scripts from the theme's `assets/` with `<script src>`.
- **Editing:** a themed page is edited in place like any member page: its content blocks, and its shared
  blocks. Changes to the layout itself belong in the theme.

### Who edited what

Each save records, on the marker of every block it changed, who made the change and when (UTC):

```html
<!-- WYSITE:BEGIN name="notes" type="page" label="Notes" edited-by="Ada Lovelace" edited-at="2026-12-20T15:04Z" -->
```

- On member pages the name is the provider's (given and family name); elsewhere it is the WYSite username.
- Unchanged blocks keep their markers as they were; other attributes on a marker are kept.
- Tools that write pages themselves can mark their own blocks, for example `edited-by="ai:wiki-build"`, and
  later update only the blocks still marked as theirs. WYSite never records a person under a name that
  starts with `ai:`.
- **Settings → Member areas → Record who edited each block:** on member-area pages (the default), on
  every page, or off. Page creation, revision restores and shared-block saves are recorded too.

## Provider contract

WYSite makes two server-side `GET` requests to the provider. Each carries only the provider's cookie, as
`Cookie: <cookie name>=<value>` taken from the editor's current request, and an `Accept: application/json`
header. WYSite never stores, logs or forwards the cookie anywhere else. It doesn't follow redirects, reads at
most 64 KB, and treats any response other than `200` as "not answering". The requests go through WYSite's
SSRF guard, so the addresses must resolve to public IPs: no loopback or private addresses.

**Who is signed in: `GET <me_url>`**

```json
{"signed_in": true, "user": {"link_id": "a-stable-id", "given_name": "Ada", "family_name": "Lovelace", "email": "ada@example.org"}}
```

- `link_id` must be stable for the account and never reused for anyone else.
- A signed-out browser gets `{"signed_in": false}`.

**May they? `GET <can_url>?permission=<edit permission>&resource=<page URL>`**

```json
{"allowed": true}
```

- `resource` is the page's public path, such as `/members/library/history/founding.html`. A folder's
  `index.html` is sent as the folder, `/members/library/`.
- Anything other than a JSON `true` counts as not allowed.
- A missing `allowed` key counts as "not answering".

**What the provider is responsible for**
- serving the folder at the URL prefix, and refusing pages to people who may not read them;
- not serving `_template.html` and other `_`- or `.`-prefixed files;
- sending its session cookie on requests to the WYSite dashboard. For example, use cookie `Path=/` on the
  same host.
