/*
 * WYSite Calendar: hides events that have ended.
 *
 * Pages are refreshed about hourly, so a page can be served after an event on it has ended. Each event carries its
 * end time (data-ends, UTC); this hides ended events, then days left with none, and shows the "nothing scheduled"
 * line once the whole list has ended. It checks again when the next listed event ends. Without JavaScript the
 * list stays as it was rendered.
 */
(function () {
  "use strict";

  function hide(el) {
    el.hidden = true;
    el.style.display = "none";
  }

  function show(el) {
    el.hidden = false;
    el.style.display = "";
  }

  /** Hide what has ended by `now` (ms). Returns the next end time still to come, or Infinity. */
  function update(doc, now) {
    var next = Infinity;
    var wraps = doc.querySelectorAll(".wysite-agenda-wrap");
    for (var w = 0; w < wraps.length; w++) {
      var wrap = wraps[w];
      var events = wrap.querySelectorAll("[data-ends]");
      var left = 0;
      for (var i = 0; i < events.length; i++) {
        var ends = Date.parse(events[i].getAttribute("data-ends") || "");
        if (isNaN(ends) || ends > now) {
          left++;
          if (!isNaN(ends) && ends < next) next = ends;
        } else {
          hide(events[i]);
        }
      }
      var days = wrap.querySelectorAll(".wysite-agenda__day");
      for (var d = 0; d < days.length; d++) {
        var own = days[d].querySelectorAll("[data-ends]");
        var visible = false;
        for (var j = 0; j < own.length; j++) {
          if (!own[j].hidden) visible = true;
        }
        if (own.length > 0 && !visible) hide(days[d]);
      }
      if (events.length > 0 && left === 0) {
        var list = wrap.querySelector(".wysite-agenda");
        var empty = wrap.querySelector(".wysite-agenda__empty");
        if (list) hide(list);
        if (empty) show(empty);
      }
    }
    return next;
  }

  if (typeof module === "object" && module && module.exports) {
    module.exports = { update: update };
    return;
  }

  function run() {
    var next = update(document, Date.now());
    if (next !== Infinity) {
      // Wake just after the next event ends (at most every 6 hours; timers can't wait longer than ~24 days anyway).
      setTimeout(run, Math.min(Math.max(next - Date.now(), 0) + 1000, 6 * 3600 * 1000));
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", run);
  } else {
    run();
  }
})();
