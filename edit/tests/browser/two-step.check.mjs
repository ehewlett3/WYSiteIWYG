import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHmac } from "node:crypto";
import { watchPage } from "./lib.mjs";

// Authenticator codes and passkeys, in a real browser with a virtual fingerprint reader. Passkeys need "localhost", not an IP.
const USERS = "edit/storage/users.local.json";
const THROTTLE = "edit/storage/throttle.local.json";
const CONFIG = "edit/storage/config.local.php";

function totp(secret, shift = 0) {
  const bits = [...secret.replace(/\s/g, "")].map((c) => "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567".indexOf(c).toString(2).padStart(5, "0")).join("");
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const step = Buffer.alloc(8);
  step.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000) + shift));
  const mac = createHmac("sha1", key).update(step).digest();
  return String((mac.readUInt32BE(mac[19] & 15) & 0x7fffffff) % 1000000).padStart(6, "0");
}

export default async function ({ browser, site }) {
  const base = `http://localhost:${site.port}/edit/index.php?action=`;
  const { user, password } = site.seed;
  const users = () => JSON.parse(site.read(USERS));
  const patchUser = (changes) => { const all = users(); Object.assign(all[user], changes); site.write(USERS, JSON.stringify(all)); };
  const freshCodes = () => patchUser({ totp_last_step: 0 }); // so the test needn't wait 30 seconds between codes
  const contexts = [];
  const open = async () => {
    const context = await browser.newContext();
    contexts.push(context);
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    page.watch = watchPage(page, `http://localhost:${site.port}`);
    await page.goto(base + "login");
    return page;
  };
  const submitPassword = async (page, pw = password) => {
    await page.fill('[name="username"]', user);
    await page.fill('[name="password"]', pw);
    await page.click('button:text-is("Sign in")');
  };
  const submitCode = async (page, code) => {
    await page.fill('[name="code"]', code);
    await page.click('button:text-is("Sign in")');
    await page.waitForLoadState();
  };
  const signedIn = async (page) => (await (await page.request.get(base + "session-status")).json()).loggedIn;
  const at = (page, action) => assert(page.url().includes("action=" + action), `expected ${action}, at ${page.url()}`);
  const flash = (page) => page.locator(".ws-flash:visible").first().innerText();
  const authenticator = async (page) => {
    const cdp = await page.context().newCDPSession(page);
    await cdp.send("WebAuthn.enable");
    const { authenticatorId } = await cdp.send("WebAuthn.addVirtualAuthenticator", { options: {
      protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true,
    } });
    return { cdp, authenticatorId };
  };

  try {
    // Nobody has opted in: the page and the sign-in are as they always were.
    const page = await open();
    assert.equal(await page.locator("[data-ws-passkey-get]").count(), 0, "no passkey button until someone has a passkey");
    await submitPassword(page);
    at(page, "pages");

    // Set codes up. A wrong password or code changes nothing.
    await page.goto(base + "settings&tab=account");
    const start = page.locator('form[action*="account-two-step-start"]');
    await start.locator('[name="current_password"]').fill("wrong-password");
    await start.locator("button").click();
    assert.match(await flash(page), /incorrect/);
    await start.locator('[name="current_password"]').fill(password);
    await start.locator("button").click();
    const secret = await page.locator("[data-ws-totp-secret]").innerText();
    assert(await page.locator("[data-ws-qr] svg").isVisible());
    await page.fill('[name="code"]', "000000");
    await page.click('button:text-is("Turn on")');
    assert.match(await flash(page), /nothing has changed/);
    assert.equal(users()[user].totp_secret, undefined);
    await page.fill('[name="code"]', totp(secret, -1));
    await page.click('button:text-is("Turn on")');
    const recovery = (await page.locator("[data-ws-recovery-codes] pre").innerText()).trim().split(/\s+/);
    assert.equal(recovery.length, 8);
    assert(await signedIn(page), "turning codes on keeps this browser signed in");
    await page.reload();
    assert.equal(await page.locator("[data-ws-recovery-codes]").count(), 0, "recovery codes are shown once");

    // The right password alone signs nobody in, on any route.
    const second = await open();
    await submitPassword(second);
    at(second, "login-code");
    assert.equal(await signedIn(second), false);
    for (const action of ["pages", "settings&tab=users", "preview&path=index.html", "tools"]) {
      const res = await second.request.get(base + action, { maxRedirects: 0 });
      assert(res.status() === 303 && res.headers().location.endsWith("action=login"), `${action} is closed while a code is owed`);
    }
    await second.goto(base + "login-code");
    await submitCode(second, "123");
    assert.match(await flash(second), /didn’t work/);
    await submitCode(second, totp(secret, -1));
    assert.match(await flash(second), /didn’t work/, "a used code is refused");
    const code = totp(secret);
    await submitCode(second, code);
    at(second, "pages");
    const third = await open();
    await submitPassword(third);
    await submitCode(third, code);
    assert(!await signedIn(third), "the same code doesn't work in a second browser");

    // A recovery code works once.
    await submitCode(third, recovery[0]);
    at(third, "pages");
    assert.match(await flash(third), /7 left/);
    const fourth = await open();
    await submitPassword(fourth);
    await submitCode(fourth, recovery[0]);
    assert(!await signedIn(fourth));

    // A password change ends a half-finished sign-in.
    patchUser({ session_gen: "f".repeat(32) });
    freshCodes();
    await submitCode(fourth, totp(secret));
    at(fourth, "login");
    assert(!await signedIn(fourth));
    assert(!await signedIn(page), "and every full session");

    // Six wrong codes stop new browsers, whichever cookies they start with; a browser that has signed in before still gets in.
    site.write(THROTTLE, "{}");
    for (let i = 0; i < 2; i++) {
      const guesser = await open();
      await submitPassword(guesser);
      for (let n = 0; n < 3; n++) await submitCode(guesser, "111");
    }
    freshCodes();
    const fifth = await open();
    await submitPassword(fifth);
    await submitCode(fifth, totp(secret));
    assert.match(await flash(fifth), /Too many/);
    await second.goto(base + "login");
    await submitPassword(second);
    await submitCode(second, totp(secret));
    at(second, "pages");
    site.write(THROTTLE, "{}");

    // Add a passkey: the wrong password makes none.
    const key = await authenticator(second);
    const stored = async () => (await key.cdp.send("WebAuthn.getCredentials", { authenticatorId: key.authenticatorId })).credentials.length;
    await second.goto(base + "settings&tab=account");
    const add = second.locator("[data-ws-passkey-create]");
    await add.locator("[data-ws-passkey-password]").fill("wrong-password");
    await add.locator("button").click();
    await second.waitForSelector("[data-ws-passkey-error]:visible");
    assert.equal(await stored(), 0);
    await add.locator("[data-ws-passkey-password]").fill(password);
    await add.locator("button").click();
    await second.waitForSelector("[data-ws-passkey]");
    assert.equal(users()[user].passkeys.length, 1);

    // It signs in by itself, and the same signed answer can't be sent twice.
    const signOut = (p) => p.click('form[action*="action=logout"] button');
    let sent = null;
    second.on("request", (r) => { if (r.url().includes("action=login-passkey")) sent = r.postData(); });
    await signOut(second); // the quiet request behind the username box: the virtual reader answers it at once
    await second.waitForURL(/action=pages/);
    assert(await signedIn(second));
    assert.equal(users()[user].passkeys[0].sign_count > 1, true, "the passkey's counter is kept");
    assert(sent, "the passkey form was sent");
    const replay = new URLSearchParams(sent);
    const other = await open();
    replay.set("csrf_token", await other.locator('[name="csrf_token"]').first().inputValue());
    await other.request.post(base + "login-passkey", { form: Object.fromEntries(replay), maxRedirects: 0 });
    assert(!await signedIn(other), "a captured answer is useless in another browser");
    const own = await second.request.get(base + "settings&tab=account");
    replay.set("csrf_token", (await own.text()).match(/name="csrf_token" value="([^"]+)"/)[1]);
    const again = await second.request.post(base + "login-passkey", { form: Object.fromEntries(replay), maxRedirects: 0 });
    assert(!again.headers().location.includes("action=pages"), "and used up in its own");

    // The passkey also stands in for the code after a password.
    await second.goto(base + "settings&tab=account");
    await signOut(second);
    // Without a passkey for this address on offer, the sign-in page has no button.
    const saved = users()[user].passkeys;
    patchUser({ passkeys: [{ ...saved[0], rp_id: "elsewhere.example" }] });
    await second.goto(base + "login");
    assert.equal(await second.locator("[data-ws-passkey-get]").count(), 0);
    await submitPassword(second);
    patchUser({ passkeys: saved });
    await second.goto(base + "login-code");
    await second.click("[data-ws-passkey-button]");
    await second.waitForURL(/action=pages/);

    // Lost phone: the command line puts the account back to its password.
    const out = execFileSync(process.env.PHP || "php", [`${site.root}/edit/cli.php`, "two-step-reset", user], { encoding: "utf8" });
    assert.match(out, /password alone/);
    assert(!await signedIn(second));
    await other.goto(base + "login");
    await submitPassword(other);
    at(other, "pages");

    // A passkey as the second step, with no authenticator app: password, then passkey.
    const keyed = await open();
    const { cdp, authenticatorId } = await authenticator(keyed);
    await submitPassword(keyed);
    await keyed.goto(base + "settings&tab=account");
    assert.equal(await keyed.locator("[data-ws-passkey-step]").count(), 0, "not offered before there is a passkey");
    await keyed.fill("[data-ws-passkey-password]", password);
    await keyed.click('button:text-is("Add a passkey")');
    await keyed.waitForSelector("[data-ws-passkey]");
    await submitPassword(await (async () => { await other.goto(base + "logout"); await other.context().clearCookies(); await other.goto(base + "login"); return other; })());
    at(other, "pages"); // a passkey alone doesn't change the password sign-in
    const step = keyed.locator("[data-ws-passkey-step]");
    await step.locator('[name="current_password"]').fill("wrong-password");
    await step.locator("button").click();
    assert.match(await flash(keyed), /incorrect/);
    assert.equal(users()[user].passkey_step, undefined);
    await step.locator('[name="current_password"]').fill(password);
    await step.locator("button").click();
    const spare = (await keyed.locator("[data-ws-recovery-codes] pre").innerText()).trim().split(/\s+/);
    assert.equal(spare.length, 8);
    assert.equal(users()[user].totp_secret, undefined, "no authenticator app is involved");
    await keyed.locator("[data-ws-passkey] button").click();
    await keyed.click("#ws-confirm-ok");
    assert.match(await flash(keyed), /only passkey/, "the last passkey can't be removed while it is the second step");
    assert.equal(users()[user].passkeys.length, 1);
    await other.goto(base + "login");
    await submitPassword(other);
    at(other, "login-code");
    assert.equal(await signedIn(other), false, "the password alone no longer signs in");
    await submitCode(other, spare[0]);
    at(other, "pages");
    await cdp.send("WebAuthn.setAutomaticPresenceSimulation", { authenticatorId, enabled: false }); // no quiet sign-in
    await signOut(keyed);
    await submitPassword(keyed);
    at(keyed, "login-code");
    assert.equal(await signedIn(keyed), false);
    await cdp.send("WebAuthn.setAutomaticPresenceSimulation", { authenticatorId, enabled: true });
    await keyed.click("[data-ws-passkey-button]");
    await keyed.waitForURL(/action=pages/);

    // It counts where a second step is required, and can't be turned off there.
    site.write(CONFIG, "<?php return ['require_two_step_for_admins' => true];\n");
    await keyed.goto(base + "pages");
    at(keyed, "pages");
    await keyed.goto(base + "settings&tab=account");
    assert.equal(await step.locator("button").count(), 0);
    site.write(CONFIG, "<?php return [];\n");
    await keyed.goto(base + "settings&tab=account");
    await step.locator('[name="current_password"]').fill(password);
    await step.locator("button").click();
    await other.context().clearCookies();
    await other.goto(base + "login");
    await submitPassword(other);
    at(other, "pages");

    // With codes required, an administrator without them reaches only the setup and signing out.
    site.write(CONFIG, "<?php return ['require_two_step_for_admins' => true];\n");
    const required = await open();
    await submitPassword(required);
    at(required, "settings&tab=account");
    for (const action of ["pages", "settings&tab=users", "settings", "themes", "tools", "preview&path=index.html"]) {
      const res = await required.request.get(base + action, { maxRedirects: 0 });
      assert(res.status() === 303 && res.headers().location.endsWith("tab=account"), `${action} waits for the setup`);
    }
    await required.fill('form[action*="account-two-step-start"] [name="current_password"]', password);
    await required.click('form[action*="account-two-step-start"] button');
    await required.fill('[name="code"]', totp(await required.locator("[data-ws-totp-secret]").innerText()));
    await required.click('button:text-is("Turn on")');
    await required.goto(base + "pages");
    at(required, "pages");
    assert.equal(await required.locator("text=Set one up here").count(), 0);

    return [page, second, required, keyed].flatMap((p) => [
      ...p.watch.pageErrors, ...p.watch.consoleErrors.filter((e) => !/403/.test(e)),
    ].map((message) => ({ check: "no script or CSP errors", message })));
  } finally {
    await Promise.all(contexts.map((c) => c.close()));
  }
}
