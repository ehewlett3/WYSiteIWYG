// Public pages: they render without console errors or failed requests, carry the hash-based CSP meta as the first
// element of <head>, and that CSP blocks an inline handler or script that reached the file on disk (as if a sanitizer
// bug had let it through) while the page's own hashed inline script (the signed-in editor bridge) still runs.
import { imagesSettled, watchPage } from "./lib.mjs";

export default async function ({ browser, site }) {
  const problems = [];

  // 1. Anonymous visitor: clean render and a strict CSP.
  const visitor = await browser.newContext();
  for (const path of ["/", "/about/", "/contact/", "/docs/guide.html", "/imported/"]) {
    const page = await visitor.newPage();
    const watch = watchPage(page, site.url);
    await page.goto(site.url + path);
    await imagesSettled(page);
    if (watch.consoleErrors.length || watch.pageErrors.length || watch.notFound.length || watch.failed.length) {
      problems.push({ check: `public ${path} renders without console errors or failed requests`, ...watch });
    }
    if (path === "/about/") {
      const csp = await page.evaluate(() => {
        const meta = document.head.firstElementChild;
        return meta && meta.matches('meta[http-equiv="Content-Security-Policy"]') ? meta.content : null;
      });
      if (csp === null) {
        problems.push({ check: "the CSP meta is the first element of <head>" });
      } else {
        if (!/script-src 'self'/.test(csp) || /unsafe-inline|unsafe-eval/.test(csp)) problems.push({ check: "script-src allows only self and hashes", csp });
        if (!csp.includes("object-src 'none'") || !csp.includes("base-uri 'self'")) problems.push({ check: "object-src and base-uri are locked down", csp });
      }
      const cookies = await visitor.cookies();
      if (cookies.length) problems.push({ check: "an anonymous visit sets no cookie", cookies: cookies.map((c) => c.name) });
      if ((await page.locator(".ws-live-banner").count()) !== 0) problems.push({ check: "visitors do not get the editor banner" });
    }
    await page.close();
  }
  await visitor.close();

  // 2. A payload written to the file by other means is blocked by the page's CSP.
  const about = site.read("about/index.html");
  const marker = "<p>About text.</p>";
  if (!about.includes(marker)) throw new Error("Fixture about page no longer has its marker paragraph");
  site.write("about/index.html", about.replace(marker, `${marker}<img src="img/x.png" onload="window.handlerRan=1" onerror="window.handlerRan=1"><script>window.inlineRan=1</script>`));
  const attacked = await browser.newContext();
  const page = await attacked.newPage();
  let dialog = false;
  page.on("dialog", async (d) => { dialog = true; await d.dismiss(); });
  const violations = [];
  page.on("console", (message) => { if (/Content Security Policy/i.test(message.text())) violations.push(message.text()); });
  await page.goto(`${site.url}/about/`);
  await imagesSettled(page);
  await page.waitForTimeout(150);
  const ran = await page.evaluate(() => ({ handler: window.handlerRan, inline: window.inlineRan }));
  if (ran.handler || ran.inline || dialog) problems.push({ check: "injected inline handler and script are blocked by the CSP", ran, dialog });
  if (violations.length < 2) problems.push({ check: "the browser reports the blocked handler and script", violations });
  await attacked.close();

  // 3. The signed-in editor's own hashed inline bridge runs under the same CSP and adds the banner.
  site.write("about/index.html", about);
  const editor = await site.loginContext(browser);
  const editorPage = await editor.newPage();
  const watch = watchPage(editorPage, site.url);
  await editorPage.goto(`${site.url}/about/`);
  try {
    await editorPage.waitForSelector(".ws-live-banner", { timeout: 5000 });
  } catch {
    problems.push({ check: "the signed-in editor sees the live banner (the hashed inline bridge ran)" });
  }
  if (watch.consoleErrors.length || watch.pageErrors.length || watch.notFound.length) {
    problems.push({ check: "the public page renders for a signed-in editor without console errors", ...watch });
  }
  await editor.close();
  return problems;
}
