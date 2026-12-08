// Editing a standalone hand-made page in place: select a section in the UI (Arrange, then the section breadcrumb,
// then Edit), type in the editor, save, and check the file on disk. Only the edited section may change; every byte
// before and after it (odd spacing, attributes, entities, the other sections) must be identical.
// Also checks that a stale save is refused and that no editor chrome leaks into the file.
import { arrangeSelect, watchPage } from "./lib.mjs";

export default async function ({ browser, site }) {
  const problems = [];
  const context = await site.loginContext(browser);
  const page = await context.newPage();
  const watch = watchPage(page, site.url);

  const before = site.read("plain.html");
  const open = '<section id="two" class="b">';
  const start = before.indexOf(open) + open.length;
  const end = before.indexOf("</section>", start);
  if (start < open.length || end < 0) throw new Error("Fixture plain.html no longer has section #two");
  const head = before.slice(0, start);
  const tail = before.slice(end);

  await page.goto(site.previewUrl("plain.html"));
  await page.waitForFunction(() => window.WYSITE_PREVIEW_CONTEXT !== undefined);

  await arrangeSelect(page, "#two p", "section");
  const selected = await page.$eval(".ws-arrange-selected", (el) => el.id);
  if (selected !== "two") problems.push({ check: "the section breadcrumb selects section #two", selected });
  await page.click(".ws-arrange-btn--primary");
  await page.waitForSelector(".pm-dropin");

  await page.click("#two p");
  await page.keyboard.press("End");
  await page.keyboard.type(" Typed in the browser check.");
  await page.click(".pm-btn--save");
  await page.waitForSelector(".ws-toast:has-text('Saved section in place')");
  await page.waitForSelector(".pm-dropin", { state: "detached" });

  const after = site.read("plain.html");
  if (after === before) {
    problems.push({ check: "saving writes the edited section to disk" });
  } else {
    if (!after.startsWith(head)) problems.push({ check: "bytes before the edited section are identical", before: head.slice(-80), after: after.slice(0, head.length).slice(-80) });
    if (!after.endsWith(tail)) problems.push({ check: "bytes after the edited section are identical", before: tail.slice(0, 80), after: after.slice(-tail.length).slice(0, 80) });
    const inner = after.slice(head.length, after.length - tail.length);
    if (!inner.includes("Second section text. Typed in the browser check.")) problems.push({ check: "the typed text is inside the edited section", inner });
    if (!inner.includes("<h2>Second</h2>")) problems.push({ check: "the rest of the edited section is kept", inner });
    if (/ws-|pm-|contenteditable/.test(inner)) problems.push({ check: "no editor chrome is written into the file", inner });
    // KNOWN BUG: Arrange mode adds and removes "ws-arrange-selected" with classList, which leaves class="" on elements
    // that had no class (here the <p> clicked before the breadcrumb moved the selection up). The empty attribute is then
    // part of the section's innerHTML that gets saved.
    if (/\sclass(=""|=''|[\s>])/.test(inner)) {
      problems.push({ known: "arrange-empty-class", check: "no empty class attribute is written into the file", inner });
    }
  }

  // A second tab holding the old file hash must be refused, and the file must stay as saved.
  const stale = await page.evaluate(async () => {
    const ctx = window.WYSITE_PREVIEW_CONTEXT;
    const res = await fetch(`${ctx.appUrl}/index.php?action=save-selection`, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": ctx.csrfToken },
      body: JSON.stringify({ csrfToken: ctx.csrfToken, path: ctx.pageKey, scope: "page", domPath: "html:1 > body:1 > footer:1", baseHash: "0".repeat(40), html: "<p>stale</p>" }),
    });
    return res.status;
  });
  if (stale !== 409) problems.push({ check: "a save made against an old file version is refused with 409", status: stale });
  if (site.read("plain.html") !== after) problems.push({ check: "a refused save leaves the file untouched" });

  if (watch.pageErrors.length) problems.push({ check: "no uncaught errors while editing", errors: watch.pageErrors });
  await context.close();
  return problems;
}
