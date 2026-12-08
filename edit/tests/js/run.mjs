// WYSite 2.0 ProseMirror Editor & HTML-Fidelity JSDOM Test Suite
// Run with: node edit/tests/js/run.mjs

import assert from "node:assert/strict";
import { createRequire } from "node:module";

const require = createRequire(import.meta.url);
// Resolve jsdom portably: $WYSITE_JSDOM, then a local install (npm install jsdom in edit/tests/js),
// then the original WYSite checkout this suite was first run against.
function loadJsdom() {
  const candidates = [process.env.WYSITE_JSDOM, "jsdom", "/var/www/html/WYSite/edit/tests/js/node_modules/jsdom"];
  for (const candidate of candidates.filter(Boolean)) {
    try {
      return require(candidate);
    } catch {
      // try the next location
    }
  }
  throw new Error("jsdom not found: run `npm install jsdom` in edit/tests/js, or set WYSITE_JSDOM=/path/to/node_modules/jsdom");
}
const { JSDOM } = loadJsdom();

const dom = new JSDOM("<!doctype html><html><head></head><body><div id='host'></div></body></html>", {
  url: "http://localhost/wysite/edit/index.php?action=preview&path=index.html",
});

globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.Node = dom.window.Node;
globalThis.Element = dom.window.Element;
globalThis.HTMLElement = dom.window.HTMLElement;
globalThis.DOMParser = dom.window.DOMParser;
globalThis.DocumentFragment = dom.window.DocumentFragment;
globalThis.Range = dom.window.Range;
globalThis.Selection = dom.window.Selection;
globalThis.MutationObserver = dom.window.MutationObserver;
globalThis.Event = dom.window.Event;
globalThis.KeyboardEvent = dom.window.KeyboardEvent;
globalThis.getComputedStyle = dom.window.getComputedStyle;
globalThis.requestAnimationFrame = (cb) => setTimeout(cb, 0);
globalThis.cancelAnimationFrame = clearTimeout;
if (!globalThis.navigator) {
  Object.defineProperty(globalThis, "navigator", { value: dom.window.navigator, configurable: true });
}

// Import upgraded WYSite 2.0 ProseMirror modules!
const pm = await import("../../assets/pm-bundle.js");
const { buildSchema, createDocument, serializeDocument } = await import("../../assets/html-fidelity.js");
const { DropInWysiwyg } = await import("../../assets/dropin-wysiwyg.js");

let passed = 0;
let failed = 0;

async function test(name, fn) {
  try {
    await fn();
    passed++;
    console.log(`  [PASS] ${name}`);
  } catch (err) {
    failed++;
    console.error(`  [FAIL] ${name}: ${err.message}`);
  }
}

console.log("=== WYSite 2.0 ProseMirror Editor JSDOM Test Suite ===\n");

const schema = buildSchema();

await test("Untouched HTML blocks (figures, iframes, audio, block-link cards, compact lists) round-trip verbatim", async () => {
  const input = [
    '<p class="lead">Intro paragraph with <strong>bold</strong> text.</p>',
    '<figure class="wp-block-image"><img src="assets/hero.jpg" alt="Hero"><figcaption>Caption</figcaption></figure>',
    '<a class="promo-card" href="/about/"><h3>Our Story</h3><p>Card link</p></a>',
    '<audio controls src="assets/media/podcast/sermon.mp3"></audio>',
    '<ul><li>One</li><li>Two</li></ul>',
  ].join("\n");

  const { doc, segments } = createDocument(schema, input);
  const { html: out, rewritten } = serializeDocument(schema, doc, segments);

  assert.equal(rewritten.length, 0, "Zero untouched segments should be rewritten");
  assert.ok(out.includes('<figure class="wp-block-image">'), "figure preserved verbatim");
  assert.ok(out.includes('<a class="promo-card" href="/about/"><h3>Our Story</h3><p>Card link</p></a>'), "block-link card preserved");
  assert.ok(/<audio\b[^>]*controls[^>]*src="assets\/media\/podcast\/sermon\.mp3"[^>]*><\/audio>/.test(out), "audio preserved");
  assert.ok(out.includes("<li>One</li>") && !out.includes("<li><p>One</p></li>"), "compact list items preserved without <p> bloat");
});

await test("Editing one paragraph preserves duplicate-content sibling blocks verbatim (prefix+suffix anchoring!)", async () => {
  const input = [
    '<div class="callout" data-id="1"><p>Same text</p></div>',
    '<p>Editable middle paragraph</p>',
    '<div class="callout" data-id="2"><p>Same text</p></div>',
  ].join("\n");

  const { doc, segments } = createDocument(schema, input);
  const state = pm.state.EditorState.create({ schema, doc });
  let paraPos = -1;
  state.doc.descendants((node, pos) => {
    if (node.type.name === "paragraph" && node.textContent === "Editable middle paragraph") {
      paraPos = pos;
      return false;
    }
    return true;
  });
  assert.ok(paraPos >= 0, "Found editable paragraph");
  const nextState = state.apply(state.tr.insertText("Updated: ", paraPos + 1));
  const { html: out, rewritten } = serializeDocument(schema, nextState.doc, segments);

  assert.equal(rewritten.length, 1, "Only the edited paragraph segment should rewrite");
  assert.ok(out.includes('data-id="1"'), "First duplicate-content sibling preserved");
  assert.ok(out.includes('data-id="2"'), "Second duplicate-content sibling preserved");
  assert.ok(out.includes("Updated: Editable middle paragraph"), "Edited paragraph saved");
});

await test("Plugin embeds (<div data-wysite-embed>) round-trip untouched as verbatim atoms", async () => {
  const input = '<p>Before</p>\n<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="portfolio"><div class="wysite-gallery">Photos</div></div>\n<p>After</p>';
  const { doc, segments } = createDocument(schema, input);
  const { html: out, rewritten } = serializeDocument(schema, doc, segments);
  assert.equal(rewritten.length, 0);
  assert.ok(out.includes('data-wysite-embed="gallery"'));
  assert.ok(out.includes('data-embed-id="portfolio"'));
});

await test("DropInWysiwyg.mount stays open on rejected onSave (failed-save recovery!) and cleans up cleanly on retry", async () => {
  const host = document.getElementById("host");
  host.innerHTML = "<p>Original content</p>";

  let attempts = 0;
  let savedHtml = "";
  const session = await DropInWysiwyg.mount(host, {
    inPlace: false,
    onSave: async ({ html }) => {
      attempts++;
      if (attempts === 1) {
        throw new Error("Simulated network error");
      }
      savedHtml = html;
    },
    onCancel: () => {},
  });

  // First save fails -> returns false AND editor MUST remain open so user work is NOT lost!
  const firstOk = await session.save();
  assert.equal(firstOk, false, "First save should return false on error");
  assert.ok(document.querySelector(".pm-dropin"), "Editor UI MUST remain mounted after failed save");

  // Second save succeeds -> returns true and destroys cleanly
  const secondOk = await session.save();
  assert.equal(secondOk, true, "Retry save should return true");
  assert.equal(attempts, 2);
  assert.ok(savedHtml.includes("Original content"));
  assert.equal(document.querySelector(".pm-dropin"), null, "Editor UI should unmount after successful save");
});

console.log(`\n=== JS Summary: ${passed} passed, ${failed} failed ===`);
if (failed > 0) process.exit(1);
