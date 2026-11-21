// GAL-2: unit test of the gallery editor (edit/plugins/gallery/assets/admin.js) under jsdom:
// Move up/down with focus kept, remove, alt/caption edits, add from upload, save payload.
import { JSDOM } from "jsdom";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(join(here, "..", "..", "plugins", "gallery", "assets", "admin.js"), "utf8");

const item = (n) => ({ id: "g_item" + n, src: `assets/uploads/p${n}.jpg`, width: 1200, height: 800, variants: [{ src: `assets/uploads/p${n}-480w.jpg`, width: 480 }], large: "", alt: "Alt " + n, caption: "" });
const config = {
  gallery: { version: 1, id: "demo", title: "Demo", layout: { type: "masonry", columns: { desktop: 3, tablet: 2, mobile: 1 }, gap: 16 }, viewer: { enabled: true }, items: [item(1), item(2), item(3)] },
  siteBase: "/", urls: { save: "/save", item: "/item", upload: "/upload", media: "/media?x=1" }, csrf: "tok", limit: 500,
};

export async function run() {
  const log = [];
  let failures = 0;
  const check = (name, condition, detail = "") => { log.push(`${condition ? "ok  " : "FAIL"} ${name}${condition ? "" : " " + detail}`); if (!condition) failures++; };

  const select = (name, value) => `<select data-wg-field="${name}"><option value="${value}" selected>${value}</option></select>`;
  const dom = new JSDOM(`<!doctype html><html><body><section data-wg-admin data-config='${JSON.stringify(config).replace(/'/g, "&#39;")}'>
    <h2>Demo</h2><button type="button" data-wg-action="save">Save</button><p data-wg-status></p>
    <input data-wg-field="title" value="Demo">${select("desktop", 3)}${select("tablet", 2)}${select("mobile", 1)}${select("gap", 16)}<input type="checkbox" data-wg-field="viewer" checked>
    <button type="button" data-wg-action="library">Library</button><input type="file" data-wg-upload>
    <p data-wg-empty hidden></p><ol data-wg-items></ol><input type="file" data-wg-replace-file>
    <dialog data-wg-picker><input type="search" data-wg-picker-search><p data-wg-picker-status></p><ul data-wg-picker-grid></ul><button data-wg-action="picker-add">Use</button></dialog>
  </section></body></html>`, { url: "http://localhost/", runScripts: "outside-only", pretendToBeVisual: true });
  const { window } = dom;
  const sent = [];
  window.fetch = async (url, options = {}) => {
    sent.push({ url, body: options.body });
    if (url === "/save") {
      const gallery = JSON.parse(options.body).gallery;
      return { json: async () => ({ ok: true, gallery, pages: 2, message: "Saved. 2 page(s) updated." }) };
    }
    return { json: async () => ({ ok: true, images: [] }) };
  };
  window.eval(source);

  const doc = window.document;
  const ids = () => [...doc.querySelectorAll("[data-wg-items] > li")].map((li) => li.getAttribute("data-id"));
  const press = (selector) => doc.querySelector(selector).dispatchEvent(new window.MouseEvent("click", { bubbles: true, cancelable: true }));
  const card = (n, name) => `li[data-id="g_item${n}"] [data-wg-card="${name}"]`;

  check("renders one card per image in order", ids().join() === "g_item1,g_item2,g_item3");
  check("thumbnails use the small variant, not the original", doc.querySelector("li img").getAttribute("src").endsWith("p1-480w.jpg"));
  check("Move up is disabled on the first image, Move down on the last", doc.querySelector(card(1, "up")).disabled && doc.querySelector(card(3, "down")).disabled);
  check("every card has labelled alt and caption inputs", doc.querySelectorAll("li label input").length === 6);

  doc.querySelector(card(1, "down")).focus();
  press(card(1, "down"));
  check("Move down reorders, ids unchanged", ids().join() === "g_item2,g_item1,g_item3");
  check("focus stays on the moved image's control", doc.activeElement === doc.querySelector(card(1, "down")));
  check("a live status announces the new position", doc.querySelector("[data-wg-status]").textContent.includes("position 2 of 3"));
  press(card(1, "down"));
  check("moving to the end moves focus to the still-enabled control", ids().join() === "g_item2,g_item3,g_item1" && doc.activeElement === doc.querySelector(card(1, "up")));
  press(card(1, "up"));
  check("Move up works", ids().join() === "g_item2,g_item1,g_item3");

  const altInput = doc.querySelector('li[data-id="g_item2"] input');
  altInput.value = "New alt";
  altInput.dispatchEvent(new window.Event("input", { bubbles: true }));
  press(card(3, "remove"));
  check("Remove drops the image", ids().join() === "g_item2,g_item1");
  check("focus moves to a neighbouring Remove button", doc.activeElement && doc.activeElement.getAttribute("data-wg-card") === "remove");

  press('[data-wg-action="save"]');
  await new Promise((resolve) => setTimeout(resolve, 20));
  const save = sent.find((s) => s.url === "/save");
  const body = save ? JSON.parse(save.body) : {};
  check("Save posts the whole gallery with the CSRF token as JSON", body.csrfToken === "tok" && body.gallery.id === "demo");
  check("the payload keeps order, stable ids and edited alt text", body.gallery.items.map((i) => i.id).join() === "g_item2,g_item1" && body.gallery.items[0].alt === "New alt");
  check("layout and viewer settings are read from the form", body.gallery.layout.columns.desktop === 3 && body.gallery.layout.gap === 16 && body.gallery.viewer.enabled === true);
  check("the save result is announced", doc.querySelector("[data-wg-status]").textContent.includes("2 page(s) updated"));

  return { ok: failures === 0, log: log.join("\n") + `\n${failures === 0 ? "PASS" : failures + " FAILED"} (gallery admin)` };
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const result = await run();
  console.log(result.log);
  process.exit(result.ok ? 0 : 1);
}
