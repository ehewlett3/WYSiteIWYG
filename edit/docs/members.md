# Members: sign-in and protected folders

The Members plugin lets visitors have accounts on your site. You can keep parts of the site (for example an uploaded wiki or a set of files) for signed-in members only, and choose which groups may see each part. Visitors sign in at `/members/login`.

Members does not email anyone. You create accounts yourself, or send invitation and reset links by hand.

## Turn it on

1. Check that the server has PHP's `pdo_sqlite` extension. Without it, the plugin shows "requirements missing" and does not start.
2. Go to **Settings → Plugins**, and enable **Members**.
3. Open **Members** in the dashboard menu.

When Members is enabled, `/members/` is part of your site. Its pages use your site's current theme, so they look like the rest of the site. Disabling Members turns off sign-in and makes every protected folder answer "not found", so nothing is published by accident. Re-enable it to restore access.

## Pages visitors see

- `/members/login`: sign in. Signed-out visitors who open a protected folder are sent here, and sent back afterwards.
- `/members/account`: change the display name and password (at least 10 characters).
- `/members/register`: create an account. This page only works with an invitation link, or when registration is set to "Open".
- `/members/reset?token=…`: set a new password, from a reset link you were given.

Failed sign-ins are throttled, so repeated guessing is slowed down.

## Registration

**Settings → Plugins → Members** sets how new accounts are made:

- **Closed** (default): only administrators create accounts.
- **By invitation**: you make single-use links, and each link can add the new person to chosen groups.
- **Open**: anyone can register. Each new account waits as *pending* until an administrator approves it.

An invitation link works in any mode. The Members page warns you when accounts are waiting for approval.

Invitation links last 7 days by default, and reset links 24 hours. Both periods can be changed in the same settings.

## Adding people

Open **Members** in the dashboard. The page has these sections:

- **Members**: search, filter by status (Active, Pending, Disabled), and change a row's status, groups or details, then click **Save**.
- **Add a member**: username, display name, email (optional), a password of at least 10 characters, and groups.
- **Invitations**: write a note (who the link is for), tick the groups to join, and click **Create invitation link**. Copy the link and send it yourself. It works once. Remove an invitation to revoke it.
- **Groups**: add a group with a name made of lowercase letters, digits, `-` and `_`, and a label. Groups are then ticked on each member's row. The built-in group `editors` cannot be deleted.

Other buttons on a member's row:

- **Approve** (pending accounts): makes the account active.
- **Password reset link** (accounts made in Members): makes a one-time link. Copy it and send it yourself. It expires after the reset period.
- **Delete**: removes the account.

Set a member to **Disabled** to stop sign-in without deleting the account.

## Protecting a folder

Use this for a folder of the site that holds files you want to keep for members, such as an uploaded wiki.

1. Open **Members**, then **Protected folders**.
2. Enter the folder of the site, for example `wiki`. It must already exist.
3. Tick the groups that may open it. If you tick none, every signed-in member may open it.
4. Click **Protect folder**.

After you protect a folder, Members checks it by requesting a file in it without signing in. The result shows on the page:

- If the server refuses the file, the folder is protected.
- If the server serves the file, the check fails and shows the nginx rule to add. Apache reads the `.htaccess` that Members writes into the folder, so the rule is needed only on servers that ignore `.htaccess` (nginx, Caddy, `php -S`). Add the rule, reload the server, and run the check again.

To stop protecting a folder, use **Make public again** on its row. The folder then serves its files to everyone.

What members get from a protected folder:

- Ordinary files (HTML, images, CSS, PDFs and so on) are served only to signed-in members of an allowed group. The response is marked private and is not cached by shared caches.
- PHP files are never served from a protected folder. If an app in the folder is written in PHP, the app must load Members itself. The **For a separate PHP app** section on the Members page shows the snippet. It looks like this, with the path filled in for your site:

  ```php
  <?php
  $members = require '/path/to/webroot/edit/plugins/members/include.php';
  $members->require(); // or $members->require(['staff']) for a group
  ```

  `require()` sends signed-out visitors to the sign-in page. With a group list, members outside the groups get a "You do not have access" message.

- Protected folders are left out of the site's page scans, its sitemap and imports.

## What editors see

- **Administrators** manage Members, and they belong to every group.
- **Other editors** cannot open the Members page. They do see protected folders when they sign in on `/members/login` with their editor username and password. They are in the built-in `editors` group, so a folder that allows `editors` opens for them.
- An editor account signed in on `/members/login` appears in the Members list with the source "editor". Its groups follow the editor's role, and it has no password stored in Members.

## Limits

- **No email.** Invitation and reset links are copied and sent by hand.
- **No HTTP Range requests** on protected files. Video seeking and resumable downloads don't work there, so put large media in a folder you don't protect, or stream it some other way.
- Protected folders need the server to honour the rules Members writes. On nginx, Caddy and `php -S` you add the rule that the check shows. See [DEPLOYMENT.md](../../DEPLOYMENT.md#members-and-protected-folders).
- Members stores its accounts in `edit/storage/plugins/members/data.sqlite`. The folder `edit/storage/` must not be publicly readable.
