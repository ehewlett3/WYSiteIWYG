// GAL-1: unit test of the gallery viewer (edit/plugins/gallery/public/gallery.js) under jsdom.
// Run through run-node.mjs, or alone:  cd edit/tests/js && node gallery-viewer.mjs
import { JSDOM, VirtualConsole } from "jsdom";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(join(here, "..", "..", "plugins", "gallery", "public", "gallery.js"), "utf8");

const markup = (id, label, names) =>
  `<div class="wysite-gallery" id="${id}" role="group" aria-label="${label}" data-wg-viewer="1">` +
  names.map((n, i) => `<figure><a class="wysite-gallery__item" href="img/${n}.jpg"><img src="img/${n}-480w.jpg" alt="Alt ${n}"></a>${i === 1 ? "<figcaption>Caption " + n + "</figcaption>" : ""}</figure>`).join("") +
  `</div>`;

function page({ withDialog = true } = {}) {
  const dom = new JSDOM(`<!doctype html><html><body>${markup("a", "First", ["a1", "a2", "a3"])}${markup("b", "Second", ["b1", "b2"])}</body></html>`, {
    url: "http://localhost/",
    runScripts: "outside-only",
    pretendToBeVisual: true,
    virtualConsole: new VirtualConsole(), // jsdom cannot navigate; the no-dialog case clicks a real link
  });
  const { window } = dom;
  if (withDialog) {
    // jsdom has no modal dialogs; model showModal()/close() the way browsers fire them.
    window.HTMLDialogElement.prototype.showModal = function () { this.setAttribute("open", ""); };
    window.HTMLDialogElement.prototype.close = function () {
      if (!this.hasAttribute("open")) return;
      this.removeAttribute("open");
      this.dispatchEvent(new window.Event("close"));
    };
  } else {
    delete window.HTMLDialogElement.prototype.showModal;
  }
  window.eval(source);
  return window;
}

export async function run() {
  const log = [];
  let failures = 0;
  const check = (name, condition, detail = "") => {
    log.push(`${condition ? "ok  " : "FAIL"} ${name}${condition ? "" : " " + detail}`);
    if (!condition) failures++;
  };

  const window = page();
  const doc = window.document;
  const links = (id) => [...doc.querySelectorAll(`#${id} a.wysite-gallery__item`)];
  const dialog = () => doc.querySelector("dialog.wg-viewer");
  const count = () => dialog().querySelector(".wg-viewer__count").textContent;
  const image = () => dialog().querySelector(".wg-viewer__image");
  const key = (name) => dialog().dispatchEvent(new window.KeyboardEvent("keydown", { key: name, bubbles: true, cancelable: true }));
  const click = (el, init = {}) => {
    const event = new window.MouseEvent("click", { bubbles: true, cancelable: true, button: 0, ...init });
    el.dispatchEvent(event);
    return event;
  };

  check("no dialog before the first click", dialog() === null);
  const first = links("a");
  const opened = click(first[0].querySelector("img"));
  check("click on a thumbnail opens the viewer", dialog() !== null && dialog().hasAttribute("open"));
  check("the link's default (navigation) is prevented", opened.defaultPrevented);
  check("dialog is labelled with the gallery name", dialog().getAttribute("aria-label") === "First viewer");
  check("shows the full image from the link, with the thumbnail's alt", image().getAttribute("src").endsWith("img/a1.jpg") && image().alt === "Alt a1");
  check("counter reads Image 1 of 3", count() === "Image 1 of 3");
  check("focus moves to the close button", doc.activeElement === dialog().querySelector('button[aria-label="Close viewer"]'));

  key("ArrowRight");
  check("ArrowRight shows the next image", count() === "Image 2 of 3" && image().getAttribute("src").endsWith("img/a2.jpg"));
  check("caption comes from the figcaption", dialog().querySelector(".wg-viewer__caption").textContent === "Caption a2");
  key("ArrowRight"); key("ArrowRight");
  check("next wraps from last to first", count() === "Image 1 of 3");
  key("ArrowLeft");
  check("previous wraps from first to last", count() === "Image 3 of 3" && image().getAttribute("src").endsWith("img/a3.jpg"));
  check("no caption hides the caption element", dialog().querySelector(".wg-viewer__caption").hidden === true);

  dialog().querySelector('button[aria-label="Next image"]').dispatchEvent(new window.MouseEvent("click", { bubbles: true }));
  check("the Next button works and wraps", count() === "Image 1 of 3");
  dialog().querySelector('button[aria-label="Previous image"]').dispatchEvent(new window.MouseEvent("click", { bubbles: true }));
  check("the Previous button works and wraps", count() === "Image 3 of 3");

  const touch = (type, x) => {
    const event = new window.Event(type, { bubbles: true });
    event.changedTouches = [{ clientX: x }];
    dialog().querySelector(".wg-viewer__stage").dispatchEvent(event);
  };
  touch("touchstart", 200); touch("touchend", 100);
  check("swipe left shows the next image", count() === "Image 1 of 3");
  touch("touchstart", 100); touch("touchend", 200);
  check("swipe right shows the previous image", count() === "Image 3 of 3");
  touch("touchstart", 100); touch("touchend", 120);
  check("a short drag does nothing", count() === "Image 3 of 3");

  dialog().close();
  check("closing returns focus to the thumbnail that opened it", doc.activeElement === first[0]);
  check("the page scroll lock is released", !doc.documentElement.classList.contains("wg-viewer-open"));

  click(first[1], { ctrlKey: true });
  check("ctrl-click is left to the browser", !dialog().hasAttribute("open"));

  const second = links("b");
  click(second[1]);
  check("a second gallery on the page navigates within itself", count() === "Image 2 of 2" && dialog().getAttribute("aria-label") === "Second viewer");
  key("ArrowRight");
  check("wraps within the second gallery", count() === "Image 1 of 2");
  dialog().dispatchEvent(new window.MouseEvent("click", { bubbles: true }));
  check("clicking the backdrop closes it", !dialog().hasAttribute("open") && doc.activeElement === second[1]);
  check("one shared dialog serves both galleries", doc.querySelectorAll("dialog").length === 1);

  const plain = page({ withDialog: false });
  const link = plain.document.querySelector("a.wysite-gallery__item");
  const event = new plain.MouseEvent("click", { bubbles: true, cancelable: true, button: 0 });
  link.dispatchEvent(event);
  check("without dialog support the link is left alone", !event.defaultPrevented && plain.document.querySelector("dialog") === null);

  return { ok: failures === 0, log: log.join("\n") + `\n${failures === 0 ? "PASS" : failures + " FAILED"} (gallery viewer)` };
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const result = await run();
  console.log(result.log);
  process.exit(result.ok ? 0 : 1);
}
