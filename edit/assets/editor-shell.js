// editor-shell.js — WYSite 2.0 Live Visual Editor Shell
// Unifies Edit mode (marked blocks + standalone direct edit), Visual Section Selector
// (with Shared Navigation & Shared Theme propagation on adopted pages!), and Arrange mode.

import { DropInWysiwyg } from "./dropin-wysiwyg.js";
import { createSectionTools } from "./section-tools.js";

const ctx = window.WYSITE_PREVIEW_CONTEXT;
if (ctx) {
  initEditorShell(ctx);
}

function initEditorShell(context) {
  let mode = "edit"; // 'edit' | 'select' | 'arrange'
  let activeInstance = null;
  let lockInterval = null;
  let pagesCache = null;
  let embedsCache = null;
  let mediaCache = null;

  const isAdopted = Boolean(context.isAdopted);
  const hasBlocks = Array.isArray(context.blocks) && context.blocks.length > 0;

  document.body.classList.add("ws-mode-edit");

  // ---------- Toasts & In-App Modals (zero window.confirm/alert/prompt!) ----------
  function toast(message, type = "ok") {
    const stack = document.getElementById("ws-toast-stack");
    if (!stack) return;
    const el = document.createElement("div");
    el.className = "ws-toast" + (type === "error" ? " ws-toast--error" : "");
    el.textContent = message;
    stack.appendChild(el);
    setTimeout(() => el.remove(), 4200);
  }

  function openModal({ title, body, confirmLabel = "Continue", cancelLabel = "Cancel", inputPlaceholder = null, checkboxLabel = null, checkboxDefault = true }) {
    return new Promise((resolve) => {
      const backdrop = document.createElement("div");
      backdrop.className = "ws-modal-backdrop";
      const box = document.createElement("div");
      box.className = "ws-modal";
      box.setAttribute("role", "dialog");
      box.setAttribute("aria-modal", "true");

      const h3 = document.createElement("h3");
      h3.textContent = title;
      const p = document.createElement("p");
      p.textContent = body;
      box.append(h3, p);

      let input = null;
      if (inputPlaceholder !== null) {
        input = document.createElement("input");
        input.type = "text";
        input.placeholder = inputPlaceholder;
        box.appendChild(input);
      }

      let checkbox = null;
      if (checkboxLabel) {
        const lbl = document.createElement("label");
        lbl.className = "ws-modal__check";
        checkbox = document.createElement("input");
        checkbox.type = "checkbox";
        checkbox.checked = checkboxDefault;
        const span = document.createElement("span");
        span.textContent = checkboxLabel;
        lbl.append(checkbox, span);
        box.appendChild(lbl);
      }

      const actions = document.createElement("div");
      actions.className = "ws-modal__actions";
      const cancelBtn = document.createElement("button");
      cancelBtn.type = "button";
      cancelBtn.className = "ws-modal__btn";
      cancelBtn.textContent = cancelLabel;
      const okBtn = document.createElement("button");
      okBtn.type = "button";
      okBtn.className = "ws-modal__btn ws-modal__btn--primary";
      okBtn.textContent = confirmLabel;

      const close = (result) => {
        backdrop.remove();
        resolve(result);
      };
      cancelBtn.addEventListener("click", () => close(null));
      okBtn.addEventListener("click", () => close({
        confirmed: true,
        value: input ? input.value.trim() : "",
        checked: checkbox ? checkbox.checked : false,
      }));
      backdrop.addEventListener("click", (e) => { if (e.target === backdrop) close(null); });
      backdrop.addEventListener("keydown", (e) => {
        if (e.key === "Escape") close(null);
        else if (e.key === "Enter" && input) okBtn.click();
      });

      actions.append(cancelBtn, okBtn);
      box.appendChild(actions);
      backdrop.appendChild(box);
      document.body.appendChild(backdrop);
      (input || okBtn).focus();
    });
  }

  // ---------- Backend JSON helpers ----------
  async function apiPost(action, payload) {
    const res = await fetch(`${context.appUrl}/index.php?action=${encodeURIComponent(action)}`, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/json",
        "Accept": "application/json",
        "X-CSRF-Token": context.csrfToken,
      },
      body: JSON.stringify({ ...payload, csrfToken: context.csrfToken }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) {
      throw new Error(data.error || `Request failed (HTTP ${res.status})`);
    }
    return data;
  }

  async function apiGet(action, params = {}) {
    const query = Object.entries(params).map(([k, v]) => `&${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join("");
    const res = await fetch(`${context.appUrl}/index.php?action=${encodeURIComponent(action)}${query}`, {
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) return null;
    return data;
  }

  async function uploadImage(file) {
    const fd = new FormData();
    fd.append("csrf_token", context.csrfToken);
    fd.append("image", file);
    fd.append("path", context.pageKey); // member-area pages keep their images in the area's own media folder
    const res = await fetch(`${context.appUrl}/index.php?action=upload-image`, {
      method: "POST",
      credentials: "same-origin",
      headers: { Accept: "application/json", "X-CSRF-Token": context.csrfToken },
      body: fd,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) throw new Error(data.error || "Upload failed");
    return data.url || data.path;
  }

  const linkSuggestions = () => {
    pagesCache ??= apiGet("pages-index", context.area ? { path: context.pageKey } : {}).then((d) => d?.pages || []);
    return pagesCache;
  };
  const embedsList = () => {
    embedsCache ??= apiGet("embeds-list").then((d) => d?.embeds || []);
    return embedsCache;
  };
  const mediaSuggestions = () => {
    mediaCache ??= apiGet("media-index", context.area ? { path: context.pageKey } : {}).then((d) => d?.media || []);
    return mediaCache;
  };

  // ---------- Advisory edit locks tied directly to open/close (no MutationObserver!) ----------
  function startLock() {
    apiPost("edit-lock", { path: context.pageKey, release: false }).catch(() => {});
    clearInterval(lockInterval);
    lockInterval = setInterval(() => {
      apiPost("edit-lock", { path: context.pageKey, release: false }).catch(() => {});
    }, 60000);
  }
  function stopLock() {
    clearInterval(lockInterval);
    lockInterval = null;
    apiPost("edit-lock", { path: context.pageKey, release: true }).catch(() => {});
  }

  // ---------- DOM Path builder matching server HtmlParser::domPath() ----------
  function isEditorChrome(el) {
    if (!(el instanceof Element)) return true;
    return Boolean(el.closest("#ws-editor-bar, .ws-toast-stack, .ws-drawer, .ws-modal-backdrop, .ws-arrange-bar, .ws-inspector-box, .ws-inspector-pill, .ws-viewport-overlay, .pm-dropin, .ws-block-triggers, .ws-block-trigger"));
  }

  function computeCleanDomPath(el) {
    // Walk up ignoring preview-only .ws-block-region / .ws-block-slot wrappers!
    const steps = [];
    let cur = el;
    while (cur && cur.nodeType === 1) {
      if (cur.classList.contains("ws-block-region") || cur.classList.contains("ws-block-slot")) {
        cur = cur.parentElement;
        continue;
      }
      const tag = cur.tagName.toLowerCase();
      let idx = 1;
      let sib = cur.previousElementSibling;
      while (sib) {
        if (!isEditorChrome(sib) && sib.tagName.toLowerCase() === tag) idx++;
        sib = sib.previousElementSibling;
      }
      steps.unshift(`${tag}:${idx}`);
      if (tag === "html") break;
      cur = cur.parentElement;
    }
    return steps.join(" > ");
  }

  // Adopted-page template elements that show per-page or site-wide values (data-wysite-field). The page
  // title is edited inline; the rest say where they are edited, since splicing their rendered HTML back into
  // the shared template would copy this page's values onto every page.
  const FIELD_HINTS = {
    content: {
      label: "Page content area · Edit the blocks inside",
      message: "This area holds the page's content blocks: click the text inside it to edit.",
    },
    menu: {
      label: "Shared navigation",
      message: "Edit the menu by clicking its links, or under Settings → Navigation.",
    },
    site: {
      label: "Site name & logo · Settings → Site",
      message: "The site name and logo are shared by every page: set them under Settings → Site.",
    },
    footer: {
      label: "Shared footer · Edit the footer block itself",
      message: "The footer is a shared block: click its text to edit it (administrators), and the change applies to every page in the theme.",
    },
    heading: {
      label: "Page heading · Double-click the title to rename the page",
      message: "Double-click the page title to rename the page; the rest of this heading comes from the theme.",
    },
    details: {
      label: "Page details · Pages → Details",
      message: "Dates, author and tags come from this page's details: edit them under Pages → Details.",
    },
    mixed: {
      label: "Theme layout with page content · Select a smaller part",
      message: "This part of the theme holds page-specific values. Select a smaller element inside it: the title, a content block, or fixed theme text.",
    },
    layout: {
      label: "Theme layout",
      message: "This comes from the theme. Edit page content in its blocks, the title by double-clicking it, and site-wide parts under Settings.",
    },
  };

  // ---------- Determine exact scope of any hovered/clicked element ----------
  function classifyElement(el) {
    const slot = el.closest("[data-ws-slot]");
    if (slot) {
      const region = slot.closest("[data-ws-block]");
      const blockName = slot.dataset.wsSlot;
      const blockType = region?.dataset.wsType || "page";
      const propagates = region?.dataset.wsPropagates === "1";
      const readonly = region?.dataset.wsReadonly === "1";
      const shared = region?.dataset.wsShared === "1";
      return {
        kind: propagates ? "nav-block" : "block",
        scope: propagates ? "nav" : "block",
        blockName,
        blockType,
        slot,
        target: slot,
        readonly,
        label: propagates
          ? `Shared Navigation (${blockName}) · Updates all adopted pages`
          : shared
            ? `Shared ${region?.dataset.wsLabel || blockName} · ${readonly ? "Admins only" : "Updates every page in the theme"}`
            : `${region?.dataset.wsLabel || blockName} · Page content`,
      };
    }

    // Outside marked blocks on an adopted page -> Shared Navigation or Shared Theme Section!
    if (isAdopted) {
      const navAncestor = el.closest("nav");
      if (navAncestor && !isEditorChrome(navAncestor) && navAncestor.querySelector("[data-ws-slot='main-menu']")) {
        const menuSlot = navAncestor.querySelector("[data-ws-slot='main-menu']");
        return {
          kind: "nav-block",
          scope: "nav",
          blockName: "main-menu",
          blockType: "menu",
          slot: menuSlot,
          target: menuSlot,
          readonly: false,
          label: "Shared Navigation · Updates all adopted pages",
        };
      }
      // Nearest annotated template element: fixed theme markup (tid) or a per-page/site value (field).
      const marked = el.closest("[data-wysite-tid], [data-wysite-field]");
      if (marked && !isEditorChrome(marked) && marked.hasAttribute("data-wysite-field")) {
        const field = marked.getAttribute("data-wysite-field");
        if (field === "title") {
          return {
            kind: "title",
            scope: "title",
            target: marked,
            tag: marked.tagName.toLowerCase(),
            readonly: false,
            label: "Page title · Saves to this page's details",
          };
        }
        const hint = FIELD_HINTS[field] || FIELD_HINTS.mixed;
        return { kind: "field", scope: "locked", target: marked, tag: marked.tagName.toLowerCase(), readonly: true, hint, label: hint.label };
      }
      const tidEl = marked;
      if (tidEl && !isEditorChrome(tidEl)) {
        const tag = tidEl.tagName.toLowerCase();
        return {
          kind: "template",
          scope: "template",
          target: tidEl,
          tid: Number(tidEl.getAttribute("data-wysite-tid")),
          tag,
          readonly: !context.isAdmin,
          label: context.isAdmin
            ? `Shared Theme <${tag}> · Updates adopted pages`
            : `Shared Theme <${tag}> (Admin only)`,
        };
      }

      // Anything else on an adopted page is generated from the theme: a page-scoped edit would be
      // discarded by the next rebuild, so it is never offered.
      return {
        kind: "field",
        scope: "locked",
        target: el,
        tag: el.tagName.toLowerCase(),
        readonly: true,
        hint: FIELD_HINTS.layout,
        label: FIELD_HINTS.layout.label,
      };
    }

    // Standalone HTML page element -> direct byte-splice in place!
    return {
      kind: "standalone",
      scope: "page",
      target: el,
      tag: el.tagName.toLowerCase(),
      readonly: false,
      label: `Standalone <${el.tagName.toLowerCase()}> · Edits in place`,
    };
  }

  // ---------- Open ProseMirror Editor ----------
  // A fully locked page opens read-only (LCK-3): every way into editing stops here.
  const readOnly = Boolean(context.readOnly);
  function refuseIfReadOnly() {
    if (!readOnly) return false;
    toast(context.readOnlyReason || "This page is locked.", "error");
    return true;
  }
  if (readOnly) {
    document.body.classList.add("ws-page-readonly");
    toast(context.readOnlyReason || "This page is locked.");
  }

  async function openBlockEditor(blockName, embedElToSelect = null) {
    if (refuseIfReadOnly()) return;
    if (activeInstance) {
      toast("Save or cancel your current edit first.", "error");
      return;
    }
    const region = document.querySelector(`[data-ws-block="${CSS.escape(blockName)}"]`);
    // A block alone in its element is marked on that element: region and slot are then the same.
    const slot = region?.hasAttribute("data-ws-slot") ? region : region?.querySelector(`[data-ws-slot="${CSS.escape(blockName)}"]`);
    if (!slot) return;
    if (region?.dataset.wsReadonly === "1") {
      toast(region.dataset.wsReadonlyReason || "This block can only be edited by an administrator.", "error");
      return;
    }

    const isNav = region?.dataset.wsPropagates === "1";
    const isSharedSync = region?.dataset.wsSharedPropagates === "1";
    const statusText = isNav
      ? "Shared Navigation — saving propagates to all theme-adopted pages"
      : isSharedSync
        ? `Shared ${region?.dataset.wsLabel || blockName} — saving updates every page in the ${region?.dataset.wsSharedScope === "area" ? "area" : "theme"}`
        : `${region?.dataset.wsLabel || blockName} — Ctrl/Cmd+S to save`;

    document.body.classList.add("ws-editing-active");
    startLock();

    try {
      const inst = await DropInWysiwyg.mount(slot, {
        inPlace: !isNav, // Menu opens cleanly below header so dropdowns/nav styles stay clear
        restoreHTML: slot.wysiteSource, // as the server sent it, before the theme's scripts ran
        mountAfterTarget: isNav ? (slot.closest("header") || slot) : undefined,
        statusText,
        uploadImage,
        linkSuggestions,
        mediaSuggestions,
        embeds: embedsList,
        onSave: async ({ html }) => {
          const hadEmptyEmbed = /data-wysite-embed="[^"]+"[^>]*>\s*<\/div>/i.test(html);
          const data = await apiPost("save-block", {
            path: context.pageKey,
            name: blockName,
            html,
            baseHash: context.fileHash,
          });
          context.fileHash = data.hash;
          slot.wysiteSource = html;
          if (data.menu_propagated > 0) {
            toast(`Saved navigation and propagated to ${data.menu_propagated} adopted page(s).`);
          } else if (typeof data.shared_propagated === "number") {
            const locked = data.locked_pages > 0 ? ` ${data.locked_pages} page(s) left as they were (locked, or not yours to edit).` : "";
            toast(`Saved. Updated ${data.shared_propagated} page(s) and ${data.shared_templates} template(s).${locked}`);
          } else {
            toast("Saved changes.");
          }
          if (hadEmptyEmbed) {
            setTimeout(() => window.location.reload(), 650);
          }
        },
        onCancel: () => {},
        onError: (msg) => toast(msg, "error"),
      });

      activeInstance = inst;
      // Hook destroy so cleanup always runs whether save or cancel finishes
      const origDestroy = inst.destroy.bind(inst);
      inst.destroy = () => {
        origDestroy();
        if (activeInstance === inst) activeInstance = null;
        document.body.classList.remove("ws-editing-active");
        stopLock();
      };

      if (embedElToSelect) inst.selectEmbedElement(embedElToSelect);
      inst.view.focus();
    } catch (err) {
      document.body.classList.remove("ws-editing-active");
      stopLock();
      toast(err.message || "Could not open editor.", "error");
    }
  }

  async function openSectionEditor(info) {
    if (refuseIfReadOnly()) return;
    if (activeInstance) {
      toast("Save or cancel your current edit first.", "error");
      return;
    }
    if (info.kind === "block" || info.kind === "nav-block") {
      return openBlockEditor(info.blockName);
    }
    if (info.kind === "title") {
      return openTitleEditor(info.target);
    }
    if (info.kind === "field") {
      toast(info.hint.message);
      return;
    }
    if (info.readonly) {
      toast("Shared theme chrome can only be edited by an administrator.", "error");
      return;
    }

    let propagateAllTemplates = false;
    if (info.kind === "template") {
      const isLandmark = ["header", "nav", "footer"].includes(info.tag);
      const res = await openModal({
        title: `Edit Shared Theme <${info.tag}>`,
        body: "This section belongs to your active theme template. Saving creates a backup and propagates your edits to all theme-adopted pages (standalone pages stay untouched).",
        confirmLabel: "Edit shared section",
        checkboxLabel: isLandmark ? `Propagate <${info.tag}> edit to ALL adopted pages (Home, Pages & Blog templates)` : null,
        checkboxDefault: true,
      });
      if (!res?.confirmed) return;
      propagateAllTemplates = Boolean(res.checked);
    }

    const target = info.target;
    const domPath = computeCleanDomPath(target);
    const statusText = info.kind === "template"
      ? `Shared Theme <${info.tag}> — saving updates ${propagateAllTemplates ? "all adopted templates" : "adopted pages"}`
      : `Standalone <${info.tag}> — byte-spliced directly into this HTML file`;

    document.body.classList.add("ws-editing-active");
    startLock();

    try {
      const inst = await DropInWysiwyg.mount(target, {
        inPlace: true,
        statusText,
        uploadImage,
        linkSuggestions,
        mediaSuggestions,
        embeds: embedsList,
        onSave: async ({ html }) => {
          const data = await apiPost("save-selection", {
            path: context.pageKey,
            scope: info.scope,
            domPath,
            tid: info.tid ?? -1,
            tag: info.tag,
            propagateAllTemplates,
            templateHash: context.templateHash,
            baseHash: context.fileHash,
            html,
          });
          context.fileHash = data.hash;
          if (data.propagated_pages > 0) {
            toast(`Updated shared theme section across ${data.propagated_pages} adopted page(s).`);
            setTimeout(() => window.location.reload(), 700);
          } else {
            toast("Saved section in place.");
          }
        },
        onCancel: () => {},
        onError: (msg) => toast(msg, "error"),
      });

      activeInstance = inst;
      const origDestroy = inst.destroy.bind(inst);
      inst.destroy = () => {
        origDestroy();
        if (activeInstance === inst) activeInstance = null;
        document.body.classList.remove("ws-editing-active");
        stopLock();
      };
      inst.view.focus();
    } catch (err) {
      document.body.classList.remove("ws-editing-active");
      stopLock();
      toast(err.message || "Could not open editor.", "error");
    }
  }

  // ---------- Inline page-title editor (adopted pages: the template element holding {{TITLE}}) ----------
  function openTitleEditor(el) {
    if (refuseIfReadOnly()) return;
    if (activeInstance) {
      toast("Save or cancel your current edit first.", "error");
      return;
    }
    const original = el.textContent;
    const normalize = (text) => text.replace(/\s+/g, " ").trim();
    let finished = false;

    el.setAttribute("contenteditable", "plaintext-only");
    if (el.contentEditable !== "plaintext-only") el.setAttribute("contenteditable", "true");
    el.setAttribute("spellcheck", "true");
    el.classList.add("ws-title-editing");
    document.body.classList.add("ws-editing-active");
    startLock();

    const onKey = (e) => {
      if (e.key === "Enter" || ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "s")) {
        e.preventDefault();
        e.stopPropagation();
        save();
      } else if (e.key === "Escape") {
        e.preventDefault();
        e.stopPropagation();
        cancel();
      }
    };
    const onBlur = () => save();
    const onPaste = (e) => {
      e.preventDefault();
      const text = normalize(e.clipboardData?.getData("text/plain") || "");
      document.execCommand("insertText", false, text);
    };

    const cleanup = () => {
      el.removeEventListener("keydown", onKey);
      el.removeEventListener("blur", onBlur);
      el.removeEventListener("paste", onPaste);
      el.removeAttribute("contenteditable");
      el.removeAttribute("spellcheck");
      el.classList.remove("ws-title-editing");
      document.body.classList.remove("ws-editing-active");
      stopLock();
      if (activeInstance === inst) activeInstance = null;
    };
    const cancel = () => {
      if (finished) return;
      finished = true;
      el.textContent = original;
      cleanup();
    };
    const save = async () => {
      if (finished) return;
      const title = normalize(el.textContent);
      if (title === normalize(original)) {
        cancel();
        return;
      }
      if (!title) {
        toast("The page title can't be empty.", "error");
        cancel();
        return;
      }
      finished = true;
      el.removeAttribute("contenteditable");
      try {
        const data = await apiPost("save-title", { path: context.pageKey, title, baseHash: context.fileHash });
        context.fileHash = data.hash;
        context.pageTitle = data.title;
        el.textContent = data.title;
        toast("Saved page title.");
      } catch (err) {
        el.textContent = original;
        toast(err.message || "Could not save the title.", "error");
      }
      cleanup();
    };

    el.addEventListener("keydown", onKey);
    el.addEventListener("blur", onBlur);
    el.addEventListener("paste", onPaste);
    const inst = { destroy: cancel };
    activeInstance = inst;
    el.focus();
    const range = document.createRange();
    range.selectNodeContents(el);
    const sel = window.getSelection();
    sel?.removeAllRanges();
    sel?.addRange(range);
  }

  // Double-click the page title (Edit mode) to rename the page in place.
  document.querySelectorAll('[data-wysite-field="title"]').forEach((el) => {
    if (isEditorChrome(el)) return;
    el.title = "Double-click to edit the page title";
    el.addEventListener("dblclick", (e) => {
      if (mode !== "edit" || activeInstance) return;
      e.preventDefault();
      openTitleEditor(el);
    });
  });

  // ---------- Block Trigger Buttons ----------
  document.querySelectorAll("[data-ws-edit-block]").forEach((btn) => {
    btn.addEventListener("click", (e) => {
      e.preventDefault();
      e.stopPropagation();
      openBlockEditor(btn.dataset.wsEditBlock);
    });
  });

  // Buttons of blocks marked on the page's own element live in a layer at the end of <body>: keep them over their blocks.
  const triggerLayer = document.querySelector(".ws-block-triggers");
  if (triggerLayer) {
    const pairs = Array.from(triggerLayer.children, (btn) => [btn, document.querySelector(`[data-ws-block="${CSS.escape(btn.dataset.wsEditBlock)}"]`)]).filter(([, block]) => block);
    const place = () => {
      const origin = triggerLayer.getBoundingClientRect();
      for (const [btn, block] of pairs) {
        const rect = block.getBoundingClientRect();
        btn.style.top = `${rect.top - origin.top + 4}px`;
        btn.style.left = `${Math.max(4, rect.right - origin.left - btn.offsetWidth - 4)}px`;
      }
    };
    place();
    new ResizeObserver(place).observe(document.body);
    window.addEventListener("resize", place);
    window.addEventListener("load", place);
    document.addEventListener("mouseover", (e) => {
      if (mode !== "edit" || activeInstance || !(e.target instanceof Element)) return;
      const overBtn = e.target.closest(".ws-block-trigger");
      for (const [btn, block] of pairs) {
        const on = btn === overBtn || block.contains(e.target);
        if (on && !btn.classList.contains("is-shown")) place();
        btn.classList.toggle("is-shown", on);
        block.classList.toggle("ws-block-hover", on);
        if (!on && block.getAttribute("class") === "") block.removeAttribute("class");
      }
    });
  }

  // Double-click inside any block opens it immediately in Edit mode
  document.querySelectorAll("[data-ws-slot]").forEach((slot) => {
    slot.addEventListener("dblclick", (e) => {
      if (mode !== "edit" || activeInstance) return;
      const embedEl = e.target instanceof Element ? e.target.closest("[data-wysite-embed]") : null;
      openBlockEditor(slot.dataset.wsSlot, embedEl);
    });
  });

  // ---------- Visual Section Selector Overlay ----------
  const inspectorBox = document.createElement("div");
  inspectorBox.className = "ws-inspector-box";
  inspectorBox.hidden = true;
  const inspectorPill = document.createElement("div");
  inspectorPill.className = "ws-inspector-pill";
  inspectorPill.hidden = true;
  document.body.append(inspectorBox, inspectorPill);

  const SELECTABLE_TAGS = new Set([
    "section", "article", "main", "header", "footer", "nav", "aside", "div",
    "p", "h1", "h2", "h3", "h4", "h5", "h6", "ul", "ol", "blockquote", "figure", "table", "dl",
  ]);

  function findInspectableTarget(rawTarget) {
    if (!(rawTarget instanceof Element) || isEditorChrome(rawTarget)) return null;
    let cur = rawTarget;
    while (cur && cur !== document.body && cur !== document.documentElement) {
      if (cur.classList.contains("ws-block-region") || cur.classList.contains("ws-block-slot")) {
        cur = cur.parentElement;
        continue;
      }
      if (SELECTABLE_TAGS.has(cur.tagName.toLowerCase())) {
        const rect = cur.getBoundingClientRect();
        if (rect.width >= 20 && rect.height >= 12) return cur;
      }
      cur = cur.parentElement;
    }
    return null;
  }

  function hideInspector() {
    inspectorBox.hidden = true;
    inspectorPill.hidden = true;
  }

  // On standalone pages (with zero WYSITE blocks), Edit mode ALSO offers hover-and-click section editing immediately!
  const inspectorActive = () => !readOnly && !activeInstance && (mode === "select" || (mode === "edit" && !hasBlocks));

  document.addEventListener("mousemove", (e) => {
    if (!inspectorActive()) {
      hideInspector();
      return;
    }
    const target = findInspectableTarget(e.target);
    if (!target) {
      hideInspector();
      return;
    }
    const info = classifyElement(target);
    const rect = info.target.getBoundingClientRect();
    inspectorBox.hidden = false;
    inspectorBox.dataset.scope = info.scope;
    inspectorBox.style.left = `${rect.left}px`;
    inspectorBox.style.top = `${rect.top}px`;
    inspectorBox.style.width = `${rect.width}px`;
    inspectorBox.style.height = `${rect.height}px`;

    inspectorPill.hidden = false;
    inspectorPill.dataset.scope = info.scope;
    inspectorPill.textContent = info.label;
    const pillTop = Math.max(8, rect.top - 28);
    const pillLeft = Math.min(window.innerWidth - 280, Math.max(8, rect.left));
    inspectorPill.style.top = `${pillTop}px`;
    inspectorPill.style.left = `${pillLeft}px`;
  }, true);

  document.addEventListener("click", (e) => {
    if (!inspectorActive()) return;
    if (isEditorChrome(e.target)) return;
    const target = findInspectableTarget(e.target);
    if (!target) return;
    e.preventDefault();
    e.stopPropagation();
    hideInspector();
    const info = classifyElement(target);
    openSectionEditor(info);
  }, true);

  // ---------- Arrange Mode (section-tools.js) ----------
  const arrangeTools = createSectionTools({
    context,
    apiPost,
    apiGet,
    toast,
    openModal,
    isEditorChrome,
    computeCleanDomPath,
    onEditSection: (el) => {
      setMode("edit");
      openSectionEditor(classifyElement(el));
    },
  });

  // ---------- Mode Switcher ----------
  function setMode(nextMode) {
    if (nextMode !== "edit" && refuseIfReadOnly()) return;
    if (activeInstance) {
      toast("Save or cancel your current edit before switching modes.", "error");
      return;
    }
    mode = nextMode;
    document.body.classList.remove("ws-mode-edit", "ws-mode-select", "ws-mode-arrange");
    document.body.classList.add(`ws-mode-${mode}`);
    hideInspector();
    arrangeTools.setActive(mode === "arrange");

    document.querySelectorAll("[data-ws-mode]").forEach((btn) => {
      const active = btn.dataset.wsMode === mode;
      btn.classList.toggle("is-active", active);
      btn.setAttribute("aria-pressed", active ? "true" : "false");
    });

    if (mode === "select") {
      toast("Select Section active: click any element on the page to edit it.");
    } else if (mode === "arrange") {
      toast("Arrange mode active: click any card, section, or block to duplicate, move, copy, paste, or save.");
    }
  }

  document.querySelectorAll("[data-ws-mode]").forEach((btn) => {
    btn.addEventListener("click", () => setMode(btn.dataset.wsMode));
  });

  // ---------- Responsive Viewport Preview ----------
  let viewportOverlay = null;
  const WIDTHS = { desktop: null, tablet: "768px", mobile: "375px" };

  document.querySelectorAll("[data-ws-width]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const wKey = btn.dataset.wsWidth;
      document.querySelectorAll("[data-ws-width]").forEach((b) => b.classList.toggle("is-active", b === btn));
      viewportOverlay?.remove();
      viewportOverlay = null;
      const px = WIDTHS[wKey];
      if (!px) return;

      viewportOverlay = document.createElement("div");
      viewportOverlay.className = "ws-viewport-overlay";
      const iframe = document.createElement("iframe");
      iframe.style.width = px;
      const u = new URL(window.location.href);
      u.searchParams.set("frame", "1");
      iframe.src = u.toString();
      viewportOverlay.appendChild(iframe);
      document.body.appendChild(viewportOverlay);
    });
  });

  // ---------- Keyboard Shortcuts Help (?) ----------
  function showShortcuts() {
    openModal({
      title: "Visual Editor Shortcuts",
      body: "Ctrl/Cmd+S: Save · Esc: Cancel · Ctrl/Cmd+B/I/U/K: Format & Link · Ctrl/Cmd+D: Duplicate block · Alt+Shift+↑/↓: Move block · Ctrl/Cmd+Alt+↑: Select parent block · Double-click any block to edit.",
      confirmLabel: "Got it",
      cancelLabel: "Close",
    });
  }
  document.getElementById("ws-shortcuts-btn")?.addEventListener("click", showShortcuts);
  document.addEventListener("keydown", (e) => {
    if (e.key === "?" && !activeInstance && !(e.target instanceof HTMLInputElement || e.target instanceof HTMLTextAreaElement)) {
      e.preventDefault();
      showShortcuts();
    }
  });
}
