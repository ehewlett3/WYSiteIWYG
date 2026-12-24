// Shared-template edits must never overwrite {{TOKENS}}. The editor submits the rendered element, so saving the
// page title (<h1>{{TITLE}}</h1>) as a shared theme section used to write this page's title into the shared
// template, and every page of that kind got the same <h1>.
//
// Now the preview marks such elements as fields: the title is renamed in place (only this page's details change),
// other token-bearing parts are read-only with a pointer to where they are edited (the footer is a shared block,
// edited in place), and a hand-made template-scope save of the title is still refused by the server.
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
  const pagesBefore = { contact: site.read(site.seed.contact), home: site.read(site.seed.home) };
  const templatesBefore = { ...snapshot(site, "edit/templates"), ...snapshot(site, "edit/themes") };

  const context = await site.loginContext(browser);
  const page = await context.newPage();
  const watch = watchPage(page, site.url);
  await page.goto(site.previewUrl(site.seed.about));
  await page.waitForFunction(() => window.WYSITE_PREVIEW_CONTEXT !== undefined);

  const marks = await page.evaluate(() => ({
    h1: document.querySelector("main h1")?.getAttribute("data-wysite-field"),
    h1Tid: document.querySelector("main h1")?.hasAttribute("data-wysite-tid"),
    footer: document.querySelector("footer")?.getAttribute("data-wysite-field"),
  }));
  if (marks.h1 !== "title" || marks.h1Tid) problems.push({ check: "the page title is a title field, not a shared template element", marks });
  if (marks.footer !== "footer") problems.push({ check: "the footer is marked as a read-only footer field", marks });

  // Edit mode: double-click the title, rename it, press Enter.
  await page.dblclick("main h1");
  await page.waitForSelector("main h1.ws-title-editing");
  await page.keyboard.press("End");
  await page.keyboard.type(" CHANGED");
  await page.keyboard.press("Enter");
  await page.waitForFunction(() => !document.querySelector("main h1.ws-title-editing"));
  await page.waitForFunction(() => /Saved page title/.test(document.getElementById("ws-toast-stack")?.textContent ?? ""));

  const about = site.read(site.seed.about);
  if (!/<h1>[^<]* CHANGED<\/h1>/.test(about)) problems.push({ check: "the new title is in the About page's <h1>" });
  if (!/<title>[^<]* CHANGED/.test(about)) problems.push({ check: "the new title is in the About page's <title>" });
  if (!/WYSITE:META[^>]*title="[^"]* CHANGED"/.test(about)) problems.push({ check: "the new title is in the About page's details" });

  // Select mode: the footer's frame (theme markup around the shared footer block) says the footer is a shared block
  // edited in place; nothing opens. The block itself has its own edit button for administrators.
  await page.click('[data-ws-mode="select"]');
  await page.click("footer", { position: { x: 2, y: 2 } });
  await page.waitForFunction(() => /footer is a shared block/.test(document.getElementById("ws-toast-stack")?.textContent ?? ""));
  if (await page.$(".ws-modal, .pm-dropin")) problems.push({ check: "clicking the footer's frame opens no editor" });
  if ((await page.locator('.ws-block-triggers [data-ws-edit-block="site-footer"]').count()) !== 1) {
    problems.push({ check: "the shared footer block has its own edit button for administrators" });
  }

  // A hand-made shared-template save of the title element is refused, and nothing changes.
  const ctx = await page.evaluate(() => window.WYSITE_PREVIEW_CONTEXT);
  const res = await context.request.post(`${site.url}/edit/index.php?action=save-selection`, {
    data: {
      csrfToken: ctx.csrfToken, path: ctx.pageKey, scope: "template", tag: "h1",
      domPath: "html:1 > body:1 > main:1 > div:1 > header:1 > h1:1",
      templateHash: ctx.templateHash, html: "Everyone's title",
    },
    headers: { "X-CSRF-Token": ctx.csrfToken },
  });
  const body = await res.json().catch(() => ({}));
  if (res.ok() || !/every adopted page/i.test(body.error ?? "")) problems.push({ check: "a template-scope title save is refused with the reason", status: res.status(), body });

  for (const [name, path] of [["contact", site.seed.contact], ["home", site.seed.home]]) {
    if (site.read(path) !== pagesBefore[name]) problems.push({ check: `${path} is unchanged by the About page's title edit` });
  }
  const templatesAfter = { ...snapshot(site, "edit/templates"), ...snapshot(site, "edit/themes") };
  const changed = Object.keys({ ...templatesBefore, ...templatesAfter }).filter((file) => templatesBefore[file] !== templatesAfter[file]);
  if (changed.length) problems.push({ check: "no shared template or theme file changed", changed });
  if (!site.read(site.seed.contact).includes("<h1>Contact</h1>")) problems.push({ check: "Contact still shows its own title" });

  if (watch.pageErrors.length) problems.push({ check: "no uncaught errors", errors: watch.pageErrors });
  await context.close();
  return problems;
}
