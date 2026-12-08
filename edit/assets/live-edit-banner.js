(function () {
  if (window.WYSITE_PREVIEW_CONTEXT) return;
  const script = document.currentScript;
  const appUrl = (script && script.dataset.appUrl) ? script.dataset.appUrl.replace(/\/$/, "") : "/edit";

  fetch(`${appUrl}/index.php?action=session-status&path=${encodeURIComponent(window.location.pathname)}`, {
    credentials: "same-origin",
    headers: { Accept: "application/json" },
  })
    .then((res) => (res.ok ? res.json() : null))
    .then((data) => {
      if (!data || !data.loggedIn) return;
      const css = document.createElement("link");
      css.rel = "stylesheet";
      css.href = `${appUrl}/assets/live-edit-banner.css`;
      document.head.appendChild(css);

      const bar = document.createElement("div");
      bar.className = "ws-live-banner";
      const dot = document.createElement("span");
      dot.className = "ws-live-banner__dot";
      const who = document.createElement("span");
      who.textContent = data.username || "Editor";
      bar.append(dot, who);

      if (data.editUrl) {
        const edit = document.createElement("a");
        edit.className = "ws-live-banner__link ws-live-banner__link--primary";
        edit.href = data.editUrl;
        edit.textContent = "Edit page";
        bar.appendChild(edit);
      }

      const dash = document.createElement("a");
      dash.className = "ws-live-banner__link";
      dash.href = data.dashboardUrl || `${appUrl}/index.php?action=pages`;
      dash.textContent = "Studio";
      bar.appendChild(dash);

      document.body.appendChild(bar);
    })
    .catch(() => {});
})();
