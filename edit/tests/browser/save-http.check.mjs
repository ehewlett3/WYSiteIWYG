// The real save endpoints over HTTP (ported from 1.x, where mocks had missed a conflict): saving a pasted section's
// scoped CSS must not change the page hash before the block save that follows, the page must then link the
// components stylesheet, and a save made against an old hash must still be refused.
export default async function ({ browser, site }) {
  const problems = [];
  const context = await site.loginContext(browser);
  const api = context.request;
  const url = (action) => `${site.url}/edit/index.php?action=${action}`;

  const preview = await (await api.get(site.previewUrl(site.seed.about))).text();
  const ctx = JSON.parse(preview.match(/window\.WYSITE_PREVIEW_CONTEXT = (.*?);<\/script>/s)?.[1] ?? "null");
  if (!ctx) return [{ check: "the preview page carries WYSITE_PREVIEW_CONTEXT" }];
  const post = (action, data) => api.post(url(action), { data: { csrfToken: ctx.csrfToken, ...data }, headers: { "X-CSRF-Token": ctx.csrfToken } });

  const css = await post("save-component-css", { id: "wy-c-abcdef", css: ".wy-c-abcdef { color: red; }" });
  if (!(await css.json()).ok) return [{ check: "saving component CSS succeeds", status: css.status() }];

  const block = { path: ctx.pageKey, name: "page-content", baseHash: ctx.fileHash, html: '<section class="wy-c-abcdef"><p>Pasted section</p></section>' };
  const saved = await post("save-block", block);
  const savedBody = await saved.json();
  if (!savedBody.ok) problems.push({ check: "a block save right after a component CSS save is not a conflict", status: saved.status(), body: savedBody });

  const html = site.read(site.seed.about);
  if (!html.includes("Pasted section")) problems.push({ check: "the saved section is in the page file" });
  if (!html.includes("wysite-components.css")) problems.push({ check: "the page links wysite-components.css once it uses a pasted section's class" });
  if (!site.read("assets/wysite-components.css").includes(".wy-c-abcdef")) problems.push({ check: "the scoped CSS reached assets/wysite-components.css" });

  const stale = await post("save-block", block);
  if (stale.status() !== 409) problems.push({ check: "a stale block save is rejected with 409", status: stale.status() });

  const unscoped = await post("save-component-css", { id: "wy-c-abcdef", css: "body { display: none; }" });
  if (unscoped.ok()) problems.push({ check: "component CSS that is not scoped to its own class is refused" });

  const noCsrf = await api.post(url("save-block"), { data: { ...block, baseHash: savedBody.hash } });
  if (noCsrf.ok()) problems.push({ check: "a save without the CSRF token is refused" });

  await context.close();
  return problems;
}
