// Unit test for edit/assets/tick.js (TICK-1): the page-view beacon's 15-minute browser throttle.
//   node --test edit/tests/js/tick-beacon.test.mjs
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import vm from "node:vm";

const source = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "assets", "tick.js"), "utf8");
const MIN = 60 * 1000;

/** Run tick.js once in a fake page; returns the beacons sent and the page's hooks. */
function load({ now, store, visibility = "visible", prerendering = false, storageThrows = false, beacon = true, tickUrl = "/edit/tick.php" }) {
  const sent = [];
  const listeners = {};
  const localStorage = {
    getItem: (k) => { if (storageThrows) throw new Error("denied"); return k in store ? store[k] : null; },
    setItem: (k, v) => { if (storageThrows) throw new Error("denied"); store[k] = String(v); },
  };
  const document = {
    visibilityState: visibility,
    prerendering,
    currentScript: { getAttribute: (n) => (n === "data-tick" ? tickUrl : null) },
    addEventListener: (t, f) => { (listeners[t] ||= []).push(f); },
    removeEventListener: (t, f) => { listeners[t] = (listeners[t] || []).filter((g) => g !== f); },
  };
  const navigator = beacon ? { sendBeacon: (url) => { sent.push(url); return true; } } : {};
  const ctx = { document, navigator, Date: { now: () => now }, parseInt, String };
  ctx.window = { localStorage };
  vm.runInNewContext(source, ctx);
  const fire = (type, patch) => { Object.assign(document, patch); for (const f of listeners[type] || []) f(); };
  return { sent, fire, listeners };
}

test("first visible view sends one beacon and stores the time", () => {
  const store = {};
  const { sent } = load({ now: 1_000_000, store });
  assert.deepEqual(sent, ["/edit/tick.php"]);
  assert.equal(store["wysite:tick"], "1000000");
});

test("views within 15 minutes send nothing; after 15 minutes one more", () => {
  const store = {};
  const t0 = 50_000_000;
  assert.equal(load({ now: t0, store }).sent.length, 1);
  assert.equal(load({ now: t0 + 1 * MIN, store }).sent.length, 0);
  assert.equal(load({ now: t0 + 14 * MIN + 59_000, store }).sent.length, 0);
  assert.equal(load({ now: t0 + 15 * MIN, store }).sent.length, 1);
  assert.equal(load({ now: t0 + 16 * MIN, store }).sent.length, 0);
});

test("a stored time in the future (clock moved back) doesn't block forever", () => {
  const store = { "wysite:tick": String(9_999_999_999) };
  assert.equal(load({ now: 1_000_000, store }).sent.length, 1);
});

test("hidden tabs and prerenders wait until they become visible, then send once", () => {
  const store = {};
  const hidden = load({ now: 2_000_000, store, visibility: "hidden" });
  assert.equal(hidden.sent.length, 0);
  hidden.fire("visibilitychange", { visibilityState: "hidden" });
  assert.equal(hidden.sent.length, 0);
  hidden.fire("visibilitychange", { visibilityState: "visible" });
  assert.equal(hidden.sent.length, 1);
  hidden.fire("visibilitychange", { visibilityState: "visible" });
  assert.equal(hidden.sent.length, 1, "listeners are removed after sending");

  const pre = load({ now: 3_000_000, store: {}, prerendering: true });
  assert.equal(pre.sent.length, 0);
  pre.fire("prerenderingchange", { prerendering: false });
  assert.equal(pre.sent.length, 1);
});

test("no localStorage (or it throws), no sendBeacon, or no URL: nothing is sent", () => {
  assert.equal(load({ now: 1, store: {}, storageThrows: true }).sent.length, 0);
  assert.equal(load({ now: 1, store: {}, beacon: false }).sent.length, 0);
  assert.equal(load({ now: 1, store: {}, tickUrl: null }).sent.length, 0);
});
