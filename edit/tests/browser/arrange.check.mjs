// Arrange mode on a standalone page (the 1.x style-carry check, adapted to 2.0's section tools): duplicate a card in
// place (same look, unique ids, nothing of the tools written to the file), move it, then copy it to another page and
// paste it with "Keep original look" so its contextual CSS survives there as scoped component CSS.
import { watchPage } from "./lib.mjs";

export default async function ({ browser, site }) {
  const problems = [];
  const context = await site.loginContext(browser);
  const page = await context.newPage();
  const watch = watchPage(page, site.url);
  const style = (selector) => page.$eval(selector, (el) => {
    const s = getComputedStyle(el);
    return [s.paddingTop, s.backgroundColor, s.borderTopLeftRadius].join(" ");
  });
  const press = (label) => page.click(`.ws-arrange-bar button:text-is("${label}")`);
  const toast = (text) => page.waitForSelector(`.ws-toast:has-text("${text}")`);

  // ---- Duplicate and move on cards.html ----
  await page.goto(site.previewUrl("cards.html"));
  await page.waitForFunction(() => window.WYSITE_PREVIEW_CONTEXT !== undefined);
  await page.click('[data-ws-mode="arrange"]');
  await page.click("#c1", { position: { x: 3, y: 3 } });
  if ((await page.$eval(".ws-arrange-selected", (el) => el.id)) !== "c1") problems.push({ check: "clicking a card in Arrange mode selects the card" });

  await press("Duplicate");
  await toast("Duplicated section");
  const cards = await page.$$eval("#features .card", (els) => els.map((el) => ({ id: el.id, input: el.querySelector("input").id, label: el.querySelector("label").htmlFor })));
  if (cards.length !== 2 || cards[1].id !== "c1-2" || cards[1].input !== "f1-2" || cards[1].label !== "f1-2") {
    problems.push({ check: "duplicate gives unique ids and follows label references", cards });
  }
  if ((await style("#c1")) !== (await style("#c1-2"))) problems.push({ check: "the duplicate looks the same as the original" });
  let saved = site.read("cards.html");
  if (!saved.includes('id="c1-2"') || !saved.includes('for="f1-2"')) problems.push({ check: "the duplicate is saved to the file", saved });
  // KNOWN BUG: persistScope() saves the parent's innerHTML while the original card is still selected, so the tool's
  // "ws-arrange-selected" class is written into the page.
  if (saved.includes("ws-arrange")) problems.push({ known: "arrange-class-leak", check: "no Arrange tool classes are written to the file after Duplicate", card: saved.match(/<div class="card[^"]*" id="c1">/)?.[0] });

  await page.click("#c1-2", { position: { x: 3, y: 3 } });
  await press("↑ Up");
  await toast("Moved up");
  saved = site.read("cards.html");
  if (saved.indexOf('id="c1-2"') > saved.indexOf('id="c1"')) problems.push({ check: "Up moves the duplicate before the original in the file" });
  if ((await page.$$eval("#features .card", (els) => els.map((el) => el.id))).join() !== "c1-2,c1") problems.push({ check: "Up reorders the cards on screen" });

  // ---- Copy from cards.html, paste into plain.html keeping the look ----
  await page.click("#c1", { position: { x: 3, y: 3 } });
  await press("Copy");
  await toast("Copied section");
  const original = await style("#c1");
  const headingColor = await page.$eval("#c1 h3", (el) => getComputedStyle(el).color);
  if (original !== "24px rgb(240, 200, 100) 12px" || headingColor !== "rgb(200, 0, 0)") problems.push({ check: "fixture styles apply to the card", original, headingColor });

  await page.goto(site.previewUrl("plain.html"));
  await page.waitForFunction(() => window.WYSITE_PREVIEW_CONTEXT !== undefined);
  await page.click('[data-ws-mode="arrange"]');
  await page.click("#one p");
  await press("Paste after");
  await page.waitForSelector(".ws-modal");
  await page.click('.ws-modal button:text-is("Keep original look")');
  await toast("Pasted section");

  const pasted = await page.$eval("#one", (section) => {
    const card = section.parentElement.querySelector(".card");
    return card ? { classes: Array.from(card.classList), id: card.id } : null;
  }).catch(() => null);
  const scope = pasted?.classes.find((name) => /^wy-c-[a-z0-9]{6}$/.test(name));
  if (!scope) {
    problems.push({ check: "the pasted card gets a scoped component class", pasted });
  } else {
    const css = site.read("assets/wysite-components.css");
    if (!css.includes(`.${scope}`) || !/padding-top:\s*24px/.test(css) || !css.includes("rgb(240, 200, 100)")) problems.push({ check: "the card's look is saved as CSS scoped to that class", css });
    if (!/\.wy-c-[a-z0-9]{6}\s*\{/.test(css) || /#features/.test(css)) problems.push({ check: "the saved CSS is not tied to the old page's selectors", css });
    const plain = site.read("plain.html");
    if (!plain.includes(scope)) problems.push({ check: "the pasted card is saved into plain.html" });
    // The pasted card must look the same once the page is loaded again, which needs the stylesheet linked into the page.
    await page.goto(`${site.url}/plain.html`);
    const reloaded = await page.$eval(`.${scope}`, (el) => getComputedStyle(el).backgroundColor).catch(() => null);
    if (reloaded !== "rgb(240, 200, 100)") {
      problems.push({
        known: "standalone-paste-css-not-linked",
        check: "a card pasted with its original look still has that look after reload (page links wysite-components.css)",
        backgroundColor: reloaded,
        linksComponentsCss: plain.includes("wysite-components.css"),
      });
    }
  }

  if (watch.pageErrors.length) problems.push({ check: "no uncaught errors in Arrange mode", errors: watch.pageErrors });
  await context.close();
  return problems;
}
