// The editor preview must look like the public page. It once injected <base> after the page's stylesheets, so
// every stylesheet and image was requested against /edit/ and 404'd. Three kinds of page, each in the preview:
//   - a theme-adopted page (its own <base href="../"> and the theme's assets/site.css),
//   - an imported-style page in a folder that carries its own <base href="../">,
//   - a hand-made page in a subfolder with no <base> (img/x.png and ../css/x.css relative to docs/).
// Each must apply its own stylesheet, load its image, and trigger no same-origin 404.
import { imagesSettled, watchPage } from "./lib.mjs";

export default async function ({ browser, site }) {
  const problems = [];
  const context = await site.loginContext(browser);

  const cases = [
    { name: "theme-adopted page", path: "about/index.html", publicUrl: "/about/", selector: "h1", images: 1 },
    { name: "imported page with its own <base>", path: "imported/index.html", publicUrl: "/imported/", selector: ".imp-title", color: "rgb(4, 5, 6)", images: 1 },
    { name: "hand-made subfolder page without <base>", path: "docs/guide.html", publicUrl: "/docs/guide.html", selector: ".x-title", color: "rgb(1, 2, 3)", note: true, images: 1 },
  ];

  const colorOf = (page, selector) => page.$eval(selector, (el) => getComputedStyle(el).color);

  for (const item of cases) {
    const page = await context.newPage();
    const watch = watchPage(page, site.url);
    await page.goto(site.url + item.publicUrl);
    const publicColor = await colorOf(page, item.selector);

    watch.notFound.length = 0;
    await page.goto(site.previewUrl(item.path));
    await page.waitForFunction(() => window.WYSITE_PREVIEW_CONTEXT !== undefined);
    await imagesSettled(page);

    const previewColor = await colorOf(page, item.selector);
    if (item.color && previewColor !== item.color) {
      problems.push({ check: `${item.name}: its own stylesheet applies in the preview`, expected: item.color, got: previewColor });
    }
    if (previewColor !== publicColor) {
      problems.push({ check: `${item.name}: preview colour matches the public page`, preview: previewColor, public: publicColor });
    }
    if (item.note) {
      // A second stylesheet relative to the page's own folder (docs/css/docs.css), not to /edit/.
      const note = await page.$eval(".docs-note", (el) => getComputedStyle(el).color);
      if (note !== "rgb(7, 8, 9)") problems.push({ check: `${item.name}: a stylesheet relative to the page's folder applies`, got: note });
    }
    if (previewColor === "rgb(0, 0, 0)") {
      problems.push({ check: `${item.name}: heading is not the unstyled default`, got: previewColor });
    }
    const sheets = await page.evaluate(() => Array.from(document.querySelectorAll('link[rel="stylesheet"]')).filter((l) => !l.href.includes("/edit/")).map((l) => ({ href: l.href, rules: l.sheet ? l.sheet.cssRules.length : -1 })));
    if (!sheets.length || sheets.some((sheet) => sheet.rules <= 0)) {
      problems.push({ check: `${item.name}: the page's own stylesheets loaded`, sheets });
    }
    const widths = await page.evaluate(() => Array.from(document.images, (img) => img.naturalWidth));
    if (widths.length !== item.images || widths.some((width) => width <= 0)) {
      problems.push({ check: `${item.name}: images load`, widths });
    }
    if (watch.notFound.length || watch.failed.length) {
      problems.push({ check: `${item.name}: no same-origin request fails in the preview`, notFound: watch.notFound, failed: watch.failed });
    }
    if (watch.pageErrors.length) problems.push({ check: `${item.name}: no uncaught errors`, errors: watch.pageErrors });
    await page.close();
  }

  await context.close();
  return problems;
}
