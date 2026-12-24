# Locks, shared blocks, area themes and Import after first use

This guide covers four features that keep a site from being changed by accident, and that let parts of it
look different.

## Editors and administrators

In **Settings → Users → Add User**, Editor is the default. These limits apply to existing Editor accounts after the update too.

| Task | Editor | Administrator |
|---|---|---|
| Create a page or post, upload an image, edit adopted content, change titles and publish drafts | Yes | Yes |
| View lock details and change own password | Yes | Yes |
| Change standalone HTML, create a homepage, change page type or visibility after creation | No | Yes |
| Change shared menus, footers, raw admin blocks, templates, plugins and site settings | No | Yes |
| Move, duplicate, unpublish, delete, restore revisions or run bulk actions | No | Yes |

Editors can publish any accessible adopted draft and update live content. Grant this role to trusted publishers. There is no approval queue. Full locks apply to both roles. [Member areas](member-areas.md) have separate provider checks for editing.

Resetting a password, changing a role, or deleting an account and re-creating the same name signs that account out everywhere. When you change your own password, the browser you used stays signed in and every other one is signed out.

People can add authenticator codes and passkeys to their own account: see [Signing in](sign-in.md).

## Locks

Locks are an **editing safeguard**, not visitor access control: they stop WYSite itself (people and bulk
tools) from changing pages. They never hide a page from visitors.

**Levels**

| Level | What it blocks |
|---|---|
| `none` | Nothing. Use it as an exception inside a locked folder. |
| `layout` | Adopting into the theme and import overwrites. In-place editing still works. |
| `full` | Every change: saves, moves, deletes, adoption, imports, bulk tools, embed re-renders, menu and footer propagation, rebuilds. The editor opens read-only and says why. |

**Rules** apply to the whole site (`""`), to a folder (`2019/`), or to one page (`about.html`). The nearest
rule wins: the page's own rule, then the deepest folder rule, then the site rule.

**Where to set them**
- **Settings → Locks** lists the rules and how many pages each covers. Editors can see the rules;
  only administrators can change them.
- On the command line:
  - `php edit/cli.php locks` lists the rules.
  - `php edit/cli.php lock <path> layout|full|none [--note=…]` adds or changes a rule.
  - `php edit/cli.php unlock <path> --confirm` removes one.
- The editor bar shows a 🔒 badge on a locked page.

**Unlocking is deliberate.** Any change that weakens what governs a path today is treated as an unlock:
removing a rule, lowering a level, or adding a `none` exception. WYSite first shows what the unlock makes
possible, and asks for confirmation:
- **A single page under a `layout` lock:** tick a checkbox.
- **A folder, the whole site, or any `full` lock:** tick the checkbox and type the path.
- **On the command line:** add `--confirm`.

Every lock and unlock is recorded in the audit log.

**When a bulk job meets locked pages,** it skips them and lists them in its result rather than failing.
Bulk jobs include menu sync, footer sync, rebuilds, search and replace, and Site Health fixes.

**Adoption never defaults to everything.**
- On the web, an empty selection is an error, and "all standalone pages" is an explicit choice that
  shows the page count.
- On the command line, `adopt` needs `--path=<key>` (repeatable) or `--all`.

## Shared blocks: the menu and the footer

The menu and the footer each live in one place: the active templates. Edit either one in place on any
adopted page, and the change goes to every template and every adopted page that uses the same theme.
- Standalone and `exclude_template` pages are never touched.
- Fully locked pages are skipped and counted in the result.
- Only administrators can edit the menu or footer.

In theme source files, `{{FOOTER}}` marks where the shared footer goes. A theme may also define more shared
blocks, such as a header strip or a sidebar, by marking them with type `shared`:

```html
<!-- WYSITE:BEGIN name="site-footer" type="shared" label="Footer" -->…<!-- WYSITE:END name="site-footer" -->
```

**Upgrading older sites.** On sites made before shared footers, the first administrator visit to Pages turns the footer
into a shared block once. A backup is taken first. You can also run it from the command line with
`php edit/cli.php upgrade`.

## Area themes

A folder of the site can use another theme. Set this under **Themes → Area themes**: give a folder such as
`archive/` and pick a theme other than the site's.

**What the area gets**
- The folder's adopted pages render from that theme's own active templates, in
  `edit/templates/<theme>/`, and its stylesheet, `/assets/site-<theme>.css`.
- The area has its own menu and footer. Every folder using the same theme shares them.
- The first time an area theme is published, it starts with a copy of the site's menu and footer.

**What stays the same**
- The rest of the site keeps the site theme.
- The blog index, tag pages and feeds always use the site theme.
- Member areas keep their own look, unless they have a member-area theme (see
  [member-areas.md](member-areas.md#member-area-themes)), which is never shared with a site folder.

**Rules for folders**
- Areas can't overlap or nest.
- WYSite's own folders, `assets/` and the blog can't be areas.
- A theme that an area uses can't be deleted.

**What saving does**
1. Takes a backup.
2. Publishes each area theme.
3. Removes the files of themes that no area uses any more.
4. Re-renders the adopted pages, so pages that leave an area go back to the site theme.

**Other tools know about areas**
- The theme customizer also republishes the area stylesheet.
- Search and Replace edits every theme's menu and footer.
- Backups include area templates.

A site without area themes works exactly as before, with one set of templates and `/assets/site.css`.

## Import after first use

Importing is how a site starts, and it is rarely needed again. Once one import has finished, Import is
**retired**:
- It leaves the sidebar. Open **Tools → Import** for the last-use date and **Open Import**. Individual pages still have adoption controls in Details.
- You can also retire it by hand with **Mark the import as done**, or `php edit/cli.php import-done`.

**When it's retired, another import needs a confirmation:**
- **Web:** a page that shows how many pages could be overwritten and how many are locked. You type
  `import` to go ahead.
- **Command line:** `--confirm`.
- **Adopting more than one page:** also needs confirmation.

These overrides are recorded in the audit log.
