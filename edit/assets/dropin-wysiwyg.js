// dropin-wysiwyg.js
import * as pm from "./pm-bundle.js";
import { buildSchema, createDocument, serializeDocument, schemaLoss } from "./html-fidelity.js";
import { duplicateBlock, moveBlock, selectParentBlock } from "./block-commands.js";

function buildUI({ onSave, onCancel }) {
  const root = document.createElement("div");
  root.className = "pm-dropin";

  const toolbar = document.createElement("div");
  toolbar.className = "pm-toolbar";

  const editorHost = document.createElement("div");
  editorHost.className = "pm-editorHost";

  const sourceHost = document.createElement("div");
  sourceHost.className = "pm-sourceHost";

  const sourceEditor = document.createElement("textarea");
  sourceEditor.className = "pm-sourceEditor";
  sourceEditor.spellcheck = false;
  sourceHost.appendChild(sourceEditor);

  const footer = document.createElement("div");
  footer.className = "pm-footer";

  const btn = (label, title, onClick, className = "") => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = ["pm-btn", className].filter(Boolean).join(" ");
    b.textContent = label;
    b.title = title;
    b.addEventListener("click", onClick);
    return b;
  };

  footer.append(
    btn("Save", "Save HTML back into the page", onSave, "pm-btn--save"),
    btn("Cancel", "Discard changes", onCancel, "pm-btn--cancel")
  );

  root.append(toolbar, editorHost, sourceHost, footer);

  const style = document.createElement("style");
  style.textContent = `
    .pm-dropin { margin-top: 12px; border: 1px solid rgba(0,0,0,.15); border-radius: 12px; overflow: hidden; background: transparent; }
    /* Toolbar/footer get a defined light surface so controls stay legible over any
       theme; the editor body stays transparent so you still see the block's theme. */
    .pm-dropin .pm-toolbar { display:flex !important; flex-wrap:wrap !important; align-items:center !important; gap:6px !important; padding:10px !important; border-bottom: 1px solid rgba(0,0,0,.12); background: #f3f5f8 !important; }
    .pm-editorHost { padding: 12px; background: transparent; }
    .pm-dropin .pm-sourceHost { display:none; padding: 12px; border-top: 1px solid rgba(0,0,0,.08); background: #f3f5f8; }
    .pm-dropin .pm-sourceHost.is-active { display:block; }
    .pm-dropin .pm-sourceEditor { width: 100%; min-height: 320px; box-sizing: border-box; border: 1px solid rgba(0,0,0,.16); border-radius: 12px; padding: 12px; font: 13px/1.55 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; background: #ffffff; color: #111827; resize: vertical; }
    .pm-dropin .pm-footer { display:flex !important; justify-content:flex-end !important; gap:8px !important; padding:10px !important; border-top: 1px solid rgba(0,0,0,.12); background: #f3f5f8 !important; }

    /* Theme-proof controls: lock every property a page theme might override (color,
       font, sizing, text-indent, fill, visibility…) so the icons/labels are always
       readable regardless of the theme the edited block inherits. */
    .pm-dropin .pm-btn {
      box-sizing: border-box !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      gap: 5px !important;
      min-width: 34px !important;
      height: 34px !important;
      padding: 0 9px !important;
      margin: 0 !important;
      border: 1px solid rgba(0,0,0,.2) !important;
      border-radius: 8px !important;
      background: #ffffff !important;
      color: #1f2937 !important;
      -webkit-text-fill-color: #1f2937 !important;
      font: 600 13px/1 system-ui, -apple-system, "Segoe UI", sans-serif !important;
      letter-spacing: 0 !important;
      text-transform: none !important;
      text-indent: 0 !important;
      text-shadow: none !important;
      white-space: nowrap !important;
      opacity: 1 !important;
      visibility: visible !important;
      box-shadow: none !important;
      cursor: pointer !important;
      vertical-align: middle !important;
    }
    .pm-dropin .pm-btn:hover { background: #eef2f7 !important; }
    .pm-dropin .pm-btn svg { width: 18px !important; height: 18px !important; display: block !important; stroke: #1f2937 !important; fill: none !important; stroke-width: 2 !important; }
    .pm-dropin select.pm-btn option { color: #1f2937 !important; background: #ffffff !important; }
    .pm-dropin .pm-btn.pm-btn--save { background: #16a34a !important; border-color: #15803d !important; color: #ffffff !important; -webkit-text-fill-color: #ffffff !important; font-weight: 800 !important; padding: 0 14px !important; }
    .pm-dropin .pm-btn.pm-btn--save:hover { background: #15803d !important; }
    .pm-dropin .pm-btn.pm-btn--cancel { background: #ffffff !important; border-color: #dc2626 !important; color: #b91c1c !important; -webkit-text-fill-color: #b91c1c !important; font-weight: 800 !important; padding: 0 14px !important; }
    .pm-dropin .pm-btn.pm-btn--cancel:hover { background: #fef2f2 !important; }
    .pm-dropin .pm-btn:disabled { opacity: .5 !important; cursor: not-allowed !important; }
    .pm-dropin .pm-btn[aria-pressed="true"] { background: #dbeafe !important; border-color: #3b82f6 !important; color: #1e3a8a !important; -webkit-text-fill-color: #1e3a8a !important; }
    .pm-dropin .pm-btn[aria-pressed="true"] svg { stroke: #1e3a8a !important; }
    .pm-image-upload-placeholder { font-size: 12px; opacity: .85; }
    .pm-dropin .pm-link-dialog { display: grid; gap: 8px; padding: 10px; border-bottom: 1px solid rgba(0,0,0,.12); background: #f8fafc; color: #1f2937; font: 14px/1.4 system-ui, sans-serif; }
    .pm-dropin .pm-link-dialog input[type="text"] { box-sizing: border-box; width: 100%; padding: 8px 10px; border: 1px solid rgba(0,0,0,.2); border-radius: 8px; font: inherit; color: #111827; background: #fff; }
    .pm-dropin .pm-link-dialog__row { display: flex; gap: 8px; align-items: center; justify-content: flex-end; }
    .pm-dropin .pm-link-dialog__row label { margin-right: auto; color: #1f2937; }
    .pm-dropin .pm-raw { position: relative; outline: 1px dashed rgba(59,130,246,.55); outline-offset: 2px; }
    .pm-dropin .pm-raw--inline { display: inline-block; }
    .pm-dropin .pm-raw.is-selected { outline: 2px solid #3b82f6; }
    .pm-dropin .pm-raw__content { pointer-events: none; }
    .pm-dropin .pm-raw__label { position: absolute; top: -10px; left: 6px; padding: 1px 6px; border-radius: 6px; background: #1e3a8a; color: #fff; -webkit-text-fill-color: #fff; font: 600 10px/1.5 system-ui, sans-serif; letter-spacing: 0; text-transform: none; opacity: 0; transition: opacity .15s; pointer-events: none; white-space: nowrap; }
    .pm-dropin .pm-raw:hover .pm-raw__label, .pm-dropin .pm-raw.is-selected .pm-raw__label { opacity: 1; }
    /* ProseMirror requires the editable surface to use pre-wrap for correct
       caret/whitespace handling; scoped to the live editor only, so published
       output (which has no .ProseMirror element) keeps the surrounding CSS. */
    .ProseMirror { outline: none; background: transparent; white-space: pre-wrap; }
    .ProseMirror img { max-width: 100%; height: auto; }
    /* A lone paragraph inside a list item / table cell is unwrapped on save, so
       render it tight here too — the live editor then matches the published HTML. */
    .ProseMirror li > p:only-of-type,
    .ProseMirror td > p:only-of-type,
    .ProseMirror th > p:only-of-type { margin: 0; }

    /* --- Table styling override (match site/output look) --- */
    .pm-dropin .ProseMirror table {
      width: 100%;
      border-collapse: collapse;
      margin: 10px 0;
    }
    .pm-dropin .ProseMirror td,
    .pm-dropin .ProseMirror th {
      border: 1px solid var(--border, rgba(0,0,0,.18));
      padding: 8px;
      vertical-align: top;
    }
    .pm-dropin .ProseMirror th {
      background: rgba(255,255,255,0.06);
      text-align: left;
    }
    .pm-dropin .ProseMirror .tableWrapper {
      margin: 10px 0;
      overflow-x: auto;
    }
    .pm-dropin .ProseMirror .selectedCell:after {
      background: rgba(122,162,255,.18);
    }
    .pm-dropin .ProseMirror .column-resize-handle {
      background: rgba(122,162,255,.55);
    }
  `;
  root.appendChild(style);

  return { root, toolbar, editorHost, sourceHost, sourceEditor };
}

export const DropInWysiwyg = {
  async mount(target, opts = {}) {
    const el = typeof target === "string" ? document.querySelector(target) : target;
    if (!el) throw new Error("DropInWysiwyg.mount: target not found");
    if (el.__pmDropInMounted) return el.__pmDropInMounted;

    const { EditorState, Plugin, PluginKey, NodeSelection } = pm.state;
    const { EditorView, Decoration, DecorationSet } = pm.view;

    const { schema: basicSchema } = pm.basic;
    const {
      addListNodes,
      wrapInList,
      splitListItem,
      sinkListItem,
      liftListItem,
    } = pm.list;

    const {
      baseKeymap,
      toggleMark,
      setBlockType,
      exitCode,
      joinUp,
      joinDown,
      lift,
      joinBackward,
    } = pm.commands;

    const { history, undo, redo } = pm.history;
    const { keymap } = pm.keymap;
    const { inputRules, smartQuotes, ellipsis, emDash } = pm.inputrules;

    const {
      tableNodes,
      tableEditing,
      columnResizing,
      addRowAfter,
      deleteRow,
      addColumnAfter,
      deleteColumn,
      deleteTable,
      mergeCells,
      splitCell,
      toggleHeaderRow,
      toggleHeaderColumn,
      isInTable,
      goToNextCell,
    } = pm.tables;

    const { dropCursor } = pm.dropcursor;
    const { gapCursor } = pm.gapcursor;

    // ---------- Schema ----------
    // See html-fidelity.js: every attribute is preserved, unknown elements become
    // verbatim atoms, and untouched top-level blocks keep their original markup.
    const schema = buildSchema();
    const originalHTML = opts.restoreHTML ?? el.innerHTML;

    // Read-only view for verbatim atoms (iframes, video, forms, ...): the real
    // markup is shown so the block looks as it will be published.
    function rawNodeView(node) {
      const inline = node.type.name === "raw_inline";
      const dom = document.createElement(inline ? "span" : "div");
      dom.className = "pm-raw" + (inline ? " pm-raw--inline" : "");
      dom.contentEditable = "false";
      dom.title = "Embedded content — edit it in HTML mode (the </> button). It is saved exactly as-is.";
      const content = document.createElement(inline ? "span" : "div");
      content.className = "pm-raw__content";
      content.innerHTML = node.attrs.html;
      const label = document.createElement("span");
      label.className = "pm-raw__label";
      label.textContent = "Embedded content — edit in HTML mode";
      dom.append(content, label);
      return {
        dom,
        ignoreMutation: () => true,
        stopEvent: () => false,
        selectNode: () => dom.classList.add("is-selected"),
        deselectNode: () => dom.classList.remove("is-selected"),
      };
    }

    // ---------- Plugin embeds (PLG-2) ----------
    // opts.embeds() resolves to the ?action=embeds-list items:
    // [{ type, label, insertable, editPage, items: [{ id, label }] }].
    let embedCatalog = [];
    const embedViews = new Set();
    const embedsLoaded = Promise.resolve()
      .then(() => (opts.embeds ? opts.embeds() : []))
      .then((list) => {
        embedCatalog = Array.isArray(list) ? list : [];
      }, () => {
        embedCatalog = [];
      })
      .then(() => embedViews.forEach((refresh) => refresh()));

    const embedDefinition = (type) => embedCatalog.find((entry) => entry.type === type) || null;

    /** Type, id and emptiness of an embed's verbatim markup. */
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

    /** The placeholder an inserted embed is saved as; the server renders its inside. */
    function embedMarkup(type, id) {
      const div = document.createElement("div");
      div.className = "wysite-embed";
      div.setAttribute("data-wysite-embed", type);
      div.setAttribute("data-embed-id", id);
      return div.outerHTML;
    }

    // The island shows its own rendered markup; clicking it selects it whole.
    function embedNodeView(initialNode, view, getPos) {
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
      edit.textContent = "Edit";
      const remove = document.createElement("button");
      remove.type = "button";
      remove.className = "pm-embed__action";
      remove.textContent = "Remove";
      const editSep = document.createTextNode(" · ");
      bar.append(label, editSep, edit, document.createTextNode(" · "), remove);
      dom.append(bar, content, placeholder);

      remove.addEventListener("click", (event) => {
        event.preventDefault();
        const pos = getPos();
        if (typeof pos !== "number") return;
        const current = view.state.doc.nodeAt(pos);
        if (!current || current.type !== schema.nodes.embed) return;
        view.dispatch(view.state.tr.delete(pos, pos + current.nodeSize).scrollIntoView());
        view.focus();
      });

      function render() {
        const info = embedInfo(node.attrs.html);
        const definition = embedDefinition(info.type);
        const name = definition?.label || info.type || "Embed";
        const item = definition?.items?.find((entry) => entry.id === info.id);
        label.textContent = name;
        dom.title = `${name} (${info.id || "no id"}): shown as the plugin renders it. Use Edit to change it.`;
        if (definition?.editPage) {
          const url = new URL(definition.editPage, document.baseURI);
          if (info.id) url.searchParams.set("id", info.id);
          edit.href = url.toString();
          edit.hidden = false;
          editSep.textContent = " · ";
        } else {
          edit.removeAttribute("href");
          edit.hidden = true;
          editSep.textContent = "";
        }
        content.innerHTML = node.attrs.html;
        placeholder.hidden = !info.empty;
        placeholder.textContent = `${name}${item ? `: ${item.label}` : info.id ? `: ${info.id}` : ""}. It appears here once you save.`;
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
        // The bar's links and buttons work normally; the rest selects the node.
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

    // Chooser for which item (which gallery, ...) of an embed type to insert.
    function promptEmbed(view, definition) {
      ui.root.querySelector(".pm-embed-dialog")?.remove();
      const dialog = document.createElement("div");
      dialog.className = "pm-link-dialog pm-embed-dialog";
      const heading = document.createElement("div");
      const items = Array.isArray(definition.items) ? definition.items : [];
      const row = document.createElement("div");
      row.className = "pm-link-dialog__row";
      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "pm-btn";
      cancel.textContent = "Cancel";
      const close = () => {
        dialog.remove();
        view.focus();
      };
      cancel.addEventListener("click", close);

      let select = null;
      if (items.length) {
        heading.textContent = `Insert ${definition.label}: choose which one`;
        select = document.createElement("select");
        select.setAttribute("aria-label", `Which ${definition.label}`);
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
          dialog.remove();
          if (id) insertEmbed(view, definition.type, id);
        };
        ok.addEventListener("click", apply);
        select.addEventListener("keydown", (event) => {
          if (event.key === "Enter") {
            event.preventDefault();
            apply();
          } else if (event.key === "Escape") {
            event.preventDefault();
            event.stopPropagation();
            close();
          }
        });
        row.append(ok, cancel);
        dialog.append(heading, select, row);
      } else {
        heading.textContent = `There is no ${definition.label} to insert yet.`;
        if (definition.editPage) {
          const create = document.createElement("a");
          create.href = definition.editPage;
          create.textContent = `Create one in ${definition.label}`;
          row.append(create);
        }
        row.append(cancel);
        dialog.append(heading, row);
      }
      ui.toolbar.insertAdjacentElement("afterend", dialog);
      (select || cancel).focus();
    }

    // ---------- Image placeholder plugin ----------
    const placeholderKey = new PluginKey("imageUploadPlaceholder");

    function placeholderPlugin() {
      return new Plugin({
        key: placeholderKey,
        state: {
          init() {
            return DecorationSet.empty;
          },
          apply(tr, set) {
            set = set.map(tr.mapping, tr.doc);
            const meta = tr.getMeta(this);

            if (meta?.add) {
              const { id, pos, previewUrl } = meta.add;
              const dom = document.createElement("span");
              dom.className = "pm-image-upload-placeholder";
              dom.textContent = "Uploading…";

              if (previewUrl) {
                const img = document.createElement("img");
                img.src = previewUrl;
                img.alt = "upload preview";
                img.style.maxWidth = "100%";
                img.style.display = "block";
                img.style.marginTop = "6px";
                img.style.borderRadius = "10px";
                dom.appendChild(img);
              }

              const deco = Decoration.widget(pos, dom, { id });
              set = set.add(tr.doc, [deco]);
            } else if (meta?.remove) {
              const { id } = meta.remove;
              set = set.remove(set.find(null, null, (spec) => spec.id === id));
            }
            return set;
          },
        },
        props: {
          decorations(state) {
            return this.getState(state);
          },
        },
      });
    }

    function findPlaceholder(state, id) {
      const decos = placeholderKey.getState(state);
      const found = decos.find(null, null, (spec) => spec.id === id);
      return found.length ? found[0].from : null;
    }

    const uploadImage =
      opts.uploadImage ||
      (async (file) => URL.createObjectURL(file)); // demo default

    async function startImageUpload({ view, file }) {
      const previewUrl = URL.createObjectURL(file);
      const id = Math.floor(Math.random() * 0xffffffff).toString(16);

      let tr = view.state.tr;
      if (!tr.selection.empty) tr = tr.deleteSelection();
      const pos = tr.selection.from;

      tr = tr.setMeta(placeholderKey, { add: { id, pos, previewUrl } });
      view.dispatch(tr);

      try {
        const url = await uploadImage(file);
        const insertPos = findPlaceholder(view.state, id);
        if (insertPos == null) return;

        const imageNode = schema.nodes.image.create({ src: url, alt: file.name });
        const tr2 = view.state.tr
          .replaceWith(insertPos, insertPos, imageNode)
          .setMeta(placeholderKey, { remove: { id } })
          .scrollIntoView();

        view.dispatch(tr2);
      } catch (error) {
        view.dispatch(view.state.tr.setMeta(placeholderKey, { remove: { id } }));
        opts.onError?.(error?.message || "Image upload failed.");
      } finally {
        URL.revokeObjectURL(previewUrl);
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
            for (const f of files) startImageUpload({ view, file: f });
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

    function nodeActive(state, nodeType, attrs = {}) {
      const { $from, to, node } = state.selection;
      if (node) return node.hasMarkup(nodeType, attrs);
      return to <= $from.end() && $from.parent.hasMarkup(nodeType, attrs);
    }

    // Link dialog with a searchable list of the site's pages (NAV-1). Falls back
    // to typing any URL. opts.linkSuggestions() resolves to [{ title, url }].
    let linkSuggestionsPromise = null;
    function promptLink(view) {
      const link = schema.marks.link;
      if (markActive(view.state, link)) {
        toggleMark(link)(view.state, view.dispatch);
        view.focus();
        return;
      }

      const { from, to } = view.state.selection;
      const dialog = document.createElement("div");
      dialog.className = "pm-link-dialog";
      const listId = `pm-link-pages-${Math.random().toString(36).slice(2, 8)}`;
      const input = document.createElement("input");
      input.type = "text";
      input.placeholder = "Start typing a page title, or paste a URL";
      input.setAttribute("list", listId);
      input.setAttribute("aria-label", "Link address");
      const datalist = document.createElement("datalist");
      datalist.id = listId;
      const newTab = document.createElement("label");
      const newTabBox = document.createElement("input");
      newTabBox.type = "checkbox";
      newTab.append(newTabBox, document.createTextNode(" Open in a new tab"));
      const ok = document.createElement("button");
      ok.type = "button";
      ok.className = "pm-btn pm-btn--save";
      ok.textContent = "Add link";
      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "pm-btn";
      cancel.textContent = "Cancel";
      const row = document.createElement("div");
      row.className = "pm-link-dialog__row";
      row.append(newTab, ok, cancel);
      dialog.append(input, datalist, row);
      ui.toolbar.insertAdjacentElement("afterend", dialog);
      input.focus();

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

      const close = () => {
        dialog.remove();
        view.focus();
      };
      const apply = () => {
        const typed = input.value.trim();
        const href = titleToUrl.get(typed) ?? typed;
        if (href) {
          const attrs = { href };
          if (newTabBox.checked) {
            attrs.htmlAttrs = { target: "_blank", rel: "noopener" };
          }
          const tr = view.state.tr;
          if (from === to) {
            // No selection: insert the page title (or URL) as the link text.
            const text = titleToUrl.has(typed) ? typed : href;
            tr.insertText(text, from).addMark(from, from + text.length, link.create(attrs));
          } else {
            tr.addMark(from, to, link.create(attrs));
          }
          view.dispatch(tr);
        }
        close();
      };
      ok.addEventListener("click", apply);
      cancel.addEventListener("click", close);
      input.addEventListener("keydown", (event) => {
        if (event.key === "Enter") {
          event.preventDefault();
          apply();
        } else if (event.key === "Escape") {
          event.preventDefault();
          event.stopPropagation();
          close();
        }
      });
    }

    function insertTableCmd({ rows = 3, cols = 3 } = {}) {
      return (state, dispatch) => {
        const tableType = schema.nodes.table;
        const rowType = schema.nodes.table_row;
        const cellType = schema.nodes.table_cell;
        if (!tableType || !rowType || !cellType) return false;

        const rowNodes = [];
        for (let r = 0; r < rows; r++) {
          const cells = [];
          for (let c = 0; c < cols; c++) {
            const cell = cellType.createAndFill();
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

    function inListItem(state) {
      const { $from } = state.selection;
      const li = schema.nodes.list_item;
      for (let d = $from.depth; d > 0; d--) {
        if ($from.node(d).type === li) return true;
      }
      return false;
    }

    function atStartOfTextblock(state) {
      const sel = state.selection;
      if (!sel.empty) return false;
      const { $from } = sel;
      return $from.parent.isTextblock && $from.parentOffset === 0;
    }

    function emptyTextblockAtCursor(state) {
      const sel = state.selection;
      if (!sel.empty) return false;
      const { $from } = sel;
      const p = $from.parent;
      return p.isTextblock && p.content.size === 0;
    }

    // Find nearest ancestor list node (bullet_list or ordered_list)
    function nearestListAncestor($from) {
      const bullet = schema.nodes.bullet_list;
      const ordered = schema.nodes.ordered_list;
      for (let d = $from.depth; d > 0; d--) {
        const node = $from.node(d);
        if (node.type === bullet || node.type === ordered) {
          return { depth: d, node };
        }
      }
      return null;
    }

    // Convert nearest list type in place (bullet <-> ordered), preserving items/nesting
    function setNearestListType(listType) {
      return (state, dispatch) => {
        const { $from } = state.selection;
        const found = nearestListAncestor($from);
        if (!found) return false;
        if (found.node.type === listType) return false;

        if (dispatch) {
          const pos = $from.before(found.depth);
          const tr = state.tr.setNodeMarkup(pos, listType, found.node.attrs, found.node.marks);
          dispatch(tr.scrollIntoView());
        }
        return true;
      };
    }

    // TipTap-ish toggle:
    // - if inside same list type => lift out
    // - if inside other list type => convert that list type
    // - else => wrap selection in list
    function toggleListRich(listType) {
      const li = schema.nodes.list_item;
      const bullet = schema.nodes.bullet_list;
      const ordered = schema.nodes.ordered_list;

      return (state, dispatch, view) => {
        const { $from } = state.selection;
        const found = nearestListAncestor($from);

        if (found) {
          if (found.node.type === listType) {
            return liftListItem(li)(state, dispatch, view);
          }
          if (found.node.type === bullet || found.node.type === ordered) {
            return setNearestListType(listType)(state, dispatch, view);
          }
        }

        return wrapInList(listType)(state, dispatch, view);
      };
    }

    function richListKeymapPlugin() {
      const li = schema.nodes.list_item;

      const splitLI = splitListItem(li);
      const sinkLI = sinkListItem(li);
      const liftLI = liftListItem(li);

      return keymap({
        // Enter in list => new list item
        Enter: (state, dispatch, view) => {
          if (isInTable(state)) return false;
          if (!inListItem(state)) return false;
          return splitLI(state, dispatch, view);
        },

        // Tab/Shift-Tab:
        // - table: next/prev cell
        // - list: indent/outdent
        Tab: (state, dispatch, view) => {
          if (isInTable(state)) return goToNextCell(1)(state, dispatch, view);
          if (!inListItem(state)) return false;
          return sinkLI(state, dispatch, view);
        },
        "Shift-Tab": (state, dispatch, view) => {
          if (isInTable(state)) return goToNextCell(-1)(state, dispatch, view);
          if (!inListItem(state)) return false;
          return liftLI(state, dispatch, view);
        },

        // Mod-[ and Mod-] for list indent/outdent
        "Mod-]": (state, dispatch, view) => {
          if (isInTable(state)) return false;
          if (!inListItem(state)) return false;
          return sinkLI(state, dispatch, view);
        },
        "Mod-[": (state, dispatch, view) => {
          if (isInTable(state)) return false;
          if (!inListItem(state)) return false;
          return liftLI(state, dispatch, view);
        },

        // Backspace behavior:
        // - empty list item => lift out (TipTap-like)
        // - at start of list item => join with previous item if possible
        Backspace: (state, dispatch, view) => {
          if (isInTable(state)) return false;
          if (!inListItem(state)) return false;

          if (emptyTextblockAtCursor(state)) {
            return liftLI(state, dispatch, view);
          }

          if (atStartOfTextblock(state)) {
            // Prefer joining with previous item; if not possible, try lift.
            if (joinBackward(state, dispatch, view)) return true;
            return liftLI(state, dispatch, view);
          }

          return false;
        },

        // Useful list toggles
        "Mod-Shift-8": toggleListRich(schema.nodes.bullet_list),
        "Mod-Shift-7": toggleListRich(schema.nodes.ordered_list),
      });
    }

    // ---------- Mount ----------
    let instance;
    const ui = buildUI({
      onSave: async () => instance.save(),
      onCancel: async () => instance.cancel({ confirmIfDirty: true }),
    });

    if (opts.rootClassName) {
      ui.root.classList.add(opts.rootClassName);
    }

    if (opts.rootStyle && typeof opts.rootStyle === "object") {
      Object.entries(opts.rootStyle).forEach(([key, value]) => {
        if (value !== null && value !== undefined && value !== "") {
          ui.root.style.setProperty(key, value);
        }
      });
    }

    const mountAfterTarget = opts.mountAfterTarget || el;

    // EDT-E: in place, ProseMirror edits the element itself, so every site CSS
    // rule (the card's background, `.grid > .card h3`, ...) keeps applying while
    // typing; the toolbar becomes a sticky bar above it.
    const inPlace = Boolean(opts.inPlace);
    const savedAttrs = inPlace ? Array.from(el.attributes, (attr) => [attr.name, attr.value]) : null;
    if (inPlace) {
      ui.root.classList.add("pm-dropin--inplace");
      ui.editorHost.style.display = "none";
      el.insertAdjacentElement("beforebegin", ui.root);
    } else {
      el.style.display = "none";
      mountAfterTarget.insertAdjacentElement("afterend", ui.root);
    }

    // Put the element back exactly as it was (attributes PM added removed).
    function restoreElement(html) {
      try {
        view.destroy();
      } catch {}
      if (inPlace) {
        for (const attr of Array.from(el.attributes)) el.removeAttribute(attr.name);
        for (const [name, value] of savedAttrs) el.setAttribute(name, value);
      }
      el.innerHTML = html;
    }

    const plugins = [
      history(),
      inputRules({ rules: smartQuotes.concat(ellipsis, emDash) }),

      richListKeymapPlugin(),

      keymap({
        // EDT-B: whole-block operations (a card, a column, a paragraph).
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
      imagePasteDropPlugin(),
    ];

    // The exact markup we started from, and the parsed document it produced.
    // If the user never changes the document, we save this back verbatim; if they
    // do, every top-level block they didn't touch is still written from its
    // original markup (serializeDocument), so only edited blocks are regenerated.
    const initialSourceHTML = opts.initialHTML ?? originalHTML;
    let parsed = createDocument(schema, initialSourceHTML);
    let initialDoc = parsed.doc;

    const state = EditorState.create({
      schema,
      doc: parsed.doc,
      plugins,
    });

    let view;
    let sourceMode = false;
    let sourceDirty = false;

    function currentHTML() {
      if (sourceMode) {
        return ui.sourceEditor.value;
      }
      if (view.state.doc.eq(initialDoc)) {
        return parsed.html ?? initialSourceHTML;
      }
      return serializeDocument(schema, view.state.doc, parsed.segments).html;
    }

    function isDirty() {
      return sourceDirty || !view.state.doc.eq(initialDoc) || (parsed.html !== undefined && parsed.html !== initialSourceHTML);
    }

    function setSourceMode(nextMode) {
      if (nextMode) {
        ui.sourceEditor.value = currentHTML();
      } else {
        // Re-parse the edited source; it becomes the new "original" so blocks the
        // user didn't touch in rich mode stay exactly as typed in HTML mode.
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
      if (inPlace) {
        el.style.display = sourceMode ? "none" : "";
      } else {
        ui.editorHost.style.display = sourceMode ? "none" : "";
      }
      (sourceMode ? ui.sourceEditor : view).focus();
      instance?.updateToolbar?.();
    }

    function buildToolbar() {
      const controls = [];

      // Inline SVG icons so labels never disappear into a theme's typography/colour.
      const svg = (paths) =>
        `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;
      const ICONS = {
        bold: svg('<path d="M14 12a4 4 0 0 0 0-8H6v8"/><path d="M15 20a4 4 0 0 0 0-8H6v8Z"/>'),
        italic: svg('<line x1="19" y1="4" x2="10" y2="4"/><line x1="14" y1="20" x2="5" y2="20"/><line x1="15" y1="4" x2="9" y2="20"/>'),
        code: svg('<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>'),
        bulletList: svg('<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>'),
        orderedList: svg('<line x1="10" y1="6" x2="21" y2="6"/><line x1="10" y1="12" x2="21" y2="12"/><line x1="10" y1="18" x2="21" y2="18"/><path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/>'),
        link: svg('<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>'),
        image: svg('<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/>'),
        source: svg('<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/><line x1="13" y1="4" x2="11" y2="20"/>'),
        duplicate: svg('<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>'),
        moveUp: svg('<polyline points="18 15 12 9 6 15"/>'),
        moveDown: svg('<polyline points="6 9 12 15 18 9"/>'),
        parent: svg('<rect x="3" y="3" width="18" height="18" rx="2"/><rect x="7" y="7" width="10" height="10" rx="1"/>'),
      };

      const registerControl = (control, allowWhenSource = false) => {
        controls.push({ control, allowWhenSource });
        return control;
      };

      const addSep = () => {
        const s = document.createElement("span");
        s.style.width = "10px";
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
          const cmd = commandFactory();
          cmd(view.state, view.dispatch, view);
          view.focus();
          updateToolbar();
        });
        ui.toolbar.appendChild(b);
        return registerControl(b);
      };

      const btnBold = add("bold", "Bold", () => toggleMark(schema.marks.strong));
      const btnItalic = add("italic", "Italic", () => toggleMark(schema.marks.em));
      const btnCode = add("code", "Inline code", () => toggleMark(schema.marks.code));
      addSep();

      const headingSelect = document.createElement("select");
      headingSelect.className = "pm-btn";
      headingSelect.title = "Text style";
      [
        ["", "Style..."],
        ["paragraph", "Paragraph"],
        ["h1", "Heading 1"],
        ["h2", "Heading 2"],
        ["h3", "Heading 3"],
        ["h4", "Heading 4"],
        ["h5", "Heading 5"],
        ["h6", "Heading 6"],
      ].forEach(([value, label]) => {
        const option = document.createElement("option");
        option.value = value;
        option.textContent = label;
        headingSelect.appendChild(option);
      });
      headingSelect.addEventListener("change", () => {
        const value = headingSelect.value;
        if (!value) {
          return;
        }
        if (value === "paragraph") {
          setBlockType(schema.nodes.paragraph)(view.state, view.dispatch, view);
        } else {
          setBlockType(schema.nodes.heading, { level: Number(value.slice(1)) })(view.state, view.dispatch, view);
        }
        view.focus();
        headingSelect.value = "";
        updateToolbar();
      });
      ui.toolbar.appendChild(headingSelect);
      registerControl(headingSelect);
      addSep();

      add("bulletList", "Bullet list", () => toggleListRich(schema.nodes.bullet_list));
      add("orderedList", "Numbered list", () => toggleListRich(schema.nodes.ordered_list));
      addSep();

      const btnLink = document.createElement("button");
      btnLink.type = "button";
      btnLink.className = "pm-btn";
      btnLink.innerHTML = ICONS.link;
      btnLink.title = "Add/remove link";
      btnLink.setAttribute("aria-label", "Add or remove link");
      btnLink.addEventListener("click", () => promptLink(view));
      ui.toolbar.appendChild(btnLink);
      registerControl(btnLink);

      addSep();

      const tableSelect = document.createElement("select");
      tableSelect.className = "pm-btn";
      tableSelect.title = "Table actions";
      [
        ["", "Table..."],
        ["insert", "Insert 3x3"],
        ["add-row", "Add Row"],
        ["delete-row", "Delete Row"],
        ["add-col", "Add Column"],
        ["delete-col", "Delete Column"],
        ["header-row", "Toggle Header Row"],
        ["header-col", "Toggle Header Column"],
        ["merge", "Merge Cells"],
        ["split", "Split Cell"],
        ["delete", "Delete Table"],
      ].forEach(([value, label]) => {
        const option = document.createElement("option");
        option.value = value;
        option.textContent = label;
        tableSelect.appendChild(option);
      });
      tableSelect.addEventListener("change", () => {
        const actions = {
          insert: insertTableCmd({ rows: 3, cols: 3 }),
          "add-row": addRowAfter,
          "delete-row": deleteRow,
          "add-col": addColumnAfter,
          "delete-col": deleteColumn,
          "header-row": toggleHeaderRow,
          "header-col": toggleHeaderColumn,
          merge: mergeCells,
          split: splitCell,
          delete: deleteTable,
        };
        const command = actions[tableSelect.value];
        if (command) {
          command(view.state, view.dispatch, view);
          view.focus();
          updateToolbar();
        }
        tableSelect.value = "";
      });
      ui.toolbar.appendChild(tableSelect);
      registerControl(tableSelect);

      addSep();

      const sourceBtn = document.createElement("button");
      sourceBtn.type = "button";
      sourceBtn.className = "pm-btn";
      sourceBtn.innerHTML = ICONS.source;
      sourceBtn.title = "Toggle raw HTML source editing";
      sourceBtn.setAttribute("aria-label", "Toggle HTML source");
      sourceBtn.addEventListener("click", () => {
        setSourceMode(!sourceMode);
      });
      ui.toolbar.appendChild(sourceBtn);
      registerControl(sourceBtn, true);

      addSep();

      const imgBtn = document.createElement("button");
      imgBtn.type = "button";
      imgBtn.className = "pm-btn";
      imgBtn.innerHTML = ICONS.image;
      imgBtn.title = "Upload/insert an image";
      imgBtn.setAttribute("aria-label", "Insert image");
      imgBtn.addEventListener("click", () => {
        const input = document.createElement("input");
        input.type = "file";
        input.accept = "image/*";
        input.onchange = () => {
          const file = input.files?.[0];
          if (file) startImageUpload({ view, file });
        };
        input.click();
      });
      ui.toolbar.appendChild(imgBtn);
      registerControl(imgBtn);

      addSep();
      add("parent", "Select the surrounding block (Ctrl/Cmd+Alt+↑)", () => selectParentBlock);
      add("duplicate", "Duplicate block (Ctrl/Cmd+D)", () => duplicateBlock);
      add("moveUp", "Move block up (Alt+Shift+↑)", () => moveBlock(-1));
      add("moveDown", "Move block down (Alt+Shift+↓)", () => moveBlock(1));

      // PLG-2: "Insert ▸ <plugin>" for every insertable embed, once the list is in.
      embedsLoaded.then(() => {
        const insertable = embedCatalog.filter((entry) => entry.insertable && entry.type);
        if (!insertable.length) return;
        addSep();
        const insertSelect = document.createElement("select");
        insertSelect.className = "pm-btn pm-insert";
        insertSelect.title = "Insert";
        insertSelect.setAttribute("aria-label", "Insert a plugin embed");
        const first = document.createElement("option");
        first.value = "";
        first.textContent = "Insert…";
        insertSelect.appendChild(first);
        insertable.forEach((entry) => {
          const option = document.createElement("option");
          option.value = entry.type;
          option.textContent = `Insert ▸ ${entry.label || entry.type}`;
          insertSelect.appendChild(option);
        });
        insertSelect.addEventListener("change", () => {
          const definition = embedDefinition(insertSelect.value);
          insertSelect.value = "";
          if (definition) promptEmbed(view, definition);
        });
        insertSelect.disabled = sourceMode;
        ui.toolbar.appendChild(insertSelect);
        registerControl(insertSelect);
      });

      function updateToolbar() {
        controls.forEach(({ control, allowWhenSource }) => {
          control.disabled = sourceMode && !allowWhenSource;
        });

        if (sourceMode) {
          sourceBtn.setAttribute("aria-pressed", "true");
          return;
        }

        btnBold.setAttribute("aria-pressed", markActive(view.state, schema.marks.strong) ? "true" : "false");
        btnItalic.setAttribute("aria-pressed", markActive(view.state, schema.marks.em) ? "true" : "false");
        btnCode.setAttribute("aria-pressed", markActive(view.state, schema.marks.code) ? "true" : "false");
        btnLink.setAttribute("aria-pressed", markActive(view.state, schema.marks.link) ? "true" : "false");
        sourceBtn.setAttribute("aria-pressed", "false");

      headingSelect.value = "";
      for (let level = 1; level <= 6; level += 1) {
        if (nodeActive(view.state, schema.nodes.heading, { level })) {
          headingSelect.value = `h${level}`;
          break;
        }
      }
      }

      return updateToolbar;
    }

    view = new EditorView(inPlace ? { mount: el } : ui.editorHost, {
      attributes: inPlace ? { class: "wysite-inplace-editing" } : {},
      state,
      nodeViews: {
        raw_block: (node) => rawNodeView(node),
        raw_inline: (node) => rawNodeView(node),
        embed: (node, nodeView, getPos) => embedNodeView(node, nodeView, getPos),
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
      // Resolves once opts.embeds() has answered and the Insert menu is built.
      embedsReady: embedsLoaded,

      isDirty,

      /** Select the embed island whose rendered markup contains `element`. */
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
        let html;
        if (sourceMode) {
          html = ui.sourceEditor.value;
        } else if (view.state.doc.eq(initialDoc)) {
          // Unedited: preserve the original markup exactly.
          html = parsed.html ?? initialSourceHTML;
        } else {
          const result = serializeDocument(schema, view.state.doc, parsed.segments);
          // Pre-save guard: if regenerating the edited blocks would drop elements
          // the rich editor can't represent, say so before anything is written.
          const lost = schemaLoss(schema, result.rewritten);
          if (lost.length) {
            const list = lost.map(({ tag, count }) => `<${tag}> ×${count}`).join(", ");
            const proceed = window.confirm(
              `Saving would remove markup the visual editor can't represent in the blocks you changed: ${list}.\n\n` +
              "Cancel, then use HTML mode (the </> button) to make this edit without losing it — or OK to save anyway."
            );
            if (!proceed) {
              return false;
            }
          }
          html = result.html;
        }
        if (inPlace) {
          restoreElement(html);
          // The toolbar sits just before the element, often inside the block
          // being saved (slot.innerHTML): take it out before the HTML is read.
          ui.root.remove();
          try {
            await opts.onSave?.({ html, target: el });
          } finally {
            instance.destroy();
          }
          el.style.display = "";
          return true;
        }
        el.innerHTML = html;
        await opts.onSave?.({ html, target: el });
        instance.destroy();
        el.style.display = "";
        return true;
      },

      async cancel({ confirmIfDirty = false } = {}) {
        if (confirmIfDirty && isDirty() && !window.confirm("Discard your unsaved changes to this section?")) {
          return false;
        }
        if (inPlace) {
          restoreElement(originalHTML);
        } else {
          el.innerHTML = originalHTML;
        }
        sourceMode = false;
        await opts.onCancel?.({ target: el });
        instance.destroy();
        el.style.display = "";
        return true;
      },

      destroy() {
        window.removeEventListener("beforeunload", beforeUnload);
        ui.root.removeEventListener("keydown", shortcutKeys, true);
        try {
          view.destroy();
        } catch {}
        ui.root.remove();
        delete el.__pmDropInMounted;
      },
    };

    // Unsaved-changes guard and shortcuts: Mod-S saves, Esc cancels (asking
    // first when there are unsaved changes). Captured on the editor root so they
    // work in both rich and HTML mode.
    function beforeUnload(event) {
      if (isDirty()) {
        event.preventDefault();
        event.returnValue = "";
      }
    }
    function shortcutKeys(event) {
      if (event.target instanceof Element && event.target.closest(".pm-link-dialog")) {
        return; // the link and embed dialogs handle their own Enter/Escape
      }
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

    instance.updateToolbar = buildToolbar();
    instance.updateToolbar();

    el.__pmDropInMounted = instance;
    return instance;
  },
};
