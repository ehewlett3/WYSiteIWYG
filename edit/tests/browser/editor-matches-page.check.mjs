// What you see in the editor is what you get: every element of a theme-adopted page has the same place, size and
// colour in the editor as on the public page, on a desktop and a phone. The theme here uses what once broke it:
// child selectors (.x > .y), a plugin's stylesheet on the published page only, a current-page menu style and a menu
// script. Also: what that script adds to the menu is never saved, and the link button shows and keeps the selection.
const CSS = `
.main-nav > .main-menu { display: flex; gap: 20px; }
.main-menu a.is-current { border-bottom: 3px solid rgb(200, 0, 0); }
.wysite-page-block > * { max-width: 300px; margin-left: auto; margin-right: auto; }
.wysite-page-block > .wide { max-width: none; display: grid; grid-template-columns: repeat(3, 1fr); }
@media (max-width: 600px) { .has-js .main-menu { display: none; } }
`;
const SCRIPT = `<script>document.documentElement.classList.add("has-js");
document.querySelectorAll(".main-menu li").forEach(function (li) { var b = document.createElement("i"); b.className = "added-by-theme"; li.appendChild(b); });</script>`;

const layout = () => Array.from(document.querySelectorAll("body *"))
  .filter((el) => !el.closest("script, #ws-editor-bar, .ws-toast-stack, .ws-block-triggers, .ws-block-trigger, .ws-inspector-box, .ws-inspector-pill, .ws-block-region:not([data-ws-slot]) > button"))
  .map((el) => {
    const r = el.getBoundingClientRect();
    const cs = getComputedStyle(el);
    return [el.tagName, r.x, r.y + scrollY, r.width, r.height].map((v) => (typeof v === "number" ? Math.round(v) : v)).join(" ") + ` ${cs.color} ${cs.borderBottomWidth}`;
  });

export default async function ({ browser, site }) {
  const problems = [];
  // The signed-in "Edit this page" banner is on the public page only, on purpose.
  site.write("edit/assets/live-edit-banner.js", "");
  const file = site.seed.about;
  site.write("assets/site.css", site.read("assets/site.css") + CSS);
  site.write("css/plugin.css", ".wide { padding: 17px; color: rgb(9, 90, 9); }\n");
  site.write("edit/templates/page.html", site.read("edit/templates/page.html").replace("</body>", `${SCRIPT}\n</body>`));
  site.write(file, site.read(file)
    .replace("<p>About text.</p>", '<p>About text.</p><div class="wide"><p>One</p><p>Two</p><p>Three</p></div>')
    .replace(/\s*<meta http-equiv="Content-Security-Policy"[^>]*>/, "")
    .replace("</head>", '<link rel="stylesheet" href="css/plugin.css" data-wysite-asset="demo">\n</head>')
    .replace("</body>", `${SCRIPT}\n</body>`));

  const context = await site.loginContext(browser);
  context.setDefaultTimeout(5000);
  const page = await context.newPage();
  for (const width of [1300, 390]) {
    await page.setViewportSize({ width, height: 800 });
    await page.goto(`${site.url}/about/`);
    const live = await page.evaluate(layout);
    await page.goto(site.previewUrl(file));
    await page.waitForFunction(() => window.WYSITE_PREVIEW_CONTEXT !== undefined);
    const editor = await page.evaluate(layout);
    const at = live.findIndex((row, i) => row !== editor[i]);
    if (live.length < 10 || at !== -1 || live.length !== editor.length) {
      problems.push({ check: `the editor looks like the public page at ${width}px`, live: [live.length, live[at]], editor: [editor.length, editor[at]] });
    }
  }

  // The link button keeps the selected text, and shows it while the dialog has the focus.
  await page.setViewportSize({ width: 1300, height: 800 });
  await page.goto(site.previewUrl(file));
  await page.click('[data-ws-edit-block="main-menu"]');
  await page.waitForSelector(".pm-dropin");
  if (await page.locator(".pm-editorHost .added-by-theme").count()) problems.push({ check: "the menu opens without what the theme's script added" });
  const contact = page.locator('.pm-editorHost a:text-is("Contact")');
  await contact.dblclick();
  await page.waitForTimeout(100);
  await page.click('.pm-dropin [aria-label="Insert or edit link"]');
  const marked = await page.locator(".pm-link-target").allTextContents();
  if (marked.join("") !== "Contact") problems.push({ check: "the text being linked stays highlighted", marked });
  await page.fill(".pm-link-dialog input[type=text]", "events/");
  await page.click(".pm-link-dialog .pm-btn--save");
  // With only the cursor in a link, the dialog edits that whole link.
  await page.locator('.pm-editorHost a:text-is("Home")').click();
  await page.waitForTimeout(100);
  await page.click('.pm-dropin [aria-label="Insert or edit link"]');
  await page.fill(".pm-link-dialog input[type=text]", "start/");
  await page.click(".pm-link-dialog .pm-btn--save");
  await page.click(".pm-dropin .pm-btn--save");
  await page.waitForSelector(".ws-toast:has-text('propagated to')");
  const menu = site.read(site.seed.contact).match(/<ul class="main-menu">.*?<\/ul>/s)?.[0] ?? "";
  if (!menu.includes('<a href="events/">Contact</a>') || !menu.includes('<a href="start/">Home</a>')) problems.push({ check: "links are applied to the selected text", menu });
  if (/added-by-theme|data-ws-|pm-link-target/.test(menu + site.read(file).replace(SCRIPT, ""))) problems.push({ check: "nothing from the editor or the theme's script is saved", menu });
  await context.close();
  return problems;
}
