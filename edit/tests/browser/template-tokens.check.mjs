// Shared-template edits must never overwrite {{TOKENS}}. The editor submits the rendered element, so saving the
// page title (<h1>{{TITLE}}</h1>) used to write this page's title into the shared template and every page of that
// kind got the same <h1>. Now such a save is refused: nothing on disk may change and the editor must say why.
import { readdirSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { watchPage } from "./lib.mjs";

function snapshot(site, dir) {
  const out = {};
  const walk = (rel) => {
    for (const entry of readdirSync(join(site.root, rel), { withFileTypes: true })) {
      const next = `${rel}/${entry.name}`;
      if (entry.isDirectory()) walk(next);
      else out[next] = readFileSync(join(site.root, next), "utf8");
    }
  };
  walk(dir);
  return out;
}

export default async function ({ browser, site }) {
  const problems = [];
  const pagesBefore = { about: site.read(site.seed.about), contact: site.read(site.seed.contact), home: site.read(site.seed.home) };
  const templatesBefore = { ...snapshot(site, "edit/templates"), ...snapshot(site, "edit/themes") };

  const context = await site.loginContext(browser);
  const page = await context.newPage();
  const watch = watchPage(page, site.url);
  await page.goto(site.previewUrl(site.seed.about));
  await page.waitForFunction(() => window.WYSITE_PREVIEW_CONTEXT !== undefined);

  await page.click('[data-ws-mode="select"]');
  await page.click("main h1");
  await page.waitForSelector(".ws-modal");
  await page.click('.ws-modal button:text-is("Edit shared section")');
  await page.waitForSelector(".pm-dropin");
  await page.click("main h1");
  await page.keyboard.press("End");
  await page.keyboard.type(" CHANGED");
  await page.click(".pm-btn--save");

  // Either the server refuses (the editor stays open with the reason) or the save is a no-op; what matters is the disk.
  await page.waitForFunction(() => document.querySelector(".pm-popover--error, .ws-toast--error") || !document.querySelector(".pm-dropin"));
  const message = await page.evaluate(() => (document.querySelector(".pm-popover--error") || document.querySelector(".ws-toast--error"))?.textContent ?? "");
  if (!/every adopted page/i.test(message)) problems.push({ check: "the editor explains why the shared title cannot be saved", message });

  for (const [name, path] of [["about", site.seed.about], ["contact", site.seed.contact], ["home", site.seed.home]]) {
    if (site.read(path) !== pagesBefore[name]) problems.push({ check: `${path} is unchanged by the refused title edit` });
  }
  const templatesAfter = { ...snapshot(site, "edit/templates"), ...snapshot(site, "edit/themes") };
  const changed = Object.keys({ ...templatesBefore, ...templatesAfter }).filter((file) => templatesBefore[file] !== templatesAfter[file]);
  if (changed.length) problems.push({ check: "no shared template or theme file changed", changed });
  if (!site.read(site.seed.contact).includes("<h1>Contact</h1>")) problems.push({ check: "Contact still shows its own title" });

  if (watch.pageErrors.length) problems.push({ check: "no uncaught errors", errors: watch.pageErrors });
  await context.close();
  return problems;
}
