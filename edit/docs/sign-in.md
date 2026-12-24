# Signing in: passkeys and authenticator codes

Everyone signs in with a username and password. Each person can add any of these under **Settings → My Account**.
All are optional, and nobody's sign-in changes until they add one.

| | What it does |
|---|---|
| **Passkey** | Signs you in with a fingerprint, face or device PIN: no password, no code. |
| **Ask for my passkey after my password** | A stolen password isn't enough: it needs your passkey too. No app or codes. |
| **Authenticator codes** | The same protection with a 6-digit code from an app on your phone, for people who prefer that. |

A passkey by itself doesn't switch your password off. For the most protection with the least trouble, add a passkey
and turn on **Ask for my passkey after my password**.

## Passkeys

Under **My Account**, enter your password and press **Add a passkey**. You can have ten. A passkey needs an
https address with a domain name, and works only at the exact name where you made it (`www.example.org` and
`example.org` are different).

**Ask for my passkey after my password** appears once you have a passkey. Turning it on gives you eight recovery
codes: each signs you in once, after your password, if you don't have your device. They are shown only this once.
Turning it on or off takes your password and signs out your other browsers.

If the site moves to another name, sign in with your password (and a recovery code, if it asks for your passkey) and
add a new passkey. If you lose a device, remove its passkey. That also signs out your other browsers.

## Authenticator codes

1. Under **My Account**, enter your password and press **Set up codes**.
2. Scan the picture with an authenticator app, or type the key into it.
3. Type the code the app shows. Codes turn on only after a correct one, so a failed setup can't lock you out.
4. Save the eight recovery codes. Each signs you in once in place of a code. They are shown only this once.

Turning codes on or off signs out your other browsers. Turning them off, or getting new recovery codes, takes your
password and a code. Signing in with a passkey never asks for a code.

## If someone loses their phone or passkey

In this order:

1. **A recovery code**, typed after the password.
2. **Another administrator**: **Settings → Users → Lost phone**. Make sure the request really comes from that person.
3. **The command line**: `php edit/cli.php two-step-reset <username>`

2 and 3 remove the person's codes and passkeys and sign them out everywhere. Their password then works by itself.

Without a command line, download `edit/storage/users.local.json`, delete that person's `totp_secret` and
`passkey_step` lines, keep the rest exactly as it is (the file must stay valid JSON), and upload it again.

## Requiring a second step for administrators

Off by default. To turn it on, add this to `edit/storage/config.local.php`:

```php
<?php
return ['require_two_step_for_admins' => true];
```

Either kind counts: a passkey after the password, or codes. An administrator with neither can still sign in with a
password, but reaches only the setup under My Account until one is on. Delete the line to undo it.

## Limits on guessing

- Wrong passwords: 8 per username and 30 in all from one internet address per 15 minutes, and 50 per username per
  hour from everywhere together.
- Wrong authenticator or recovery codes: 6 per account per 15 minutes.

A browser that has signed in to an account before skips the hourly limit and has its own count of wrong codes, so
someone guessing at your account can't keep you out of it. A passkey isn't affected by either.

## Where it is stored

In `edit/storage/users.local.json`, which only the web server's user can read. Passkeys are public keys and recovery
codes are hashed. The authenticator key has to be readable to check codes, so treat
backups of this file as secret. An older WYSite ignores all of it and goes back to passwords alone. Sign-ins, wrong codes and changes are in **Settings → System → Recent Audit Log**.
