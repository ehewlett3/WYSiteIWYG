// Unit test for edit/plugins/calendar/public/calendar.js (CAL-1): events that have ended are hidden.
//   node --test edit/tests/js/calendar-ended.test.mjs
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import vm from "node:vm";

const source = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "plugins", "calendar", "public", "calendar.js"), "utf8");
const mod = { exports: {} };
vm.runInNewContext(source, { module: mod, Date, isNaN, Infinity });
const { update } = mod.exports;

/** A minimal element tree: class and [attribute] selectors, hidden, style. */
function el(cls, attrs = {}, children = [], hidden = false) {
  const node = {
    cls: cls.split(" ").filter(Boolean),
    attrs,
    children,
    hidden,
    style: { display: hidden ? "none" : "" },
    getAttribute: (n) => (n in attrs ? attrs[n] : null),
    matches(sel) {
      if (sel.startsWith(".")) return node.cls.includes(sel.slice(1));
      const m = sel.match(/^\[([\w-]+)\]$/);
      return m ? m[1] in attrs : false;
    },
    querySelectorAll(sel) {
      const out = [];
      const walk = (n) => n.children.forEach((c) => { if (c.matches(sel)) out.push(c); walk(c); });
      walk(node);
      return out;
    },
    querySelector(sel) {
      return node.querySelectorAll(sel)[0] || null;
    },
  };
  return node;
}

function agenda() {
  const ev = (ends, title) => el("wysite-agenda__event", { "data-ends": ends, title });
  const day1 = el("wysite-agenda__day", {}, [el("wysite-agenda__events", {}, [ev("2026-03-14T15:00:00Z", "a"), ev("2026-03-14T17:00:00Z", "b")])]);
  const day2 = el("wysite-agenda__day", {}, [el("wysite-agenda__events", {}, [ev("2026-03-15T05:00:00Z", "c")])]);
  const list = el("wysite-agenda", {}, [day1, day2]);
  const empty = el("wysite-agenda__empty", {}, [], true);
  const wrap = el("wysite-agenda-wrap", {}, [list, empty]);
  const doc = el("", {}, [wrap]);
  return { doc, day1, day2, list, empty, events: wrap.querySelectorAll("[data-ends]") };
}

test("nothing ended: nothing hidden; returns the next end", () => {
  const a = agenda();
  const next = update(a.doc, Date.parse("2026-03-14T12:00:00Z"));
  assert.equal(next, Date.parse("2026-03-14T15:00:00Z"));
  assert.deepEqual(a.events.map((e) => e.hidden), [false, false, false]);
  assert.equal(a.day1.hidden, false);
  assert.equal(a.empty.hidden, true);
});

test("an ended event is hidden; its day stays while another event remains", () => {
  const a = agenda();
  const next = update(a.doc, Date.parse("2026-03-14T16:00:00Z"));
  assert.deepEqual(a.events.map((e) => e.hidden), [true, false, false]);
  assert.equal(a.events[0].style.display, "none");
  assert.equal(a.day1.hidden, false);
  assert.equal(next, Date.parse("2026-03-14T17:00:00Z"));
});

test("a day whose events have all ended is hidden", () => {
  const a = agenda();
  update(a.doc, Date.parse("2026-03-14T17:00:00Z")); // ends exactly now: ended
  assert.equal(a.day1.hidden, true);
  assert.equal(a.day2.hidden, false);
});

test("when every event has ended the list is hidden and the empty line shown", () => {
  const a = agenda();
  const next = update(a.doc, Date.parse("2026-03-16T00:00:00Z"));
  assert.equal(next, Infinity);
  assert.equal(a.list.hidden, true);
  assert.equal(a.empty.hidden, false);
  assert.equal(a.empty.style.display, "");
});

test("an unreadable end time is left alone", () => {
  const wrap = el("wysite-agenda-wrap", {}, [el("wysite-agenda", {}, [el("wysite-agenda__day", {}, [el("wysite-agenda__event", { "data-ends": "soon" })])])]);
  const doc = el("", {}, [wrap]);
  update(doc, Date.parse("2030-01-01T00:00:00Z"));
  assert.equal(wrap.querySelector("[data-ends]").hidden, false);
});
