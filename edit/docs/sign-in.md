# Signing in: authenticator codes and passkeys

Everyone signs in with a username and password. Each person can add either or both of these under
**Settings → My Account**. Both are optional, and nobody's sign-in changes until they add one.

| | What it does | What it protects against |
|---|---|---|
| **Authenticator codes** | After the password, WYSite asks for a 6-digit code from an app on your phone. | A stolen or guessed password. |
| **Passkey** | Signs you in with a fingerprint, face or device PIN: no password, no code. | Fake sign-in pages, and typing a password at all. |

A passkey doesn't switch your password off. For the most protection, turn on codes and use a passkey day to day.

## Authenticator codes

1. Under **My Account**, enter your password and press **Set up codes**.
2. Scan the picture with an authenticator app, or type the key into it.
3. Type the code the app shows. Codes turn on only after a correct one, so a failed setup can't lock you out.
4. Save the eight recovery codes. Each signs you in once in place of a code. They are shown only this once.

Turning codes on or off signs out your other browsers. Turning them off, or getting new recovery codes, takes your
password and a code.

## Passkeys

Under **My Account**, enter your password and press **Add a passkey**. You can have ten. A passkey needs an
https address with a domain name, and works only at the exact name where you made it (`www.example.org` and
`example.org` are different). If the site moves to another name, sign in with your password and add a new one.

If you lose a device, remove its passkey. That also signs out your other browsers.

## If someone loses their phone

In this order:

1. **A recovery code**, typed where the code goes.
2. **Another administrator**: **Settings → Users → Lost phone**. Make sure the request really comes from that person.
3. **The command line**: `php edit/cli.php two-step-reset <username>`

2 and 3 remove the person's codes and passkeys and sign them out everywhere. Their password then works by itself.

Without a command line, download `edit/storage/users.local.json`, delete that person's `totp_secret` line, keep the
rest exactly as it is (the file must stay valid JSON), and upload it again.

## Requiring codes for administrators

Off by default. To turn it on, add this to `edit/storage/config.local.php`:

```php
<?php
return ['require_two_step_for_admins' => true];
```

An administrator without codes can then still sign in with a password, but reaches only the setup under My Account
until codes are on. Delete the line to undo it.

## Limits on guessing

- Wrong passwords: 8 per username and 30 in all from one internet address per 15 minutes, and 50 per username per
  hour from everywhere together.
- Wrong codes: 6 per account per 15 minutes.

A browser that has signed in to an account before skips the hourly limit and has its own count of wrong codes, so
someone guessing at your account can't keep you out of it. A passkey isn't affected by either.

## Where it is stored

In `edit/storage/users.local.json`, which only the web server's user can read. Passkeys are public keys and recovery
codes are hashed. The authenticator key has to be readable to check codes, so treat
backups of this file as secret. An older WYSite ignores all of it and goes back to passwords alone. Sign-ins, wrong codes and changes are in **Settings → System → Recent Audit Log**.
