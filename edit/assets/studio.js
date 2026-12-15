// studio.js — WYSite 2.0 Dashboard (100% CSP-compliant, zero inline <script>!)
(function () {
  const appUrl = document.body.dataset.appUrl || "/edit";
  const csrfToken = document.body.dataset.csrfToken || "";

  // ---------- Mobile Sidebar Toggle ----------
  const sidebar = document.getElementById("ws-sidebar");
  const menuButton = document.getElementById("ws-mobile-menu");
  const closeMenu = document.getElementById("ws-mobile-close");
  const mobile = window.matchMedia("(max-width: 900px)");
  function setMenu(open) {
    sidebar?.classList.toggle("is-open", open);
    menuButton?.setAttribute("aria-expanded", String(open));
    if (sidebar) sidebar.inert = mobile.matches && !open;
    if (open) closeMenu?.focus();
  }
  setMenu(false);
  mobile.addEventListener("change", () => setMenu(false));
  menuButton?.addEventListener("click", () => setMenu(!sidebar?.classList.contains("is-open")));
  closeMenu?.addEventListener("click", () => { setMenu(false); menuButton?.focus(); });
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && sidebar?.classList.contains("is-open")) closeMenu?.click();
  });
  document.addEventListener("click", (e) => {
    if (!sidebar?.contains(e.target) && !menuButton?.contains(e.target)) setMenu(false);
  });
  document.querySelector(".ws-nav__link.is-active")?.setAttribute("aria-current", "page");

  // ---------- Native <dialog> Modals ([data-ws-open-dialog] & [data-ws-close-dialog]) ----------
  document.querySelectorAll("[data-ws-open-dialog]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const id = btn.dataset.wsOpenDialog;
      const dlg = document.getElementById(id);
      if (dlg && typeof dlg.showModal === "function") {
        // Optional prefill for modals
        if (btn.dataset.wsFillField && btn.dataset.wsFillValue !== undefined) {
          const inp = dlg.querySelector(`[name="${btn.dataset.wsFillField}"]`);
          if (inp) {
            inp.value = btn.dataset.wsFillValue;
            inp.dispatchEvent(new Event("change", { bubbles: true }));
          }
        }
        if (btn.dataset.wsFillField2 && btn.dataset.wsFillValue2 !== undefined) {
          const inp2 = dlg.querySelector(`[name="${btn.dataset.wsFillField2}"]`);
          if (inp2) {
            if (inp2 instanceof HTMLInputElement && inp2.type === "checkbox") {
              inp2.checked = btn.dataset.wsFillValue2 === "1";
            } else {
              inp2.value = btn.dataset.wsFillValue2;
            }
          }
        }
        if (btn.dataset.wsFillTitle) {
          const h = dlg.querySelector("[data-ws-dialog-title]");
          if (h) h.textContent = btn.dataset.wsFillTitle;
        }
        dlg.showModal();
      }
    });
  });

  document.querySelectorAll("[data-ws-close-dialog]").forEach((btn) => {
    btn.addEventListener("click", () => {
      btn.closest("dialog")?.close();
    });
  });

  // ---------- Accessible In-App Confirm Modal (replaces window.confirm!) ----------
  const confirmDlg = document.getElementById("ws-confirm-dialog");
  const confirmMsg = document.getElementById("ws-confirm-message");
  const confirmOk = document.getElementById("ws-confirm-ok");
  let pendingForm = null;

  document.addEventListener("submit", (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    const msg = e.submitter?.dataset.wsConfirm || form.dataset.wsConfirm;
    if (!msg || form.dataset.wsConfirmed === "1") return;
    e.preventDefault();
    if (confirmDlg && confirmMsg && confirmOk) {
      pendingForm = { form, submitter: e.submitter };
      confirmMsg.textContent = msg;
      confirmDlg.showModal();
    }
  });

  confirmOk?.addEventListener("click", () => {
    if (pendingForm) {
      const { form, submitter } = pendingForm;
      pendingForm = null;
      confirmDlg.close();
      form.dataset.wsConfirmed = "1";
      form.requestSubmit(submitter || undefined);
      delete form.dataset.wsConfirmed;
    }
  });

  // ---------- Pages Instant Filter, Search, Select-All & Bulk Bar ----------
  const pagesTable = document.getElementById("ws-pages-table");
  if (pagesTable) {
    let activeFilter = "all";
    const searchInput = document.getElementById("ws-pages-search");
    const bulkBar = document.getElementById("ws-bulk-bar");
    const bulkCount = document.getElementById("ws-bulk-count");
    const selectAll = document.getElementById("ws-select-all");

    function filterRows() {
      const q = (searchInput?.value || "").trim().toLowerCase();
      pagesTable.querySelectorAll("tbody tr[data-page-row]").forEach((tr) => {
        const mode = tr.dataset.mode || "";
        const kind = tr.dataset.kind || "";
        const isDraft = tr.dataset.draft === "1";
        const isUnlisted = tr.dataset.unlisted === "1";
        const hay = (tr.dataset.search || "").toLowerCase();

        let matchFilter = true;
        if (activeFilter === "adopted") matchFilter = mode === "adopted";
        else if (activeFilter === "standalone") matchFilter = mode !== "adopted";
        else if (activeFilter === "posts") matchFilter = kind === "blog-post";
        else if (activeFilter === "pages") matchFilter = (kind === "page" || kind === "home") && tr.dataset.archive !== "1";
        else if (activeFilter === "archives") matchFilter = tr.dataset.archive === "1";
        else if (activeFilter === "drafts") matchFilter = isDraft;
        else if (activeFilter === "unlisted") matchFilter = isUnlisted;
        else if (activeFilter === "locked") matchFilter = (tr.dataset.locked || "") !== "";

        const matchSearch = !q || hay.includes(q);
        tr.hidden = !(matchFilter && matchSearch);
        const choice = tr.querySelector('input[name="paths[]"]');
        if (tr.hidden && choice) choice.checked = false;
      });
      document.getElementById("ws-no-matches").hidden = !!pagesTable.querySelector("tbody tr:not([hidden])");
      syncBulkBar();
    }

    document.querySelectorAll("[data-ws-page-filter]").forEach((pill) => {
      pill.setAttribute("aria-pressed", String(pill.classList.contains("is-active")));
      pill.addEventListener("click", () => {
        activeFilter = pill.dataset.wsPageFilter;
        document.querySelectorAll("[data-ws-page-filter]").forEach((p) => {
          p.classList.toggle("is-active", p === pill);
          p.setAttribute("aria-pressed", String(p === pill));
        });
        filterRows();
      });
    });

    searchInput?.addEventListener("input", filterRows);

    function syncBulkBar() {
      const checked = pagesTable.querySelectorAll('tbody input[name="paths[]"]:checked');
      if (bulkBar && bulkCount) {
        const visible = pagesTable.querySelectorAll("tbody tr:not([hidden])").length;
        selectAll.checked = visible > 0 && visible === checked.length;
        selectAll.indeterminate = checked.length > 0 && checked.length < visible;
        bulkBar.hidden = checked.length === 0;
        bulkCount.textContent = `${checked.length} selected`;
      }
    }

    selectAll?.addEventListener("change", () => {
      pagesTable.querySelectorAll('tbody tr:not([hidden]) input[name="paths[]"]').forEach((cb) => {
        cb.checked = selectAll.checked;
      });
      syncBulkBar();
    });

    pagesTable.addEventListener("change", (e) => {
      if (e.target instanceof HTMLInputElement && e.target.name === "paths[]") syncBulkBar();
    });
  }

  // ---------- Live Folder URL Preview on Create Page/Post Modal ----------
  const newTitle = document.getElementById("ws-new-title");
  const newSlug = document.getElementById("ws-new-slug");
  const newKind = document.getElementById("ws-new-kind");
  const urlPreview = document.getElementById("ws-url-preview");
  const postFields = document.getElementById("ws-post-fields");

  function slugify(s) {
    return s.toLowerCase().normalize("NFKD").replace(/[\u0300-\u036f]/g, "")
      .replace(/[^a-z0-9/]+/g, "-").replace(/^-+|-+$/g, "");
  }
  function updateUrlPreview() {
    if (!urlPreview) return;
    const kind = newKind?.value || "page";
    const form = newKind.form;
    const draft = form.elements.is_draft.checked;
    const title = form.querySelector("[data-ws-dialog-title]");
    title.textContent = kind === "home" ? "Create homepage" : kind === "blog-post" ? "New post" : "New page";
    postFields.hidden = kind !== "blog-post";
    postFields.querySelectorAll("input,textarea").forEach((el) => el.disabled = postFields.hidden);
    newSlug.closest("label").hidden = kind === "home";
    form.elements.publish_at.disabled = !draft;
    if (form.elements.add_to_menu) form.elements.add_to_menu.disabled = draft || form.elements.visibility.value === "unlisted";
    form.querySelector('[type="submit"]').textContent = draft ? "Create draft" : "Publish now";
    if (kind === "home") {
      urlPreview.textContent = "index.html (Homepage /)";
      return;
    }
    const custom = newSlug.value.trim().replace(/^\/+|\/+$/g, "");
    let path = custom || slugify(newTitle.value.replaceAll("/", "-")) || "new-page";
    if (!custom && kind === "blog-post") {
      const [year, month, day] = (form.elements.date.value || new Date().toISOString().slice(0, 10)).split("-");
      path = urlPreview.dataset.pattern.replace("{slug}", path).replace("{yyyy}", year).replace("{mm}", month).replace("{dd}", day);
    }
    if (path === "index") path = "index.html";
    if (!/\.html?$/i.test(path)) {
      path = path.split("/").map(slugify).filter(Boolean).join("/") + (urlPreview.dataset.style === "flat" ? ".html" : "/index.html");
    }
    urlPreview.textContent = path;
  }
  newTitle?.addEventListener("input", updateUrlPreview);
  newSlug?.addEventListener("input", updateUrlPreview);
  newKind?.form.addEventListener("change", updateUrlPreview);
  updateUrlPreview();

  // ---------- Unified Live Auto-Continuing Job Runner (NO batch limits!) ----------
  document.querySelectorAll("[data-ws-job-runner]").forEach((box) => {
    const jobId = box.dataset.wsJobRunner;
    if (!jobId) return;

    const phaseEl = box.querySelector("[data-job-phase]");
    const barEl = box.querySelector("[data-job-bar]");
    const pctEl = box.querySelector("[data-job-percent]");
    const statsEl = box.querySelector("[data-job-stats]");
    const logEl = box.querySelector("[data-job-log]");
    const summaryEl = box.querySelector("[data-job-summary]");
    const pauseBtn = box.querySelector("[data-job-pause]");
    const cancelBtn = box.querySelector("[data-job-cancel]");

    let paused = false;
    let consecutiveErrors = 0;

    pauseBtn?.addEventListener("click", () => {
      paused = !paused;
      pauseBtn.textContent = paused ? "Resume" : "Pause";
      if (!paused) tick();
    });

    cancelBtn?.addEventListener("click", async () => {
      paused = true;
      await fetch(`${appUrl}/index.php?action=job-cancel`, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfToken },
        body: JSON.stringify({ id: jobId, csrfToken }),
      }).catch(() => {});
      if (phaseEl) phaseEl.textContent = "Cancelled";
      if (pauseBtn) pauseBtn.hidden = true;
      if (cancelBtn) cancelBtn.hidden = true;
    });

    function renderJob(j) {
      if (phaseEl) phaseEl.textContent = `${j.phase} (${j.status})`;
      if (barEl) barEl.style.width = `${j.percent || 0}%`;
      if (pctEl) pctEl.textContent = `${j.percent || 0}%`;
      if (statsEl && j.stats) {
        statsEl.textContent = Object.entries(j.stats)
          .map(([k, v]) => `${k.replace(/_/g, " ")}: ${v}`)
          .join("  ·  ");
      }
      if (logEl && Array.isArray(j.log)) {
        logEl.textContent = j.log.join("\n");
        logEl.scrollTop = logEl.scrollHeight;
      }
      if (summaryEl && (j.summary || j.error)) {
        summaryEl.hidden = false;
        summaryEl.textContent = j.summary || j.error;
        summaryEl.className = "ws-flash " + (j.status === "failed" ? "ws-flash--error" : "ws-flash--success");
      }
      if (["completed", "failed", "cancelled"].includes(j.status)) {
        if (pauseBtn) pauseBtn.hidden = true;
        if (cancelBtn) cancelBtn.hidden = true;
      }
    }

    async function tick() {
      if (paused) return;
      try {
        const res = await fetch(`${appUrl}/index.php?action=job-tick`, {
          method: "POST",
          credentials: "same-origin",
          headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfToken },
          body: JSON.stringify({ id: jobId, csrfToken }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || `HTTP ${res.status}`);
        consecutiveErrors = 0;
        renderJob(data.job);
        if (["queued", "running"].includes(data.job.status)) {
          setTimeout(tick, 180);
        }
      } catch (err) {
        consecutiveErrors++;
        if (consecutiveErrors <= 5 && !paused) {
          if (phaseEl) phaseEl.textContent = `Reconnecting (attempt ${consecutiveErrors}/5)…`;
          setTimeout(tick, 1200 * consecutiveErrors);
        } else if (summaryEl) {
          summaryEl.hidden = false;
          summaryEl.className = "ws-flash ws-flash--error";
          summaryEl.textContent = `Connection interrupted (${err.message}). Click Resume to continue from where it stopped.`;
          paused = true;
          if (pauseBtn) pauseBtn.textContent = "Resume";
        }
      }
    }

    tick();
  });

  // ---------- Import Screen: Smart WordPress Auto-Detect & Method Switcher ----------
  const importForm = document.getElementById("ws-import-url-form");
  if (importForm) {
    const urlInput = document.getElementById("ws-import-url");
    const detectBtn = document.getElementById("ws-detect-btn");
    const detectStatus = document.getElementById("ws-detect-status");
    const crawlOpts = document.getElementById("ws-crawl-opts");
    const wpOpts = document.getElementById("ws-wp-opts");

    function syncImportAction() {
      const chosen = importForm.querySelector('input[name="import_method"]:checked')?.value || "crawl";
      importForm.action = `${appUrl}/index.php?action=${chosen === "wp-api" ? "import-start-wp-api" : "import-start-crawl"}`;
      if (crawlOpts) crawlOpts.hidden = chosen !== "crawl";
      if (wpOpts) wpOpts.hidden = chosen !== "wp-api";
    }
    importForm.querySelectorAll('input[name="import_method"]').forEach((r) => r.addEventListener("change", syncImportAction));
    syncImportAction();

    async function runDetect() {
      const url = (urlInput?.value || "").trim();
      if (!/^https?:\/\//i.test(url)) return;
      if (detectStatus) {
        detectStatus.hidden = false;
        detectStatus.className = "ws-flash ws-flash--info";
        detectStatus.textContent = "Probing site…";
      }
      try {
        const res = await fetch(`${appUrl}/index.php?action=import-detect`, {
          method: "POST",
          credentials: "same-origin",
          headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfToken },
          body: JSON.stringify({ url, csrfToken }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || "Probe failed");
        const info = data.info;
        if (info.is_wordpress) {
          detectStatus.className = "ws-flash ws-flash--success";
          detectStatus.textContent = `WordPress detected (${info.site_name || url}): ${info.posts_count} posts, ${info.pages_count} pages. Full HTML Mirror copies it exactly (every page, archive and feed at its old address, the theme's look) and marks posts and pages for editing. Choose "Rebuild in a WYSite theme" for a new look instead.`;
        } else {
          detectStatus.className = "ws-flash ws-flash--info";
          detectStatus.textContent = "Standard website detected (no WordPress REST API). Full HTML Mirror will copy every page into folder URLs ready for immediate editing.";
        }
      } catch (err) {
        if (detectStatus) {
          detectStatus.className = "ws-flash ws-flash--warning";
          detectStatus.textContent = err.message;
        }
      }
    }
    detectBtn?.addEventListener("click", runDetect);
  }

  // ---------- 4-Up Clean Theme Preview Modal (uses ?readonly=1!) ----------
  const previewDlg = document.getElementById("ws-theme-preview-dialog");
  const previewGrid = document.getElementById("ws-fourup-grid");
  const previewTitle = document.getElementById("ws-fourup-title");

  document.querySelectorAll("[data-ws-preview-theme]").forEach((btn) => {
    btn.addEventListener("click", () => {
      if (!previewDlg || !previewGrid) return;
      const themeId = btn.dataset.wsPreviewTheme;
      const themeName = btn.dataset.wsThemeName || themeId;
      const samples = JSON.parse(previewGrid.dataset.samples || "{}");
      if (previewTitle) previewTitle.textContent = `Preview: ${themeName}`;
      previewGrid.innerHTML = "";
      const entries = Object.entries(samples);
      if (!entries.length) {
        const p = document.createElement("p");
        p.className = "ws-muted";
        p.textContent = "Create or import at least one page to preview this theme.";
        previewGrid.appendChild(p);
      } else {
        const labels = { home: "Home", page: "Page", "blog-post": "Blog Post", blog: "Blog Index" };
        entries.forEach(([kind, pageKey]) => {
          const pane = document.createElement("div");
          pane.className = "ws-fourup__pane";
          const lbl = document.createElement("div");
          lbl.className = "ws-fourup__label";
          lbl.textContent = `${labels[kind] || kind} (${pageKey})`;
          const iframe = document.createElement("iframe");
          iframe.sandbox = "allow-same-origin";
          iframe.loading = "lazy";
          iframe.src = `${appUrl}/index.php?action=preview&readonly=1&theme=${encodeURIComponent(themeId)}&path=${encodeURIComponent(pageKey)}`;
          pane.append(lbl, iframe);
          previewGrid.appendChild(pane);
        });
      }
      previewDlg.showModal();
    });
  });

  // ---------- Visual Navigation Builder (Settings -> Navigation) ----------
  const navList = document.getElementById("ws-nav-builder-list");
  document.getElementById("ws-nav-add-row")?.addEventListener("click", () => {
    if (!navList) return;
    const row = document.createElement("div");
    row.className = "ws-row";
    row.style.marginBottom = "8px";
    row.innerHTML = `<input type="text" name="item_label[]" placeholder="Label" style="flex:1" required>
      <input type="text" name="item_href[]" placeholder="about/ or https://…" style="flex:1" required>
      <button type="button" class="ws-btn ws-btn--sm ws-btn--danger-outline" data-ws-remove-nav-row>Remove</button>`;
    navList.appendChild(row);
  });
  navList?.addEventListener("click", (e) => {
    if (e.target instanceof Element && e.target.hasAttribute("data-ws-remove-nav-row")) {
      e.target.closest(".ws-row")?.remove();
    }
  });

  // ---------- AI Settings: Test Connection & Load Live Models ----------
  const aiStatus = document.getElementById("ws-ai-status");
  document.getElementById("ws-ai-test-btn")?.addEventListener("click", async () => {
    if (aiStatus) { aiStatus.hidden = false; aiStatus.className = "ws-flash ws-flash--info"; aiStatus.textContent = "Testing connection…"; }
    try {
      const res = await fetch(`${appUrl}/index.php?action=settings-ai-test`, {
        method: "POST", credentials: "same-origin",
        headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfToken },
        body: JSON.stringify({ csrfToken }),
      });
      const data = await res.json();
      if (!res.ok || !data.ok) throw new Error(data.error || "Connection failed");
      if (aiStatus) { aiStatus.className = "ws-flash ws-flash--success"; aiStatus.textContent = `${data.message} (${data.model})`; }
    } catch (err) {
      if (aiStatus) { aiStatus.className = "ws-flash ws-flash--error"; aiStatus.textContent = err.message; }
    }
  });

  document.getElementById("ws-ai-models-btn")?.addEventListener("click", async () => {
    if (aiStatus) { aiStatus.hidden = false; aiStatus.className = "ws-flash ws-flash--info"; aiStatus.textContent = "Loading models…"; }
    const form = document.getElementById("ws-ai-form");
    try {
      const res = await fetch(`${appUrl}/index.php?action=settings-ai-models`, {
        method: "POST", credentials: "same-origin",
        headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfToken },
        body: JSON.stringify({
          provider: form?.querySelector('[name="provider"]')?.value || "",
          base_url: form?.querySelector('[name="base_url"]')?.value || "",
          api_key: form?.querySelector('[name="api_key"]')?.value || "",
          csrfToken,
        }),
      });
      const data = await res.json();
      if (!res.ok || !data.ok) throw new Error(data.error || "Could not load models");
      const dl = document.getElementById("ws-ai-models-datalist");
      if (dl) {
        dl.innerHTML = "";
        (data.models || []).forEach((m) => {
          const opt = document.createElement("option");
          opt.value = m;
          dl.appendChild(opt);
        });
      }
      if (aiStatus) { aiStatus.className = "ws-flash ws-flash--success"; aiStatus.textContent = `Loaded ${(data.models || []).length} model(s).`; }
    } catch (err) {
      if (aiStatus) { aiStatus.className = "ws-flash ws-flash--error"; aiStatus.textContent = err.message; }
    }
  });

  // ---------- Copy-to-Clipboard Helper ([data-ws-copy]) ----------
  document.querySelectorAll("[data-ws-copy]").forEach((btn) => {
    btn.addEventListener("click", async () => {
      const text = btn.dataset.wsCopy || "";
      if (!text) return;
      try {
        await navigator.clipboard.writeText(text);
        const orig = btn.textContent;
        btn.textContent = "Copied";
        setTimeout(() => { btn.textContent = orig; }, 1400);
      } catch {
        btn.textContent = text;
      }
    });
  });

  // ---------- Generic Select-All Checkbox ([data-ws-check-all]) ----------
  document.querySelectorAll("[data-ws-check-all]").forEach((master) => {
    master.addEventListener("change", () => {
      const target = master.dataset.wsCheckAll;
      if (!target) return;
      document.querySelectorAll(target).forEach((cb) => {
        if (cb instanceof HTMLInputElement && !cb.disabled) cb.checked = master.checked;
      });
    });
  });

  // ---------- Adopt Mode Toggle (Theme vs In-Place) ----------
  const adoptThemeBox = document.getElementById("ws-adopt-theme-options");
  document.querySelectorAll('input[name="adopt_mode"]').forEach((r) => {
    r.addEventListener("change", () => {
      if (adoptThemeBox) adoptThemeBox.hidden = r.value !== "theme";
    });
  });
})();
