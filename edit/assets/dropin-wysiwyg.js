// dropin-wysiwyg.js — Standalone ProseMirror HTML-fidelity editor (WYSite 2.0 upgraded)
import * as pm from "./pm-bundle.js";
import { buildSchema, createDocument, serializeDocument, schemaLoss } from "./html-fidelity.js";
import { duplicateBlock, moveBlock, selectParentBlock } from "./block-commands.js";

function buildUI({ onSave, onCancel, statusText = "" }) {
  const root = document.createElement("div");
  root.className = "pm-dropin";

  const toolbar = document.createElement("div");
  toolbar.className = "pm-toolbar";

  const popoverHost = document.createElement("div");
  popoverHost.className = "pm-popover-host";

  const editorHost = document.createElement("div");
  editorHost.className = "pm-editorHost";

  const sourceHost = document.createElement("div");
  sourceHost.className = "pm-sourceHost";

  const sourceEditor = document.createElement("textarea");
  sourceEditor.className = "pm-sourceEditor";
  sourceEditor.spellcheck = false;
  sourceEditor.setAttribute("aria-label", "Raw HTML source");
  sourceHost.appendChild(sourceEditor);

  const footer = document.createElement("div");
  footer.className = "pm-footer";

  const status = document.createElement("span");
  status.className = "pm-footer__status";
  status.textContent = statusText || "Ctrl/Cmd+S to save · Esc to cancel";

  const actions = document.createElement("div");
  actions.className = "pm-footer__actions";

  const makeBtn = (label, title, onClick, className = "") => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = ["pm-btn", className].filter(Boolean).join(" ");
    b.textContent = label;
    b.title = title;
    b.addEventListener("click", onClick);
    return b;
  };

  const saveBtn = makeBtn("Save", "Save changes (Ctrl/Cmd+S)", onSave, "pm-btn--save");
  const cancelBtn = makeBtn("Cancel", "Discard changes (Esc)", onCancel, "pm-btn--cancel");
  actions.append(cancelBtn, saveBtn);
  footer.append(status, actions);

  root.append(toolbar, popoverHost, editorHost, sourceHost, footer);

  return { root, toolbar, popoverHost, editorHost, sourceHost, sourceEditor, status, saveBtn, cancelBtn };
}

export const DropInWysiwyg = {
  async mount(target, opts = {}) {
    const el = typeof target === "string" ? document.querySelector(target) : target;
    if (!el) throw new Error("DropInWysiwyg.mount: target not found");
    if (el.__pmDropInMounted) return el.__pmDropInMounted;

    const { EditorState, Plugin, PluginKey, NodeSelection } = pm.state;
    const { EditorView, Decoration, DecorationSet } = pm.view;
    const { wrapInList, splitListItem, sinkListItem, liftListItem } = pm.list;
    const {
      baseKeymap, toggleMark, setBlockType, wrapIn, exitCode, joinUp, joinDown, lift, joinBackward,
    } = pm.commands;
    const { history, undo, redo } = pm.history;
    const { keymap } = pm.keymap;
    const {
      inputRules, wrappingInputRule, textblockTypeInputRule, smartQuotes, ellipsis, emDash,
    } = pm.inputrules;
    const {
      tableEditing, columnResizing, addRowAfter, deleteRow, addColumnAfter, deleteColumn,
      deleteTable, mergeCells, splitCell, toggleHeaderRow, toggleHeaderColumn, isInTable, goToNextCell,
    } = pm.tables;
    const { dropCursor } = pm.dropcursor;
    const { gapCursor } = pm.gapcursor;

    const schema = buildSchema();
    const linkTargetKey = new PluginKey("wysiteLinkTarget");
    const originalHTML = opts.restoreHTML ?? el.innerHTML;
    let destroyed = false;
    let saving = false;

    // ---------- Inline banner helpers (zero window.confirm / window.alert!) ----------
    function clearPopovers() {
      ui.popoverHost.innerHTML = "";
      if (view && !view.isDestroyed && linkTargetKey.getState(view.state)) view.dispatch(view.state.tr.setMeta(linkTargetKey, false));
    }

    function showErrorBanner(message) {
      clearPopovers();
      const box = document.createElement("div");
      box.className = "pm-popover pm-popover--error";
      const text = document.createElement("div");
      text.textContent = message;
      const row = document.createElement("div");
      row.className = "pm-popover__row";
      const dismiss = document.createElement("button");
      dismiss.type = "button";
      dismiss.className = "pm-btn";
      dismiss.textContent = "Dismiss";
      dismiss.addEventListener("click", clearPopovers);
      row.append(dismiss);
      box.append(text, row);
      ui.popoverHost.appendChild(box);
    }

    function askConfirm(message, confirmLabel = "Continue", danger = false) {
      if (typeof opts.confirm === "function") {
        return Promise.resolve(opts.confirm(message));
      }
      return new Promise((resolve) => {
        clearPopovers();
        const box = document.createElement("div");
        box.className = "pm-popover pm-popover--warn";
        const text = document.createElement("div");
        text.textContent = message;
        const row = document.createElement("div");
        row.className = "pm-popover__row";
        const noBtn = document.createElement("button");
        noBtn.type = "button";
        noBtn.className = "pm-btn";
        noBtn.textContent = "Keep editing";
        const yesBtn = document.createElement("button");
        yesBtn.type = "button";
        yesBtn.className = danger ? "pm-btn pm-btn--danger" : "pm-btn pm-btn--save";
        yesBtn.textContent = confirmLabel;
        const done = (val) => {
          clearPopovers();
          resolve(val);
        };
        noBtn.addEventListener("click", () => done(false));
        yesBtn.addEventListener("click", () => done(true));
        row.append(noBtn, yesBtn);
        box.append(text, row);
        ui.popoverHost.appendChild(box);
        noBtn.focus();
      });
    }

    // ---------- Raw & Embed NodeViews ----------
    function rawNodeView(node) {
      const inline = node.type.name === "raw_inline";
      const dom = document.createElement(inline ? "span" : "div");
      dom.className = "pm-raw" + (inline ? " pm-raw--inline" : "");
      dom.contentEditable = "false";
      dom.title = "Embedded content — edit in HTML mode (</>). Saved verbatim.";
      const content = document.createElement(inline ? "span" : "div");
      content.className = "pm-raw__content";
      content.innerHTML = node.attrs.html;
      const label = document.createElement("span");
      label.className = "pm-raw__label";
      label.textContent = "Embedded HTML — switch to </> source to edit";
      dom.append(content, label);
      return {
        dom,
        ignoreMutation: () => true,
        stopEvent: () => false,
        selectNode: () => dom.classList.add("is-selected"),
        deselectNode: () => dom.classList.remove("is-selected"),
      };
    }

    let embedCatalog = [];
    const embedViews = new Set();
    const embedsLoaded = Promise.resolve()
      .then(() => (opts.embeds ? opts.embeds() : []))
      .then((list) => { embedCatalog = Array.isArray(list) ? list : []; }, () => { embedCatalog = []; })
      .then(() => embedViews.forEach((refresh) => refresh()));

    const embedDefinition = (type) => embedCatalog.find((entry) => entry.type === type) || null;

    function embedInfo(html) {
      const template = document.createElement("template");
      template.innerHTML = html;
      const element = template.content.firstElementChild;
      return {
        type: element?.getAttribute("data-wysite-embed") || "",
        id: element?.getAttribute("data-embed-id") || "",
        empty: !element || element.innerHTML.trim() === "",
      };
    }

    function embedMarkup(type, id) {
      const div = document.createElement("div");
      div.className = "wysite-embed";
      div.setAttribute("data-wysite-embed", type);
      div.setAttribute("data-embed-id", id);
      return div.outerHTML;
    }

    function embedNodeView(initialNode, nodeView, getPos) {
      let node = initialNode;
      const dom = document.createElement("div");
      dom.className = "pm-raw pm-embed";
      dom.contentEditable = "false";
      const content = document.createElement("div");
      content.className = "pm-raw__content pm-embed__content";
      const placeholder = document.createElement("div");
      placeholder.className = "pm-embed__placeholder";
      const bar = document.createElement("div");
      bar.className = "pm-embed__bar";
      const label = document.createElement("span");
      label.className = "pm-embed__label";
      const edit = document.createElement("a");
      edit.className = "pm-embed__action";
      edit.textContent = "Manage";
      const remove = document.createElement("button");
      remove.type = "button";
      remove.className = "pm-embed__action";
      remove.textContent = "Remove";
      bar.append(label, edit, remove);
      dom.append(bar, content, placeholder);

      remove.addEventListener("click", (event) => {
        event.preventDefault();
        const pos = getPos();
        if (typeof pos !== "number") return;
        const current = nodeView.state.doc.nodeAt(pos);
        if (!current || current.type !== schema.nodes.embed) return;
        nodeView.dispatch(nodeView.state.tr.delete(pos, pos + current.nodeSize).scrollIntoView());
        nodeView.focus();
      });

      function render() {
        const info = embedInfo(node.attrs.html);
        const def = embedDefinition(info.type);
        const name = def?.label || info.type || "Embed";
        const item = def?.items?.find((e) => e.id === info.id);
        label.textContent = `${name}${item ? ` · ${item.label}` : info.id ? ` · ${info.id}` : ""}`;
        const editTarget = def?.editUrl || def?.editPage || "";
        if (editTarget) {
          const url = new URL(editTarget, document.baseURI);
          if (info.id) url.searchParams.set("id", info.id);
          edit.href = url.toString();
          edit.hidden = false;
        } else {
          edit.hidden = true;
        }
        content.innerHTML = node.attrs.html;
        placeholder.hidden = !info.empty;
        placeholder.textContent = `${name}${item ? `: ${item.label}` : info.id ? `: ${info.id}` : ""} — renders on save.`;
      }
      render();
      embedViews.add(render);

      return {
        dom,
        update(next) {
          if (next.type !== node.type) return false;
          if (next.attrs.html !== node.attrs.html) {
            node = next;
            render();
          }
          node = next;
          return true;
        },
        ignoreMutation: () => true,
        stopEvent: (event) => bar.contains(event.target),
        selectNode: () => dom.classList.add("is-selected"),
        deselectNode: () => dom.classList.remove("is-selected"),
        destroy: () => embedViews.delete(render),
      };
    }

    function insertEmbed(view, type, id) {
      const node = schema.nodes.embed.create({ html: embedMarkup(type, id) });
      view.dispatch(view.state.tr.replaceSelectionWith(node).scrollIntoView());
      view.focus();
    }

    function promptEmbed(view, definition) {
      clearPopovers();
      const dialog = document.createElement("div");
      dialog.className = "pm-popover pm-embed-dialog";
      const heading = document.createElement("div");
      const items = Array.isArray(definition.items) ? definition.items : [];
      const row = document.createElement("div");
      row.className = "pm-popover__row";
      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "pm-btn";
      cancel.textContent = "Cancel";
      const close = () => { clearPopovers(); view.focus(); };
      cancel.addEventListener("click", close);

      if (items.length) {
        heading.textContent = `Insert ${definition.label}`;
        const select = document.createElement("select");
        items.forEach((item) => {
          const option = document.createElement("option");
          option.value = item.id;
          option.textContent = item.label || item.id;
          select.appendChild(option);
        });
        const ok = document.createElement("button");
        ok.type = "button";
        ok.className = "pm-btn pm-btn--save";
        ok.textContent = "Insert";
        const apply = () => {
          const id = select.value;
          clearPopovers();
          if (id) insertEmbed(view, definition.type, id);
        };
        ok.addEventListener("click", apply);
        row.append(cancel, ok);
        dialog.append(heading, select, row);
        ui.popoverHost.appendChild(dialog);
        select.focus();
      } else {
        heading.textContent = `No ${definition.label} items exist yet.`;
        const editTarget = definition.editUrl || definition.editPage || "";
        if (editTarget) {
          const create = document.createElement("a");
          create.className = "pm-btn pm-btn--save";
          create.href = editTarget;
          create.textContent = `Create ${definition.label}`;
          row.append(create);
        }
        row.append(cancel);
        dialog.append(heading, row);
        ui.popoverHost.appendChild(dialog);
        cancel.focus();
      }
    }

    // ---------- Image upload & media picker ----------
    const placeholderKey = new PluginKey("imageUploadPlaceholder");

    function placeholderPlugin() {
      return new Plugin({
        key: placeholderKey,
        state: {
          init: () => DecorationSet.empty,
          apply(tr, set) {
            set = set.map(tr.mapping, tr.doc);
            const meta = tr.getMeta(this);
            if (meta?.add) {
              const { id, pos } = meta.add;
              const dom = document.createElement("span");
              dom.className = "pm-image-upload-placeholder";
              dom.textContent = "Uploading image…";
              set = set.add(tr.doc, [Decoration.widget(pos, dom, { id })]);
            } else if (meta?.remove) {
              set = set.remove(set.find(null, null, (spec) => spec.id === meta.remove.id));
            }
            return set;
          },
        },
        props: { decorations(state) { return this.getState(state); } },
      });
    }

    function findPlaceholder(state, id) {
      const decos = placeholderKey.getState(state);
      const found = decos.find(null, null, (spec) => spec.id === id);
      return found.length ? found[0].from : null;
    }

    const uploadImage = opts.uploadImage || (async (file) => URL.createObjectURL(file));

    async function startImageUpload({ view, file, posOverride = null, altText = "" }) {
      const id = Math.floor(Math.random() * 0xffffffff).toString(16);
      let tr = view.state.tr;
      let pos = posOverride;
      if (pos == null) {
        if (!tr.selection.empty) tr = tr.deleteSelection();
        pos = tr.selection.from;
      }
      tr = tr.setMeta(placeholderKey, { add: { id, pos } });
      view.dispatch(tr);

      try {
        const url = await uploadImage(file);
        if (destroyed) return;
        const insertPos = findPlaceholder(view.state, id);
        if (insertPos == null) return;
        const imageNode = schema.nodes.image.create({ src: url, alt: altText });
        view.dispatch(
          view.state.tr.replaceWith(insertPos, insertPos, imageNode)
            .setMeta(placeholderKey, { remove: { id } })
            .scrollIntoView()
        );
      } catch (error) {
        if (!destroyed) {
          view.dispatch(view.state.tr.setMeta(placeholderKey, { remove: { id } }));
          showErrorBanner(error?.message || "Image upload failed.");
        }
        opts.onError?.(error?.message || "Image upload failed.");
      }
    }

    function imagePasteDropPlugin() {
      return new Plugin({
        props: {
          handlePaste(view, event) {
            const items = event.clipboardData?.items;
            if (!items) return false;
            const files = [];
            for (const item of items) {
              if (item.kind === "file") {
                const f = item.getAsFile();
                if (f && /^image\//.test(f.type)) files.push(f);
              }
            }
            if (!files.length) return false;
            for (const f of files) startImageUpload({ view, file: f });
            return true;
          },
          handleDrop(view, event) {
            const dt = event.dataTransfer;
            if (!dt?.files?.length) return false;
            const files = [...dt.files].filter((f) => /^image\//.test(f.type));
            if (!files.length) return false;
            event.preventDefault();
            const coords = view.posAtCoords({ left: event.clientX, top: event.clientY });
            const dropPos = coords ? coords.pos : null;
            for (const f of files) startImageUpload({ view, file: f, posOverride: dropPos });
            return true;
          },
        },
      });
    }

    // ---------- Helpers ----------
    function markActive(state, markType) {
      const { from, $from, to, empty } = state.selection;
      if (empty) return !!markType.isInSet(state.storedMarks || $from.marks());
      return state.doc.rangeHasMark(from, to, markType);
    }

    function activeMarkAttrs(state, markType) {
      const { from, $from, to, empty } = state.selection;
      if (empty) {
        const found = markType.isInSet(state.storedMarks || $from.marks());
        return found ? found.attrs : null;
      }
      let attrs = null;
      state.doc.nodesBetween(from, to, (node) => {
        if (attrs) return false;
        const found = markType.isInSet(node.marks);
        if (found) attrs = found.attrs;
        return true;
      });
      return attrs;
    }

    function nodeActive(state, nodeType, attrs = {}) {
      const { $from, to, node } = state.selection;
      if (node) return node.hasMarkup(nodeType, attrs);
      return to <= $from.end() && $from.parent.hasMarkup(nodeType, attrs);
    }

    function inNodeType(state, nodeType) {
      const { $from } = state.selection;
      for (let d = $from.depth; d > 0; d--) {
        if ($from.node(d).type === nodeType) return true;
      }
      return false;
    }

    // ---------- Upgraded Link Dialog (supports editing existing links + unlink + page picker, zero stacking!) ----------
    let linkSuggestionsPromise = null;
    // The text a link applies to: the selection, or the whole link the cursor is in.
    function linkRange(state) {
      const { from, to, empty, $from } = state.selection;
      if (!empty) return { from, to };
      const mark = schema.marks.link.isInSet($from.marks());
      if (!mark) return { from, to };
      let start = $from.start();
      let range = null;
      $from.parent.forEach((node, offset) => {
        const nodeFrom = start + offset;
        const nodeTo = nodeFrom + node.nodeSize;
        if (!mark.isInSet(node.marks)) return;
        if (range && range.to === nodeFrom) range.to = nodeTo;
        else if (!range || range.to < from) range = { from: nodeFrom, to: nodeTo };
      });
      return range && range.from <= from && range.to >= from ? range : { from, to };
    }

    // While the link dialog has the focus the browser hides the selection: draw it, so it is clear what gets the link.
    function linkTargetPlugin() {
      return new Plugin({
        key: linkTargetKey,
        state: {
          init: () => false,
          apply: (tr, open) => tr.getMeta(linkTargetKey) ?? open,
        },
        props: {
          decorations(state) {
            if (!linkTargetKey.getState(state)) return null;
            const { from, to } = linkRange(state);
            return from === to ? null : DecorationSet.create(state.doc, [Decoration.inline(from, to, { class: "pm-link-target" })]);
          },
        },
      });
    }

    function promptLink(view) {
      clearPopovers();
      const link = schema.marks.link;
      const existingAttrs = activeMarkAttrs(view.state, link);

      const dialog = document.createElement("div");
      dialog.className = "pm-popover pm-link-dialog";
      const listId = `pm-link-pages-${Math.random().toString(36).slice(2, 8)}`;
      const input = document.createElement("input");
      input.type = "text";
      input.value = existingAttrs?.href || "";
      input.placeholder = "Type a page title or paste a URL (https://… or about/)";
      input.setAttribute("list", listId);
      input.setAttribute("aria-label", "Link URL");
      const datalist = document.createElement("datalist");
      datalist.id = listId;

      const newTab = document.createElement("label");
      const newTabBox = document.createElement("input");
      newTabBox.type = "checkbox";
      newTabBox.checked = existingAttrs?.htmlAttrs?.target === "_blank";
      newTab.append(newTabBox, document.createTextNode("Open in new tab"));

      const row = document.createElement("div");
      row.className = "pm-popover__row";
      row.append(newTab);

      if (existingAttrs) {
        const unlinkBtn = document.createElement("button");
        unlinkBtn.type = "button";
        unlinkBtn.className = "pm-btn pm-btn--danger";
        unlinkBtn.textContent = "Remove link";
        unlinkBtn.addEventListener("click", () => {
          const { from, to } = linkRange(view.state);
          view.dispatch(view.state.tr.removeMark(from, to, link));
          clearPopovers();
          view.focus();
        });
        row.append(unlinkBtn);
      }

      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "pm-btn";
      cancel.textContent = "Cancel";
      const ok = document.createElement("button");
      ok.type = "button";
      ok.className = "pm-btn pm-btn--save";
      ok.textContent = existingAttrs ? "Update link" : "Apply link";
      row.append(cancel, ok);
      dialog.append(input, datalist, row);
      ui.popoverHost.appendChild(dialog);
      view.dispatch(view.state.tr.setMeta(linkTargetKey, true));
      input.focus();
      input.select();

      const titleToUrl = new Map();
      if (opts.linkSuggestions) {
        linkSuggestionsPromise ??= Promise.resolve(opts.linkSuggestions()).catch(() => []);
        linkSuggestionsPromise.then((pages) => {
          (pages || []).forEach(({ title, url }) => {
            const option = document.createElement("option");
            option.value = title;
            option.label = url;
            titleToUrl.set(title, url);
            datalist.appendChild(option);
          });
        });
      }

      const close = () => { clearPopovers(); view.focus(); };
      const apply = () => {
        const typed = input.value.trim();
        const href = titleToUrl.get(typed) ?? typed;
        if (href) {
          const attrs = { href };
          if (newTabBox.checked) attrs.htmlAttrs = { target: "_blank", rel: "noopener" };
          const tr = view.state.tr;
          const { from, to } = linkRange(view.state); // as it is now: it may have changed while the dialog was open
          if (from === to) {
            const text = titleToUrl.has(typed) ? typed : href;
            tr.insertText(text, from).addMark(from, from + text.length, link.create(attrs));
          } else {
            tr.removeMark(from, to, link).addMark(from, to, link.create(attrs));
          }
          view.dispatch(tr);
        }
        close();
      };
      ok.addEventListener("click", apply);
      cancel.addEventListener("click", close);
      input.addEventListener("keydown", (event) => {
        if (event.key === "Enter") { event.preventDefault(); apply(); }
        else if (event.key === "Escape") { event.preventDefault(); event.stopPropagation(); close(); }
      });
    }

    // ---------- Upgraded Image Popover (Upload + Media Library Picker + URL + Alt text!) ----------
    let mediaSuggestionsPromise = null;
    function promptImage(view) {
      clearPopovers();
      const dialog = document.createElement("div");
      dialog.className = "pm-popover pm-link-dialog";

      const urlInput = document.createElement("input");
      urlInput.type = "text";
      urlInput.placeholder = "Image URL (or upload / pick from Media Library below)";
      urlInput.setAttribute("aria-label", "Image URL");

      const altInput = document.createElement("input");
      altInput.type = "text";
      altInput.placeholder = "Alt text (describes image for accessibility)";
      altInput.setAttribute("aria-label", "Image alt text");

      const mediaStrip = document.createElement("div");
      mediaStrip.className = "pm-media-strip";
      mediaStrip.hidden = true;

      const row = document.createElement("div");
      row.className = "pm-popover__row";

      const uploadBtn = document.createElement("button");
      uploadBtn.type = "button";
      uploadBtn.className = "pm-btn";
      uploadBtn.textContent = "Upload file…";
      uploadBtn.style.marginRight = "auto";
      uploadBtn.addEventListener("click", () => {
        const fileInput = document.createElement("input");
        fileInput.type = "file";
        fileInput.accept = "image/*";
        fileInput.onchange = () => {
          const file = fileInput.files?.[0];
          if (file) {
            const altVal = altInput.value.trim();
            clearPopovers();
            startImageUpload({ view, file, altText: altVal });
          }
        };
        fileInput.click();
      });

      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "pm-btn";
      cancel.textContent = "Cancel";
      const ok = document.createElement("button");
      ok.type = "button";
      ok.className = "pm-btn pm-btn--save";
      ok.textContent = "Insert image";
      row.append(uploadBtn, cancel, ok);
      dialog.append(urlInput, altInput, mediaStrip, row);
      ui.popoverHost.appendChild(dialog);
      urlInput.focus();

      const close = () => { clearPopovers(); view.focus(); };
      const insertUrl = (src) => {
        if (!src) return close();
        const imgNode = schema.nodes.image.create({ src, alt: altInput.value.trim() });
        view.dispatch(view.state.tr.replaceSelectionWith(imgNode).scrollIntoView());
        close();
      };

      ok.addEventListener("click", () => insertUrl(urlInput.value.trim()));
      cancel.addEventListener("click", close);
      urlInput.addEventListener("keydown", (e) => {
        if (e.key === "Enter") { e.preventDefault(); insertUrl(urlInput.value.trim()); }
        else if (e.key === "Escape") { e.preventDefault(); e.stopPropagation(); close(); }
      });

      if (opts.mediaSuggestions) {
        mediaSuggestionsPromise ??= Promise.resolve(opts.mediaSuggestions()).catch(() => []);
        mediaSuggestionsPromise.then((items) => {
          const images = (items || []).filter((m) => m.is_image !== false).slice(0, 24);
          if (!images.length) return;
          mediaStrip.hidden = false;
          images.forEach((m) => {
            const tile = document.createElement("button");
            tile.type = "button";
            tile.className = "pm-media-thumb";
            tile.title = m.path;
            const thumb = document.createElement("img");
            thumb.src = m.url || m.path;
            thumb.alt = m.name || "";
            const name = document.createElement("span");
            name.textContent = m.name || m.path;
            tile.append(thumb, name);
            tile.addEventListener("click", () => insertUrl(m.path));
            mediaStrip.appendChild(tile);
          });
        });
      }
    }

    // ---------- Table & List helpers ----------
    function insertTableCmd({ rows = 3, cols = 3 } = {}) {
      return (state, dispatch) => {
        const { table: tableType, table_row: rowType, table_header: headerType, table_cell: cellType } = schema.nodes;
        if (!tableType || !rowType || !cellType) return false;
        const rowNodes = [];
        for (let r = 0; r < rows; r++) {
          const cells = [];
          const cType = r === 0 && headerType ? headerType : cellType;
          for (let c = 0; c < cols; c++) {
            const cell = cType.createAndFill();
            if (cell) cells.push(cell);
          }
          rowNodes.push(rowType.create(null, cells));
        }
        const table = tableType.create(null, rowNodes);
        if (!table) return false;
        if (dispatch) dispatch(state.tr.replaceSelectionWith(table).scrollIntoView());
        return true;
      };
    }

    function inListItem(state) { return inNodeType(state, schema.nodes.list_item); }
    function atStartOfTextblock(state) {
      const sel = state.selection;
      return sel.empty && sel.$from.parent.isTextblock && sel.$from.parentOffset === 0;
    }
    function emptyTextblockAtCursor(state) {
      const sel = state.selection;
      return sel.empty && sel.$from.parent.isTextblock && sel.$from.parent.content.size === 0;
    }

    function nearestListAncestor($from) {
      const { bullet_list: bullet, ordered_list: ordered } = schema.nodes;
      for (let d = $from.depth; d > 0; d--) {
        const node = $from.node(d);
        if (node.type === bullet || node.type === ordered) return { depth: d, node };
      }
      return null;
    }

    function setNearestListType(listType) {
      return (state, dispatch) => {
        const found = nearestListAncestor(state.selection.$from);
        if (!found || found.node.type === listType) return false;
        if (dispatch) {
          dispatch(state.tr.setNodeMarkup(state.selection.$from.before(found.depth), listType, found.node.attrs, found.node.marks).scrollIntoView());
        }
        return true;
      };
    }

    function toggleListRich(listType) {
      const { list_item: li, bullet_list: bullet, ordered_list: ordered } = schema.nodes;
      return (state, dispatch, view) => {
        const found = nearestListAncestor(state.selection.$from);
        if (found) {
          if (found.node.type === listType) return liftListItem(li)(state, dispatch, view);
          if (found.node.type === bullet || found.node.type === ordered) return setNearestListType(listType)(state, dispatch, view);
        }
        return wrapInList(listType)(state, dispatch, view);
      };
    }

    function clearFormattingCmd(state, dispatch) {
      const { from, to, empty } = state.selection;
      if (empty) return false;
      let tr = state.tr;
      Object.values(schema.marks).forEach((markType) => {
        tr = tr.removeMark(from, to, markType);
      });
      if (dispatch) dispatch(tr);
      return true;
    }

    function richListKeymapPlugin() {
      const li = schema.nodes.list_item;
      const splitLI = splitListItem(li);
      const sinkLI = sinkListItem(li);
      const liftLI = liftListItem(li);
      return keymap({
        Enter: (s, d, v) => (!isInTable(s) && inListItem(s) ? splitLI(s, d, v) : false),
        Tab: (s, d, v) => (isInTable(s) ? goToNextCell(1)(s, d, v) : (inListItem(s) ? sinkLI(s, d, v) : false)),
        "Shift-Tab": (s, d, v) => (isInTable(s) ? goToNextCell(-1)(s, d, v) : (inListItem(s) ? liftLI(s, d, v) : false)),
        "Mod-]": (s, d, v) => (!isInTable(s) && inListItem(s) ? sinkLI(s, d, v) : false),
        "Mod-[": (s, d, v) => (!isInTable(s) && inListItem(s) ? liftLI(s, d, v) : false),
        Backspace: (s, d, v) => {
          if (isInTable(s) || !inListItem(s)) return false;
          if (emptyTextblockAtCursor(s)) return liftLI(s, d, v);
          if (atStartOfTextblock(s)) return joinBackward(s, d, v) || liftLI(s, d, v);
          return false;
        },
        "Mod-Shift-8": toggleListRich(schema.nodes.bullet_list),
        "Mod-Shift-7": toggleListRich(schema.nodes.ordered_list),
      });
    }

    // Markdown input rules (# heading, > quote, - list, 1. list, ``` code)
    const mdRules = [
      ...smartQuotes, ellipsis, emDash,
      textblockTypeInputRule(/^(#{1,6})\s$/, schema.nodes.heading, (m) => ({ level: m[1].length })),
      wrappingInputRule(/^\s*>\s$/, schema.nodes.blockquote),
      wrappingInputRule(/^\s*([-+*])\s$/, schema.nodes.bullet_list),
      wrappingInputRule(/^(\d+)\.\s$/, schema.nodes.ordered_list, (m) => ({ order: +m[1] }), (m, n) => n.childCount + n.attrs.order === +m[1]),
      textblockTypeInputRule(/^```$/, schema.nodes.code_block),
    ];

    // ---------- Mount ----------
    let instance;
    const ui = buildUI({
      statusText: opts.statusText || "",
      onSave: async () => instance.save(),
      onCancel: async () => instance.cancel({ confirmIfDirty: true }),
    });

    if (opts.rootClassName) ui.root.classList.add(opts.rootClassName);
    if (opts.rootStyle && typeof opts.rootStyle === "object") {
      Object.entries(opts.rootStyle).forEach(([k, v]) => {
        if (v !== null && v !== undefined && v !== "") ui.root.style.setProperty(k, v);
      });
    }

    const mountAfterTarget = opts.mountAfterTarget || el;
    const inPlace = Boolean(opts.inPlace);
    const savedAttrs = inPlace ? Array.from(el.attributes, (a) => [a.name, a.value]) : null;
    if (inPlace) {
      ui.root.classList.add("pm-dropin--inplace");
      ui.editorHost.style.display = "none";
      el.insertAdjacentElement("beforebegin", ui.root);
    } else {
      el.style.display = "none";
      mountAfterTarget.insertAdjacentElement("afterend", ui.root);
    }

    function restoreElement(html) {
      try { view.destroy(); } catch {}
      if (inPlace) {
        for (const attr of Array.from(el.attributes)) el.removeAttribute(attr.name);
        for (const [name, value] of savedAttrs) el.setAttribute(name, value);
      }
      el.innerHTML = html;
    }

    const plugins = [
      history(),
      inputRules({ rules: mdRules }),
      richListKeymapPlugin(),
      keymap({
        "Mod-b": toggleMark(schema.marks.strong),
        "Mod-i": toggleMark(schema.marks.em),
        "Mod-e": toggleMark(schema.marks.code),
        "Mod-u": toggleMark(schema.marks.inline_tag, { tag: "u" }),
        "Mod-Shift-x": toggleMark(schema.marks.inline_tag, { tag: "s" }),
        "Mod-k": (s, d, v) => { promptLink(v); return true; },
        "Mod-d": duplicateBlock,
        "Alt-Shift-ArrowUp": moveBlock(-1),
        "Alt-Shift-ArrowDown": moveBlock(1),
        "Mod-Alt-ArrowUp": selectParentBlock,
        "Mod-z": undo,
        "Shift-Mod-z": redo,
        "Mod-y": redo,
        "Alt-ArrowUp": joinUp,
        "Alt-ArrowDown": joinDown,
        "Mod-BracketLeft": lift,
        "Mod-Enter": exitCode,
      }),
      keymap(baseKeymap),
      dropCursor(),
      gapCursor(),
      columnResizing(),
      tableEditing(),
      placeholderPlugin(),
      linkTargetPlugin(),
      imagePasteDropPlugin(),
    ];

    const initialSourceHTML = opts.initialHTML ?? originalHTML;
    let parsed = createDocument(schema, initialSourceHTML);
    let initialDoc = parsed.doc;

    const state = EditorState.create({ schema, doc: parsed.doc, plugins });

    let view;
    let sourceMode = false;
    let sourceDirty = false;

    // Fix: Editing in raw HTML source mode immediately marks dirty!
    ui.sourceEditor.addEventListener("input", () => {
      sourceDirty = true;
    });

    function currentHTML() {
      if (sourceMode) return ui.sourceEditor.value;
      if (view.state.doc.eq(initialDoc)) return parsed.html ?? initialSourceHTML;
      return serializeDocument(schema, view.state.doc, parsed.segments).html;
    }

    function isDirty() {
      return sourceDirty || !view.state.doc.eq(initialDoc) || (parsed.html !== undefined && parsed.html !== initialSourceHTML);
    }

    function setSourceMode(nextMode) {
      clearPopovers();
      if (nextMode) {
        ui.sourceEditor.value = currentHTML();
      } else {
        const html = ui.sourceEditor.value;
        const wasDirty = isDirty();
        parsed = createDocument(schema, html);
        parsed.html = html;
        initialDoc = parsed.doc;
        sourceDirty = wasDirty || html !== initialSourceHTML;
        view.updateState(EditorState.create({ schema, doc: parsed.doc, plugins }));
      }
      sourceMode = nextMode;
      ui.sourceHost.classList.toggle("is-active", sourceMode);
      if (inPlace) el.style.display = sourceMode ? "none" : "";
      else ui.editorHost.style.display = sourceMode ? "none" : "";
      (sourceMode ? ui.sourceEditor : view).focus();
      instance?.updateToolbar?.();
    }

    function buildToolbar() {
      const controls = [];
      const svg = (paths) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;
      const ICONS = {
        undo: svg('<path d="M3 7v6h6"/><path d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/>'),
        redo: svg('<path d="M21 7v6h-6"/><path d="M3 17a9 9 0 0 1 9-9 9 9 0 0 1 6 2.3L21 13"/>'),
        bold: svg('<path d="M14 12a4 4 0 0 0 0-8H6v8"/><path d="M15 20a4 4 0 0 0 0-8H6v8Z"/>'),
        italic: svg('<line x1="19" y1="4" x2="10" y2="4"/><line x1="14" y1="20" x2="5" y2="20"/><line x1="15" y1="4" x2="9" y2="20"/>'),
        underline: svg('<path d="M6 4v6a6 6 0 0 0 12 0V4"/><line x1="4" y1="20" x2="20" y2="20"/>'),
        strike: svg('<path d="M16 4H9a3 3 0 0 0-2.83 4"/><path d="M14 12a4 4 0 0 1 0 8H6"/><line x1="4" y1="12" x2="20" y2="12"/>'),
        code: svg('<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>'),
        clear: svg('<path d="m7 21-4.3-4.3c-1-1-1-2.5 0-3.4l9.6-9.6c1-1 2.5-1 3.4 0l5.6 5.6c1 1 1 2.5 0 3.4L13 21"/><path d="M22 21H7"/>'),
        bulletList: svg('<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>'),
        orderedList: svg('<line x1="10" y1="6" x2="21" y2="6"/><line x1="10" y1="12" x2="21" y2="12"/><line x1="10" y1="18" x2="21" y2="18"/><path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/>'),
        quote: svg('<path d="M3 21c3 0 7-1 7-8V5c0-1.25-.756-2.017-2-2H4c-1.25 0-2 .75-2 1.972V11c0 1.25.75 2 2 2 1 0 1 0 1 1v1c0 1-1 2-2 2s-1 .008-1 1.031V20c0 1 0 1 1 1z"/><path d="M15 21c3 0 7-1 7-8V5c0-1.25-.757-2.017-2-2h-4c-1.25 0-2 .75-2 1.972V11c0 1.25.75 2 2 2h.75c0 2.25.25 4-2.75 4v3c0 1 0 1 1 1z"/>'),
        hr: svg('<line x1="3" y1="12" x2="21" y2="12"/>'),
        link: svg('<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>'),
        image: svg('<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/>'),
        source: svg('<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/><line x1="13" y1="4" x2="11" y2="20"/>'),
        duplicate: svg('<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>'),
        moveUp: svg('<polyline points="18 15 12 9 6 15"/>'),
        moveDown: svg('<polyline points="6 9 12 15 18 9"/>'),
        parent: svg('<rect x="3" y="3" width="18" height="18" rx="2"/><rect x="7" y="7" width="10" height="10" rx="1"/>'),
      };

      const register = (control, allowWhenSource = false) => {
        controls.push({ control, allowWhenSource });
        return control;
      };
      const addSep = () => {
        const s = document.createElement("span");
        s.className = "pm-sep";
        s.setAttribute("aria-hidden", "true");
        ui.toolbar.appendChild(s);
      };
      const add = (iconName, title, commandFactory) => {
        const b = document.createElement("button");
        b.type = "button";
        b.className = "pm-btn";
        b.innerHTML = ICONS[iconName] || "";
        b.title = title;
        b.setAttribute("aria-label", title);
        b.addEventListener("click", () => {
          commandFactory()(view.state, view.dispatch, view);
          view.focus();
          updateToolbar();
        });
        ui.toolbar.appendChild(b);
        return register(b);
      };

      add("undo", "Undo (Ctrl/Cmd+Z)", () => undo);
      add("redo", "Redo (Ctrl/Cmd+Shift+Z)", () => redo);
      addSep();

      const headingSelect = document.createElement("select");
      headingSelect.className = "pm-btn";
      headingSelect.title = "Text style";
      headingSelect.setAttribute("aria-label", "Text style");
      [
        ["paragraph", "Paragraph"], ["h1", "Heading 1"], ["h2", "Heading 2"],
        ["h3", "Heading 3"], ["h4", "Heading 4"], ["h5", "Heading 5"], ["h6", "Heading 6"],
      ].forEach(([val, lbl]) => {
        const o = document.createElement("option");
        o.value = val;
        o.textContent = lbl;
        headingSelect.appendChild(o);
      });
      headingSelect.addEventListener("change", () => {
        const val = headingSelect.value;
        if (val === "paragraph") setBlockType(schema.nodes.paragraph)(view.state, view.dispatch, view);
        else setBlockType(schema.nodes.heading, { level: Number(val.slice(1)) })(view.state, view.dispatch, view);
        view.focus();
        updateToolbar();
      });
      ui.toolbar.appendChild(headingSelect);
      register(headingSelect);
      addSep();

      const btnBold = add("bold", "Bold (Ctrl/Cmd+B)", () => toggleMark(schema.marks.strong));
      const btnItalic = add("italic", "Italic (Ctrl/Cmd+I)", () => toggleMark(schema.marks.em));
      const btnUnderline = add("underline", "Underline (Ctrl/Cmd+U)", () => toggleMark(schema.marks.inline_tag, { tag: "u" }));
      const btnStrike = add("strike", "Strikethrough (Ctrl/Cmd+Shift+X)", () => toggleMark(schema.marks.inline_tag, { tag: "s" }));
      const btnCode = add("code", "Inline code (Ctrl/Cmd+E)", () => toggleMark(schema.marks.code));
      add("clear", "Clear formatting", () => clearFormattingCmd);
      addSep();

      const btnBullet = add("bulletList", "Bullet list (Ctrl/Cmd+Shift+8)", () => toggleListRich(schema.nodes.bullet_list));
      const btnOrdered = add("orderedList", "Numbered list (Ctrl/Cmd+Shift+7)", () => toggleListRich(schema.nodes.ordered_list));
      const btnQuote = add("quote", "Blockquote", () => (inNodeType(view.state, schema.nodes.blockquote) ? lift : wrapIn(schema.nodes.blockquote)));
      add("hr", "Horizontal rule", () => (s, d) => {
        if (d) d(s.tr.replaceSelectionWith(schema.nodes.horizontal_rule.create()).scrollIntoView());
        return true;
      });
      addSep();

      const btnLink = document.createElement("button");
      btnLink.type = "button";
      btnLink.className = "pm-btn";
      btnLink.innerHTML = ICONS.link;
      btnLink.title = "Insert or edit link (Ctrl/Cmd+K)";
      btnLink.setAttribute("aria-label", "Insert or edit link");
      btnLink.addEventListener("click", () => promptLink(view));
      ui.toolbar.appendChild(btnLink);
      register(btnLink);

      const btnImg = document.createElement("button");
      btnImg.type = "button";
      btnImg.className = "pm-btn";
      btnImg.innerHTML = ICONS.image;
      btnImg.title = "Insert or upload image";
      btnImg.setAttribute("aria-label", "Insert image");
      btnImg.addEventListener("click", () => promptImage(view));
      ui.toolbar.appendChild(btnImg);
      register(btnImg);

      const tableSelect = document.createElement("select");
      tableSelect.className = "pm-btn";
      tableSelect.title = "Table actions";
      tableSelect.setAttribute("aria-label", "Table actions");
      const tableOptions = [
        ["", "Table…", false],
        ["insert", "Insert 3×3 table", false],
        ["add-row", "Add row below", true],
        ["delete-row", "Delete row", true],
        ["add-col", "Add column right", true],
        ["delete-col", "Delete column", true],
        ["header-row", "Toggle header row", true],
        ["header-col", "Toggle header col", true],
        ["merge", "Merge cells", true],
        ["split", "Split cell", true],
        ["delete", "Delete table", true],
      ];
      tableOptions.forEach(([val, lbl, requiresTable]) => {
        const o = document.createElement("option");
        o.value = val;
        o.textContent = lbl;
        o.dataset.requiresTable = requiresTable ? "1" : "0";
        tableSelect.appendChild(o);
      });
      tableSelect.addEventListener("change", () => {
        const actions = {
          insert: insertTableCmd({ rows: 3, cols: 3 }),
          "add-row": addRowAfter, "delete-row": deleteRow,
          "add-col": addColumnAfter, "delete-col": deleteColumn,
          "header-row": toggleHeaderRow, "header-col": toggleHeaderColumn,
          merge: mergeCells, split: splitCell, delete: deleteTable,
        };
        const cmd = actions[tableSelect.value];
        if (cmd) { cmd(view.state, view.dispatch, view); view.focus(); updateToolbar(); }
        tableSelect.value = "";
      });
      ui.toolbar.appendChild(tableSelect);
      register(tableSelect);

      addSep();
      add("parent", "Select parent block (Ctrl/Cmd+Alt+↑)", () => selectParentBlock);
      add("duplicate", "Duplicate block (Ctrl/Cmd+D)", () => duplicateBlock);
      add("moveUp", "Move block up (Alt+Shift+↑)", () => moveBlock(-1));
      add("moveDown", "Move block down (Alt+Shift+↓)", () => moveBlock(1));
      addSep();

      const sourceBtn = document.createElement("button");
      sourceBtn.type = "button";
      sourceBtn.className = "pm-btn";
      sourceBtn.innerHTML = ICONS.source;
      sourceBtn.title = "Toggle HTML source mode";
      sourceBtn.setAttribute("aria-label", "Toggle HTML source");
      sourceBtn.addEventListener("click", () => setSourceMode(!sourceMode));
      ui.toolbar.appendChild(sourceBtn);
      register(sourceBtn, true);

      embedsLoaded.then(() => {
        const insertable = embedCatalog.filter((e) => e.insertable && e.type);
        if (!insertable.length) return;
        addSep();
        const insertSelect = document.createElement("select");
        insertSelect.className = "pm-btn pm-insert";
        insertSelect.setAttribute("aria-label", "Insert plugin embed");
        const first = document.createElement("option");
        first.value = "";
        first.textContent = "Embed…";
        insertSelect.appendChild(first);
        insertable.forEach((entry) => {
          const o = document.createElement("option");
          o.value = entry.type;
          o.textContent = `Insert ${entry.label || entry.type}`;
          insertSelect.appendChild(o);
        });
        insertSelect.addEventListener("change", () => {
          const def = embedDefinition(insertSelect.value);
          insertSelect.value = "";
          if (def) promptEmbed(view, def);
        });
        insertSelect.disabled = sourceMode;
        ui.toolbar.appendChild(insertSelect);
        register(insertSelect);
      });

      function updateToolbar() {
        controls.forEach(({ control, allowWhenSource }) => {
          control.disabled = sourceMode && !allowWhenSource;
        });
        if (sourceMode) {
          sourceBtn.setAttribute("aria-pressed", "true");
          return;
        }
        sourceBtn.setAttribute("aria-pressed", "false");
        btnBold.setAttribute("aria-pressed", markActive(view.state, schema.marks.strong) ? "true" : "false");
        btnItalic.setAttribute("aria-pressed", markActive(view.state, schema.marks.em) ? "true" : "false");
        btnUnderline.setAttribute("aria-pressed", activeMarkAttrs(view.state, schema.marks.inline_tag)?.tag === "u" ? "true" : "false");
        btnStrike.setAttribute("aria-pressed", activeMarkAttrs(view.state, schema.marks.inline_tag)?.tag === "s" ? "true" : "false");
        btnCode.setAttribute("aria-pressed", markActive(view.state, schema.marks.code) ? "true" : "false");
        btnLink.setAttribute("aria-pressed", markActive(view.state, schema.marks.link) ? "true" : "false");

        const listAnc = nearestListAncestor(view.state.selection.$from);
        btnBullet.setAttribute("aria-pressed", listAnc?.node.type === schema.nodes.bullet_list ? "true" : "false");
        btnOrdered.setAttribute("aria-pressed", listAnc?.node.type === schema.nodes.ordered_list ? "true" : "false");
        btnQuote.setAttribute("aria-pressed", inNodeType(view.state, schema.nodes.blockquote) ? "true" : "false");

        const insideTable = isInTable(view.state);
        Array.from(tableSelect.options).forEach((opt) => {
          if (opt.dataset.requiresTable === "1") opt.disabled = !insideTable;
        });

        let styleVal = "paragraph";
        for (let lvl = 1; lvl <= 6; lvl++) {
          if (nodeActive(view.state, schema.nodes.heading, { level: lvl })) {
            styleVal = `h${lvl}`;
            break;
          }
        }
        headingSelect.value = styleVal;
      }

      return updateToolbar;
    }

    view = new EditorView(inPlace ? { mount: el } : ui.editorHost, {
      attributes: inPlace ? { class: "wysite-inplace-editing" } : {},
      state,
      nodeViews: {
        raw_block: (node) => rawNodeView(node),
        raw_inline: (node) => rawNodeView(node),
        embed: (node, nv, getPos) => embedNodeView(node, nv, getPos),
      },
      dispatchTransaction(tr) {
        const newState = view.state.apply(tr);
        view.updateState(newState);
        instance?.updateToolbar?.();
      },
    });

    instance = {
      target: el,
      root: ui.root,
      view,
      updateToolbar: null,
      embedsReady: embedsLoaded,
      isDirty,

      selectEmbedElement(element) {
        let found = null;
        view.state.doc.descendants((node, pos) => {
          if (found !== null) return false;
          if (node.type === schema.nodes.embed) {
            const dom = view.nodeDOM(pos);
            if (dom && (dom === element || dom.contains(element))) found = pos;
            return false;
          }
          return true;
        });
        if (found === null) return false;
        view.dispatch(view.state.tr.setSelection(NodeSelection.create(view.state.doc, found)).scrollIntoView());
        view.focus();
        return true;
      },

      async save() {
        if (saving) return false;
        let html;
        if (sourceMode) {
          html = ui.sourceEditor.value;
        } else if (view.state.doc.eq(initialDoc)) {
          html = parsed.html ?? initialSourceHTML;
        } else {
          const result = serializeDocument(schema, view.state.doc, parsed.segments);
          const lost = schemaLoss(schema, result.rewritten);
          if (lost.length) {
            const list = lost.map(({ tag, count }) => `<${tag}> ×${count}`).join(", ");
            const ok = await askConfirm(
              `Saving would drop unsupported markup in edited blocks: ${list}. Switch to HTML source (</>) to preserve it, or save anyway.`,
              "Save anyway",
              true
            );
            if (!ok) return false;
          }
          html = result.html;
        }

        // CRITICAL FIX: Never destroy/unmount editor BEFORE opts.onSave resolves!
        // If save fails (409 conflict, network timeout), editor stays open with user's edits intact!
        saving = true;
        ui.saveBtn.disabled = true;
        ui.saveBtn.textContent = "Saving…";
        clearPopovers();

        try {
          await opts.onSave?.({ html, target: el });
        } catch (err) {
          saving = false;
          ui.saveBtn.disabled = false;
          ui.saveBtn.textContent = "Save";
          showErrorBanner(err?.message || "Save failed. Your changes are still here — please try again.");
          return false;
        }

        saving = false;
        if (inPlace) {
          restoreElement(html);
        } else {
          el.innerHTML = html;
        }
        instance.destroy();
        el.style.display = "";
        return true;
      },

      async cancel({ confirmIfDirty = false } = {}) {
        if (saving) return false;
        if (confirmIfDirty && isDirty()) {
          const ok = await askConfirm("Discard your unsaved changes to this section?", "Discard changes", true);
          if (!ok) return false;
        }
        if (inPlace) restoreElement(originalHTML);
        else el.innerHTML = originalHTML;
        sourceMode = false;
        await opts.onCancel?.({ target: el });
        instance.destroy();
        el.style.display = "";
        return true;
      },

      destroy() {
        destroyed = true;
        window.removeEventListener("beforeunload", beforeUnload);
        ui.root.removeEventListener("keydown", shortcutKeys, true);
        if (inPlace) el.removeEventListener("keydown", shortcutKeys, true);
        try { view.destroy(); } catch {}
        ui.root.remove();
        delete el.__pmDropInMounted;
      },
    };

    function beforeUnload(event) {
      if (isDirty()) {
        event.preventDefault();
        event.returnValue = "";
      }
    }

    function shortcutKeys(event) {
      if (event.target instanceof Element && event.target.closest(".pm-popover")) return;
      if ((event.metaKey || event.ctrlKey) && !event.altKey && event.key.toLowerCase() === "s") {
        event.preventDefault();
        instance.save();
      } else if (event.key === "Escape" && !event.defaultPrevented) {
        event.preventDefault();
        instance.cancel({ confirmIfDirty: true });
      }
    }

    window.addEventListener("beforeunload", beforeUnload);
    ui.root.addEventListener("keydown", shortcutKeys, true);
    // CRITICAL FIX: in inPlace mode, view.dom IS `el` (a sibling of ui.root), so attach shortcutKeys to `el` too!
    if (inPlace) el.addEventListener("keydown", shortcutKeys, true);

    instance.updateToolbar = buildToolbar();
    // A toolbar button must not take the focus, and the text selection with it, from the editor.
    ui.toolbar.addEventListener("mousedown", (event) => {
      if (!sourceMode && event.target instanceof Element && event.target.closest("button")) event.preventDefault();
    });
    instance.updateToolbar();
    el.__pmDropInMounted = instance;
    return instance;
  },
};
