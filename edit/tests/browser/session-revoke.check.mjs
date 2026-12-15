import assert from "node:assert/strict";

// Changing a password ends every other session of that account; the session that changed it stays signed in.
export default async function ({ browser, site }) {
  const here = await site.loginContext(browser);
  const elsewhere = await site.loginContext(browser);
  const url = action => site.url + "/edit/index.php?action=" + action;
  const signedIn = async ctx => (await (await ctx.request.get(url("session-status"))).json()).loggedIn === true;
  try {
    assert(await signedIn(here) && await signedIn(elsewhere));
    const form = await (await here.request.get(url("settings&tab=account"))).text();
    const token = form.match(/name="csrf_token" value="([^"]+)"/)?.[1];
    assert(token, "account form has a CSRF token");
    const next = site.seed.password + "-new";
    await here.request.post(url("settings-change-own-password"), {
      form: { csrf_token: token, current_password: site.seed.password, new_password: next, confirm_password: next },
      maxRedirects: 0,
    });
    assert(await signedIn(here), "the session that changed the password stays signed in");
    assert(!await signedIn(elsewhere), "another session of the same account is signed out");
    return [];
  } finally {
    await here.close();
    await elsewhere.close();
  }
}
