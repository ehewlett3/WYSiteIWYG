import assert from "node:assert/strict";

export default async function ({ browser, site }) {
  const admin = await site.loginContext(browser);
  const editor = await browser.newContext({ viewport: { width: 375, height: 780 } });
  const url = action => site.url + "/edit/index.php?action=" + action;
  try {
    const owner = await admin.newPage();
    await owner.goto(url("pages"));
    await owner.check("#ws-select-all");
    await owner.fill("#ws-pages-search", "About Us");
    assert.equal(await owner.locator('input[name="paths[]"]:checked').count(), 1);
    await owner.click('[value="delete"]');
    assert(await owner.isVisible("#ws-confirm-dialog"));
    await owner.keyboard.press("Escape");
    assert(site.exists(site.seed.about));
    await owner.goto(url("settings&tab=users"));
    await owner.click('[data-ws-open-dialog="ws-user-create-dialog"]');
    const modal = owner.locator("#ws-user-create-dialog");
    assert.equal(await modal.locator("[name=is_admin]").inputValue(), "0");
    await modal.locator("[name=username]").fill("writer");
    await modal.locator("[name=password]").fill(site.seed.password);
    await modal.locator("[type=submit]").click();
    await owner.waitForSelector("td:text-is('writer')");
    const page = await editor.newPage();
    page.setDefaultTimeout(6000);
    await page.goto(url("login"));
    await page.fill("[name=username]", "writer");
    await page.fill("[name=password]", site.seed.password);
    await page.click("button[type=submit]");
    await page.waitForURL(/action=pages/);
    assert.equal(await page.locator("#ws-bulk-form, .ws-nav a[href*='action=tools'], .ws-nav a[href*='action=import'], tr[data-mode=standalone]").count(), 0);
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.click("#ws-mobile-menu");
    await page.keyboard.press("Escape");
    assert.equal(await page.getAttribute("#ws-mobile-menu", "aria-expanded"), "false");
    await page.click('[data-ws-open-dialog="ws-create-page-dialog"]');
    assert(!await page.isVisible("#ws-post-fields"));
    await page.fill("#ws-new-title", "Letter");
    await page.click("#ws-create-page-dialog [type=submit]");
    await page.waitForURL(/action=preview/);
    assert.equal(await page.locator("[data-ws-mode=arrange], [data-ws-edit-block=main-menu]").count(), 0);
    const ctx = await page.evaluate(() => window.WYSITE_PREVIEW_CONTEXT);
    assert(ctx.isDraft && !ctx.isAdmin && ctx.isAdopted);
    const post = (action, data) => editor.request.post(url(action), {
      data: { path: ctx.pageKey, ...data }, headers: { "X-CSRF-Token": ctx.csrfToken },
    });
    for (const action of ["save-selection", "delete-page", "bulk-pages", "move-page", "revision-restore", "plugin-do", "settings-save-site", "save-component-css"]) {
      assert.equal((await post(action, {})).status(), 403, action);
    }
    for (const data of [{ name: "main-menu" }, { path: "plain.html", name: "page-content" }]) {
      assert(!(await post("save-block", data)).ok());
    }
    assert(!(await editor.request.get(site.previewUrl("plain.html"))).ok());
    assert((await post("save-block", { name: "page-content", html: "<p>Our news</p>", baseHash: ctx.fileHash })).ok());
    await page.click(".ws-bar__right a:text-is('Details')");
    assert.equal(await page.locator('[name=exclude_template], form[action*="delete-page"]').count(), 0);
    await page.click('form[action*="publish-draft"] button');
    assert.match(site.read("letter/index.html"), /Our news/);
    return [];
  } finally {
    await admin.close();
    await editor.close();
  }
}
