// Exercise the actual distribution and install form. PHP's single-threaded test server
// cannot answer its own HTTP probes. Apache protection needs a separate host check.
import assert from "node:assert/strict";
export const release = true;

export default async function ({ browser, site }) {
  for (const name of ["storage/.htaccess", "templates/.htaccess", "storage/probe.json", "src/release.json"]) {
    assert(site.exists("edit/" + name), name);
  }
  assert(!site.exists("edit/tests") && !site.exists("edit/storage/users.local.json"));
  const context = await browser.newContext();
  try {
    const page = await context.newPage();
    await page.goto(site.url + "/edit/");
    assert(await page.locator("[name=install_demo]").isChecked());
    await page.fill("[name=username]", "setup-owner");
    await page.fill("[name=password]", "disposable-test-password");
    await page.fill("[name=password_confirm]", "disposable-test-password");
    await page.click("button[type=submit]");
    await page.waitForURL(/action=pages/);
    assert(site.exists("edit/templates/page.html"));
    assert.match(site.read("index.html"), /Welcome/);
    assert.equal((await context.request.get(site.url + "/assets/site.css")).status(), 200);
    await page.goto(site.previewUrl("index.html"));
    await page.waitForSelector("[data-ws-slot=page-content]");
    return [];
  } finally {
    await context.close();
  }
}
