// Helpers shared by the *.check.mjs files.

/**
 * Watch a page for same-origin responses that failed, failed requests, console errors and uncaught exceptions.
 * /favicon.ico is ignored: the fixtures have none and Chromium asks for it unprompted.
 */
export function watchPage(page, origin) {
  const watch = { notFound: [], failed: [], consoleErrors: [], pageErrors: [] };
  page.on("response", (response) => {
    const url = response.url();
    if (url.startsWith(origin) && response.status() >= 400 && !url.endsWith("/favicon.ico")) watch.notFound.push(`${response.status()} ${url}`);
  });
  page.on("requestfailed", (request) => {
    const url = request.url();
    if (url.startsWith(origin) && !url.endsWith("/favicon.ico")) watch.failed.push(`${request.failure()?.errorText} ${url}`);
  });
  page.on("console", (message) => {
    if (message.type() === "error") watch.consoleErrors.push(message.text());
  });
  page.on("pageerror", (error) => watch.pageErrors.push(error.message));
  return watch;
}

/** Wait until every <img> on the page has finished loading (or failed). */
export async function imagesSettled(page) {
  await page.waitForFunction(() => Array.from(document.images).every((img) => img.complete));
}

/** Click through Arrange mode to select an element and then one of its ancestors by tag, returning once the toolbar shows it. */
export async function arrangeSelect(page, selector, ancestorTag = null) {
  await page.click('[data-ws-mode="arrange"]');
  await page.click(selector);
  await page.waitForSelector(".ws-arrange-bar");
  if (ancestorTag) await page.click(`.ws-arrange-bar__crumb button:text-is("${ancestorTag}")`);
}
