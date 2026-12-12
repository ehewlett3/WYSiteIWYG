/*
 * WYSite page-view trigger for scheduled work (scheduled drafts, plugin schedules such as calendar refreshes).
 *
 * Sends one empty beacon to edit/tick.php, at most once per browser every 15 minutes, and only from a visible
 * tab (never from a prefetch, prerender or background tab). Without localStorage it sends nothing: it can't
 * keep its throttle. The server rate-limits as well, and answers 204 whatever happens.
 */
(function () {
  "use strict";
  var KEY = "wysite:tick";
  var GAP = 15 * 60 * 1000;
  var script = document.currentScript;
  var url = script && script.getAttribute("data-tick");
  if (!url || !navigator.sendBeacon) return;

  function visible() {
    return document.visibilityState === "visible" && !document.prerendering;
  }

  function send() {
    var now = Date.now();
    var last = 0;
    try {
      last = parseInt(window.localStorage.getItem(KEY) || "0", 10) || 0;
      if (last > now) last = 0; // the clock went back
      if (now - last < GAP) return;
      window.localStorage.setItem(KEY, String(now));
    } catch (e) {
      return;
    }
    navigator.sendBeacon(url);
  }

  if (visible()) {
    send();
    return;
  }
  function onChange() {
    if (!visible()) return;
    document.removeEventListener("visibilitychange", onChange);
    document.removeEventListener("prerenderingchange", onChange);
    send();
  }
  document.addEventListener("visibilitychange", onChange);
  document.addEventListener("prerenderingchange", onChange);
})();
