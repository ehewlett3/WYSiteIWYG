// section-tools.js — WYSite 2.0 Arrange Mode, Cross-Page Style Carry & Reusable Sections
// Works on BOTH theme-adopted content blocks AND standalone HTML pages with zero window.prompt/confirm!

import { dedupeDomIds } from "./block-commands.js";

const CLIPBOARD_KEY = "wysite.clipboard.v2";
const STYLE_PROPS = [
  "display", "flexDirection", "flexWrap", "alignItems", "justifyContent", "gap",
  "gridTemplateColumns", "gridTemplateRows", "paddingTop", "paddingRight", "paddingBottom", "paddingLeft",
  "marginTop", "marginRight", "marginBottom", "marginLeft", "borderRadius",
  "borderTopWidth", "borderTopStyle", "borderTopColor", "borderBottomWidth", "borderBottomStyle", "borderBottomColor",
  "borderLeftWidth", "borderLeftStyle", "borderLeftColor", "borderRightWidth", "borderRightStyle", "borderRightColor",
  "backgroundColor", "backgroundImage", "color", "fontFamily", "fontSize", "fontWeight", "lineHeight", "textAlign", "boxShadow",
];

export function createSectionTools({ context, apiPost, apiGet, toast, openModal, isEditorChrome, computeCleanDomPath, onEditSection }) {
  let active = false;
  let selected = null;
  // Whether the selected element had a class attribute before Arrange marked it: unmarking must not leave
  // class="" behind on an element that had none (it would be saved into the page).
  let selectedHadClass = false;

  function stripToolClass(el, hadClassAttr) {
    el.classList.remove("ws-arrange-selected");
    if (!hadClassAttr && el.getAttribute("class") === "") el.removeAttribute("class");
  }

  /** innerHTML without the Arrange selection marker, which must never reach a saved file. */
  function cleanInnerHtml(container) {
    if (!container.querySelector(".ws-arrange-selected")) return container.innerHTML;
    const copy = container.cloneNode(true);
    copy.querySelectorAll(".ws-arrange-selected").forEach((el) => stripToolClass(el, selectedHadClass));
    return copy.innerHTML;
  }
  let bar = null;
  let drawer = null;
  const undoStack = new Map(); // scopeKey -> [html snapshots]

  const ARRANGE_TAGS = new Set([
    "section", "article", "div", "figure", "blockquote", "p", "ul", "ol", "table", "dl", "aside", "h1", "h2", "h3", "h4",
  ]);

  function findArrangeTarget(raw) {
    if (!(raw instanceof Element) || isEditorChrome(raw)) return null;
    // Embeds are picked atomically
    const embed = raw.closest("[data-wysite-embed]");
    if (embed && !isEditorChrome(embed)) return embed;
    let cur = raw;
    while (cur && cur !== document.body && cur !== document.documentElement) {
      if (cur.classList.contains("ws-block-region") || cur.hasAttribute("data-ws-slot")) return null;
      if (ARRANGE_TAGS.has(cur.tagName.toLowerCase())) {
        // Don't select the whole <main> or site container if inside a slot
        const slot = cur.closest("[data-ws-slot]");
        if (slot && cur === slot) return null;
        return cur;
      }
      cur = cur.parentElement;
    }
    return null;
  }

  function persistScope(anchorEl) {
    const slot = anchorEl.closest("[data-ws-slot]");
    if (slot) {
      const blockName = slot.dataset.wsSlot;
      const html = cleanInnerHtml(slot);
      return apiPost("save-block", {
        path: context.pageKey,
        name: blockName,
        html,
        baseHash: context.fileHash,
      }).then((data) => {
        context.fileHash = data.hash;
        slot.wysiteSource = html;
      });
    }
    // Standalone page: save parent container via byte-splice!
    const parent = anchorEl.parentElement && anchorEl.parentElement !== document.documentElement
      ? anchorEl.parentElement
      : document.body;
    return apiPost("save-selection", {
      path: context.pageKey,
      scope: "page",
      domPath: computeCleanDomPath(parent),
      baseHash: context.fileHash,
      html: cleanInnerHtml(parent),
    }).then((data) => {
      context.fileHash = data.hash;
    });
  }

  function snapshotBeforeMutate(anchorEl) {
    const slot = anchorEl.closest("[data-ws-slot]");
    const container = slot || anchorEl.parentElement || document.body;
    const key = slot ? `block:${slot.dataset.wsSlot}` : `dom:${computeCleanDomPath(container)}`;
    const list = undoStack.get(key) || [];
    list.push({ container, html: cleanInnerHtml(container) });
    if (list.length > 30) list.shift();
    undoStack.set(key, list);
  }

  function captureStylesForElement(el) {
    const cs = window.getComputedStyle(el);
    const decls = [];
    STYLE_PROPS.forEach((prop) => {
      const val = cs[prop];
      if (val && val !== "none" && val !== "normal" && val !== "auto" && val !== "0px" && val !== "rgba(0, 0, 0, 0)") {
        const cssProp = prop.replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`);
        decls.push(`${cssProp}: ${val};`);
      }
    });
    return decls.join(" ");
  }

  function selectElement(el) {
    if (selected) stripToolClass(selected, selectedHadClass);
    selected = el;
    if (!el) {
      bar?.remove();
      bar = null;
      return;
    }
    selectedHadClass = el.hasAttribute("class");
    el.classList.add("ws-arrange-selected");
    renderBar();
  }

  function renderBar() {
    bar?.remove();
    if (!selected) return;

    bar = document.createElement("div");
    bar.className = "ws-arrange-bar";

    // Ancestor breadcrumbs (up to 3 levels)
    const crumb = document.createElement("div");
    crumb.className = "ws-arrange-bar__crumb";
    const chain = [];
    let c = selected;
    while (c && c !== document.body && chain.length < 3) {
      if (!c.classList.contains("ws-block-region") && !c.hasAttribute("data-ws-slot")) {
        chain.unshift(c);
      }
      c = c.parentElement;
    }
    chain.forEach((node, idx) => {
      if (idx > 0) crumb.appendChild(document.createTextNode("›"));
      const b = document.createElement("button");
      b.type = "button";
      b.textContent = node.tagName.toLowerCase();
      b.addEventListener("click", () => selectElement(node));
      crumb.appendChild(b);
    });
    bar.appendChild(crumb);

    const addBtn = (label, onClick, cls = "") => {
      const b = document.createElement("button");
      b.type = "button";
      b.className = ["ws-arrange-btn", cls].filter(Boolean).join(" ");
      b.textContent = label;
      b.addEventListener("click", onClick);
      bar.appendChild(b);
    };

    addBtn("Edit", () => {
      const target = selected;
      selectElement(null);
      onEditSection(target);
    }, "ws-arrange-btn--primary");

    addBtn("Duplicate", async () => {
      snapshotBeforeMutate(selected);
      const clone = selected.cloneNode(true);
      stripToolClass(clone, selectedHadClass);
      dedupeDomIds(clone, document);
      selected.insertAdjacentElement("afterend", clone);
      try {
        await persistScope(clone);
        selectElement(clone);
        toast("Duplicated section.");
      } catch (e) { toast(e.message, "error"); }
    });

    addBtn("↑ Up", async () => {
      const prev = selected.previousElementSibling;
      if (!prev || isEditorChrome(prev)) return;
      snapshotBeforeMutate(selected);
      prev.insertAdjacentElement("beforebegin", selected);
      try {
        await persistScope(selected);
        positionBar();
        toast("Moved up.");
      } catch (e) { toast(e.message, "error"); }
    });

    addBtn("↓ Down", async () => {
      const next = selected.nextElementSibling;
      if (!next || isEditorChrome(next)) return;
      snapshotBeforeMutate(selected);
      next.insertAdjacentElement("afterend", selected);
      try {
        await persistScope(selected);
        positionBar();
        toast("Moved down.");
      } catch (e) { toast(e.message, "error"); }
    });

    addBtn("Copy", () => {
      const clone = selected.cloneNode(true);
      stripToolClass(clone, selectedHadClass);
      const styles = captureStylesForElement(selected);
      localStorage.setItem(CLIPBOARD_KEY, JSON.stringify({ html: clone.outerHTML, styles, from: context.pagePath }));
      toast("Copied section (with original styles captured).");
    });

    const clipRaw = localStorage.getItem(CLIPBOARD_KEY);
    if (clipRaw) {
      addBtn("Paste after", async () => {
        let clip;
        try { clip = JSON.parse(clipRaw); } catch { return; }
        const wrap = document.createElement("template");
        wrap.innerHTML = clip.html;
        const pasted = wrap.content.firstElementChild;
        if (!pasted) return;
        dedupeDomIds(pasted, document);

        let applyStyleCarry = false;
        if (clip.styles && clip.from !== context.pagePath) {
          const choice = await openModal({
            title: "Paste Section Style",
            body: "This section was copied from another page. Keep its original look via scoped component CSS, or let it inherit this page's theme?",
            confirmLabel: "Keep original look",
            cancelLabel: "Match this page",
          });
          applyStyleCarry = Boolean(choice?.confirmed);
        }

        snapshotBeforeMutate(selected);
        if (applyStyleCarry && clip.styles) {
          const scopeId = `wy-c-${Math.random().toString(36).slice(2, 8)}`;
          pasted.classList.add(scopeId);
          try {
            await apiPost("save-component-css", {
              id: scopeId,
              css: `.${scopeId} { ${clip.styles} }`,
            });
          } catch (e) { toast(e.message, "error"); }
        }
        selected.insertAdjacentElement("afterend", pasted);
        try {
          await persistScope(pasted);
          selectElement(pasted);
          toast("Pasted section.");
        } catch (e) { toast(e.message, "error"); }
      });
    }

    addBtn("Save reusable", async () => {
      const res = await openModal({
        title: "Save Reusable Section",
        body: "Name this section so you can insert it on any page from the Sections library.",
        inputPlaceholder: "e.g. Pricing Callout",
        confirmLabel: "Save section",
      });
      if (!res?.confirmed || !res.value) return;
      const clone = selected.cloneNode(true);
      stripToolClass(clone, selectedHadClass);
      try {
        await apiPost("component-save", {
          name: res.value,
          html: clone.outerHTML,
          styles: captureStylesForElement(selected),
        });
        toast(`Saved "${res.value}" to your sections library.`);
      } catch (e) { toast(e.message, "error"); }
    });

    addBtn("Insert…", () => openComponentsDrawer());

    addBtn("Delete", async () => {
      const res = await openModal({
        title: "Delete Section",
        body: "Remove this section from the page? (You can press Ctrl/Cmd+Z or restore a page revision.)",
        confirmLabel: "Delete",
      });
      if (!res?.confirmed) return;
      const parent = selected.parentElement;
      snapshotBeforeMutate(selected);
      const toRemove = selected;
      selectElement(null);
      toRemove.remove();
      try {
        await persistScope(parent);
        toast("Deleted section.");
      } catch (e) { toast(e.message, "error"); }
    }, "ws-arrange-btn--danger");

    document.body.appendChild(bar);
    positionBar();
  }

  function positionBar() {
    if (!bar || !selected) return;
    const rect = selected.getBoundingClientRect();
    const top = Math.max(8, Math.min(window.innerHeight - 108, rect.top - bar.offsetHeight - 8));
    const left = Math.max(8, Math.min(window.innerWidth - bar.offsetWidth - 8, rect.left));
    bar.style.top = `${top}px`;
    bar.style.left = `${left}px`;
  }

  async function openComponentsDrawer() {
    drawer?.remove();
    const data = await apiGet("components-list");
    const items = data?.components || [];

    drawer = document.createElement("aside");
    drawer.className = "ws-drawer";
    const head = document.createElement("div");
    head.className = "ws-drawer__head";
    const h3 = document.createElement("h3");
    h3.textContent = "Reusable Sections";
    const close = document.createElement("button");
    close.type = "button";
    close.className = "ws-comp-card__btn";
    close.textContent = "Close";
    close.addEventListener("click", () => { drawer?.remove(); drawer = null; });
    head.append(h3, close);

    const body = document.createElement("div");
    body.className = "ws-drawer__body";
    if (!items.length) {
      const empty = document.createElement("p");
      empty.style.color = "#64748b";
      empty.textContent = "No saved or theme sections yet. Select any section and click Save reusable.";
      body.appendChild(empty);
    }
    items.forEach((comp) => {
      const card = document.createElement("div");
      card.className = "ws-comp-card";
      const title = document.createElement("div");
      title.className = "ws-comp-card__title";
      title.textContent = `${comp.name} ${comp.source === "theme" ? "(Theme)" : "(Saved)"}`;
      const actions = document.createElement("div");
      actions.className = "ws-comp-card__actions";

      const insertAt = async (pos) => {
        if (!selected) return;
        const tpl = document.createElement("template");
        tpl.innerHTML = comp.html;
        const node = tpl.content.firstElementChild;
        if (!node) return;
        dedupeDomIds(node, document);
        snapshotBeforeMutate(selected);
        selected.insertAdjacentElement(pos, node);
        try {
          await persistScope(node);
          selectElement(node);
          toast(`Inserted "${comp.name}".`);
        } catch (e) { toast(e.message, "error"); }
      };

      const btnBefore = document.createElement("button");
      btnBefore.type = "button";
      btnBefore.className = "ws-comp-card__btn";
      btnBefore.textContent = "Insert before";
      btnBefore.addEventListener("click", () => insertAt("beforebegin"));

      const btnAfter = document.createElement("button");
      btnAfter.type = "button";
      btnAfter.className = "ws-comp-card__btn";
      btnAfter.textContent = "Insert after";
      btnAfter.addEventListener("click", () => insertAt("afterend"));

      actions.append(btnBefore, btnAfter);

      if (comp.source === "saved") {
        const btnDel = document.createElement("button");
        btnDel.type = "button";
        btnDel.className = "ws-comp-card__btn";
        btnDel.textContent = "Delete";
        btnDel.addEventListener("click", async () => {
          await apiPost("component-delete", { id: comp.id });
          card.remove();
          toast("Deleted saved section.");
        });
        actions.appendChild(btnDel);
      }

      card.append(title, actions);
      body.appendChild(card);
    });

    drawer.append(head, body);
    document.body.appendChild(drawer);
  }

  document.addEventListener("click", (e) => {
    if (!active || isEditorChrome(e.target)) return;
    const target = findArrangeTarget(e.target);
    if (!target) return;
    e.preventDefault();
    e.stopPropagation();
    selectElement(target);
  }, true);

  document.addEventListener("keydown", async (e) => {
    if (!active) return;
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === "z") {
      // Undo last arrange action
      for (const [, list] of undoStack) {
        if (list.length) {
          e.preventDefault();
          const snap = list.pop();
          snap.container.innerHTML = snap.html;
          selectElement(null);
          try {
            await persistScope(snap.container);
            toast("Undid arrange change.");
          } catch (err) { toast(err.message, "error"); }
          return;
        }
      }
    } else if (e.key === "Escape") {
      selectElement(null);
      drawer?.remove();
      drawer = null;
    }
  });

  window.addEventListener("scroll", positionBar, { passive: true });
  window.addEventListener("resize", positionBar, { passive: true });

  return {
    setActive(next) {
      active = Boolean(next);
      if (!active) {
        selectElement(null);
        drawer?.remove();
        drawer = null;
      }
    },
  };
}
