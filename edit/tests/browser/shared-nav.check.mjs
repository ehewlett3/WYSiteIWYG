// Shared navigation: editing the main menu on one adopted page in the editor must rewrite the menu on every other
// adopted page, keep each page's own aria-current, and leave hand-made pages byte-identical.
import { watchPage } from "./lib.mjs";

const HAND_MADE = ["plain.html", "docs/guide.html", "imported/index.html"];

export default async function ({ browser, site }) {
  const problems = [];
  const adopted = [site.seed.home, site.seed.about, site.seed.contact];
  const handMadeBefore = Object.fromEntries(HAND_MADE.map((file) => [file, site.read(file)]));
  const contactBefore = site.read(site.seed.contact);

  const context = await site.loginContext(browser);
  const page = await context.newPage();
  const watch = watchPage(page, site.url);
  await page.goto(site.previewUrl(site.seed.about));
  await page.waitForFunction(() => window.WYSITE_PREVIEW_CONTEXT !== undefined);

  // The block's own edit button (a double-click on a menu link would follow the link).
  await page.click('[data-ws-edit-block="main-menu"]');
  await page.waitForSelector(".pm-dropin");
  await page.click('.pm-dropin [aria-label="Toggle HTML source"]');
  const source = page.locator(".pm-sourceEditor");
  const menu = await source.inputValue();
  if (!menu.includes("</ul>")) problems.push({ check: "the menu opens as a list in the source view", menu });
  await source.fill(menu.replace(/<\/ul>\s*$/, '<li><a href="events/">Events</a></li></ul>'));
  await page.click(".pm-btn--save");
  await page.waitForSelector(".ws-toast:has-text('propagated to')");
  const toast = await page.$eval(".ws-toast", (el) => el.textContent);
  if (!/propagated to [2-9]/.test(toast)) problems.push({ check: "the editor reports the other adopted pages it updated", toast });

  for (const path of adopted) {
    const html = site.read(path);
    if (!html.includes('<a href="events/">Events</a>')) problems.push({ check: `${path} has the new menu link`, menu: html.match(/<ul class="main-menu">.*?<\/ul>/s)?.[0] });
  }
  const contactAfter = site.read(site.seed.contact);
  if (!/<a href="contact\/" aria-current="page"[^>]*>Contact<\/a>/.test(contactAfter)) {
    problems.push({ check: "each page keeps aria-current on its own menu entry", menu: contactAfter.match(/<ul class="main-menu">.*?<\/ul>/s)?.[0] });
  }
  if (/aria-current="page"[^>]*>Events/.test(contactAfter)) problems.push({ check: "the new link is not marked current on other pages" });
  // Outside the menu the other pages must be unchanged: swapping the menu back gives the original bytes.
  const menuOf = (html) => html.match(/<!-- WYSITE:BEGIN name="main-menu".*?<!-- WYSITE:END name="main-menu" -->/s)?.[0] ?? "";
  if (contactAfter.replace(menuOf(contactAfter), "") !== contactBefore.replace(menuOf(contactBefore), "")) {
    problems.push({ check: "only the menu block changed on the other adopted pages" });
  }
  for (const file of HAND_MADE) {
    if (site.read(file) !== handMadeBefore[file]) problems.push({ check: `${file} (not adopted) is untouched by menu edits` });
  }

  // The public pages show the link too.
  await page.goto(`${site.url}/contact/`);
  if ((await page.locator('a[href="events/"]').count()) !== 1) problems.push({ check: "the public Contact page shows the new link" });

  if (watch.pageErrors.length) problems.push({ check: "no uncaught errors", errors: watch.pageErrors });
  await context.close();
  return problems;
}
