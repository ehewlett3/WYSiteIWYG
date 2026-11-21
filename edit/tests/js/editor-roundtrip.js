// Browser test for DATA-2: run with headless Chrome (see edit/tests/README.md).
import { buildSchema, createDocument, serializeNodes, serializeDocument, schemaLoss } from "../../assets/html-fidelity.js";
import { DropInWysiwyg } from "../../assets/dropin-wysiwyg.js";

const FIXTURES = {
  gutenberg: `<figure class="wp-block-image size-large"><img decoding="async" width="1024" height="683" src="assets/imported/x/photo.jpg" alt="A photo" class="wp-image-12" srcset="assets/a.jpg 1024w, assets/b.jpg 300w" sizes="(max-width: 1024px) 100vw, 1024px" loading="lazy"><figcaption class="wp-element-caption">Caption <em>here</em></figcaption></figure>`
    + `<figure class="wp-block-embed is-type-video"><div class="wp-block-embed__wrapper"><iframe title="Video" width="500" height="281" src="https://www.youtube.com/embed/abc?feature=oembed" frameborder="0" allow="accelerometer; autoplay" allowfullscreen=""></iframe></div></figure>`
    + `<figure class="wp-block-audio"><audio controls="" src="assets/imported/x/sermon.mp3"></audio></figure>`
    + `<dl class="terms"><dt>Term</dt><dd>Definition with <a href="https://ex.com/" target="_blank" rel="noopener">a link</a></dd></dl>`,
  inline: `<p class="lead" data-x="1">Some <b>bold</b>, <i>italic</i>, <strong>strong</strong>, H<sub>2</sub>O, x<sup>2</sup>, <u>under</u>, <s>struck</s>, <del>del</del> <ins>ins</ins>, <mark>mark</mark>, <small>small</small>, <abbr title="HyperText">HTML</abbr>, <span style="color: red">red</span>, <code>code()</code>, <kbd>Ctrl</kbd>.</p>`,
  containers: `<div class="wp-block-buttons"><div class="wp-block-button"><a class="wp-block-button__link" href="contact/">Contact us</a></div></div><section id="s1" aria-label="Intro"><h2 id="h">Heading</h2><p>Para</p></section><header class="x">Header text</header>`,
  lists: `<ul class="list"><li>One</li><li>Two<ul><li>Nested</li></ul></li></ul><ol start="3" type="a"><li value="3">Three</li></ol>`,
  table: `<table class="wp-table"><caption>Cap</caption><thead><tr><th scope="col">A</th><th>B</th></tr></thead><tbody><tr><td colspan="2">Wide</td></tr></tbody><tfoot><tr><td>F1</td><td>F2</td></tr></tfoot></table>`,
  raw: `<details><summary>More</summary><p>Hidden</p></details><form action="https://forms.ex.com/x" method="post"><input name="email" type="email"><button type="submit">Go</button></form><p>Text with <iframe src="https://player.vimeo.com/video/1"></iframe> inline embed.</p><my-widget data-id="7">custom</my-widget><picture><source srcset="a.webp" type="image/webp"><img src="a.jpg" alt=""></picture>`,
  code: `<pre class="wp-block-code"><code class="language-js">const a = 1;\n  indented();</code></pre><pre>plain pre</pre><hr class="sep"><blockquote class="q"><p>Quote</p><cite>Someone</cite></blockquote>`,
  bare: `Just text at the top level with <a href="x/">a link</a>.`,
  // PLG-2: plugin embeds are verbatim atoms wherever they sit.
  embed: `<p>Before</p><div class="wysite-embed" data-wysite-embed="hello" data-embed-id="world"><p class="hello-embed">Hello, world</p><img src="assets/uploads/hello.png" alt=""></div><p>After</p>`
    + `<div class="box">Text<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="g1"><figure><img src="a.jpg" alt=""><figcaption>A</figcaption></figure></div>tail</div>`
    + `<h2>Title<div class="wysite-embed" data-wysite-embed="hello" data-embed-id="h"></div></h2>`
    + `<ul><li><div class="wysite-embed" data-wysite-embed="hello" data-embed-id="li"></div></li></ul>`,
};

function normalize(html) {
  const t = document.createElement("template");
  t.innerHTML = html;
  return t.innerHTML;
}

const results = { pass: 0, fail: 0, failures: [] };
function check(name, ok, detail) {
  if (ok) {
    results.pass++;
  } else {
    results.fail++;
    results.failures.push({ name, detail });
  }
}

const schema = buildSchema();

for (const [name, html] of Object.entries(FIXTURES)) {
  const expected = normalize(html);
  const { doc, segments } = createDocument(schema, expected);

  // 1. Full regeneration from the schema (no verbatim reuse) reproduces the markup.
  const nodes = [];
  doc.content.forEach((n) => nodes.push(n));
  const regenerated = serializeNodes(schema, nodes);
  check(`${name}: schema round-trip`, regenerated === expected, { expected, regenerated });
  check(`${name}: no schema loss`, schemaLoss(schema, segments).length === 0, schemaLoss(schema, segments));

  // 2. Unchanged document serializes back exactly.
  check(`${name}: unchanged document`, serializeDocument(schema, doc, segments).html === expected, serializeDocument(schema, doc, segments).html);
}

// 3. Mount the real editor, edit only the first block, save: everything else is byte-identical.
async function editFirstBlock(html) {
  const stage = document.getElementById("stage");
  stage.innerHTML = html;
  const before = stage.innerHTML;
  const instance = await DropInWysiwyg.mount(stage, { onSave: async () => {} });
  const { view } = instance;
  view.dispatch(view.state.tr.insertText("EDITED ", 2));
  await instance.save();
  return { before, after: stage.innerHTML };
}

const combined = normalize(FIXTURES.inline + FIXTURES.gutenberg + FIXTURES.table + FIXTURES.raw);
const { before, after } = await editFirstBlock(combined);
const expectedAfter = before.replace('<p class="lead" data-x="1">S', '<p class="lead" data-x="1">SEDITED ');
check("mounted edit touches only the edited block", after === expectedAfter, { before, after });

// 4. Unedited mount + save is a no-op.
{
  const stage = document.getElementById("stage");
  stage.innerHTML = combined;
  const original = stage.innerHTML;
  const instance = await DropInWysiwyg.mount(stage, { onSave: async () => {} });
  check("unedited editor is clean", instance.isDirty() === false, null);
  await instance.save();
  check("unedited save is byte-identical", stage.innerHTML === original, stage.innerHTML);
}

// 5. Editing next to implicit paragraphs: a split or a new paragraph becomes real <p>s,
//    untouched siblings stay as they were.
async function mountAndEdit(html, edit) {
  const stage = document.getElementById("stage");
  stage.innerHTML = html;
  const instance = await DropInWysiwyg.mount(stage, { onSave: async () => {} });
  edit(instance.view);
  await instance.save();
  return stage.innerHTML;
}
{
  // <div>Hello world</div>: positions 0=before div, 1=before implicit p, 2=text start.
  const split = await mountAndEdit('<div class="box">Hello world</div>', (view) => view.dispatch(view.state.tr.split(7)));
  check("splitting an implicit paragraph makes two real paragraphs", split === '<div class="box"><p>Hello</p><p> world</p></div>', split);

  const typed = await mountAndEdit('<div class="box">Hello</div><p>After</p>', (view) => view.dispatch(view.state.tr.insertText("!", 7)));
  check("typing in an implicit paragraph keeps it implicit", typed === '<div class="box">Hello!</div><p>After</p>', typed);

  const quote = await mountAndEdit('<blockquote><p>Quote</p><cite>Someone</cite></blockquote>', (view) => view.dispatch(view.state.tr.insertText("d", 7)));
  check("editing a quote keeps its bare <cite>", quote === '<blockquote><p>Quoted</p><cite>Someone</cite></blockquote>', quote);
}

// 6. Link picker: choosing a page by title links the selection to its URL.
{
  const stage = document.getElementById("stage");
  stage.innerHTML = "<p>Read about us</p>";
  const instance = await DropInWysiwyg.mount(stage, {
    onSave: async () => {},
    linkSuggestions: async () => [{ title: "About", url: "about/" }],
  });
  const { view } = instance;
  const { TextSelection } = await import("../../assets/vendor/prosemirror-state.js");
  view.dispatch(view.state.tr.setSelection(TextSelection.create(view.state.doc, 6, 14)));
  instance.root.querySelector('button[title="Add/remove link"]').click();
  const dialog = instance.root.querySelector(".pm-link-dialog");
  await new Promise((resolve) => setTimeout(resolve, 0));
  const input = dialog.querySelector("input[type=text]");
  input.value = "About";
  dialog.querySelector(".pm-btn--save").click();
  await instance.save();
  check("link picker links the selection to the chosen page", stage.innerHTML === '<p>Read <a href="about/">about us</a></p>', stage.innerHTML);
}

// 7. PLG-2: plugin embeds are atomic islands kept byte-for-byte.
{
  const { moveBlock } = await import("../../assets/block-commands.js");
  const { NodeSelection, TextSelection } = await import("../../assets/vendor/prosemirror-state.js");
  const EMBED = '<div class="wysite-embed" data-wysite-embed="hello" data-embed-id="world"><p class="hello-embed">Hello, world</p><img src="assets/uploads/hello.png" alt=""></div>';
  const PAGE = normalize(`<p>Before</p>${EMBED}<p>After</p>`);
  const CATALOG = [
    { type: "hello", plugin: "hello", label: "Hello box", insertable: true, editPage: "http://localhost/edit/index.php?action=plugin&plugin=hello&page=greetings", items: [{ id: "world", label: "World" }, { id: "moon", label: "Moon" }] },
    { type: "quiet", plugin: "hello", label: "Not insertable", insertable: false, editPage: "", items: [] },
  ];
  const stage = document.getElementById("stage");

  async function mountEmbeds(html, options = {}) {
    stage.innerHTML = html;
    const instance = await DropInWysiwyg.mount(stage, { onSave: async () => {}, embeds: async () => CATALOG, ...options });
    await instance.embedsReady;
    return instance;
  }
  function textPos(doc, text) {
    let found = null;
    doc.descendants((node, pos) => {
      if (found === null && node.isText && node.text.includes(text)) found = pos + node.text.indexOf(text);
      return found === null;
    });
    return found;
  }
  function embedPositions(doc) {
    const out = [];
    doc.descendants((node, pos) => {
      if (node.type.name === "embed") out.push(pos);
      return true;
    });
    return out;
  }

  {
    const instance = await mountEmbeds(PAGE);
    const [pos] = embedPositions(instance.view.state.doc);
    check("embed parses as one embed atom", pos !== undefined && instance.view.state.doc.nodeAt(pos).attrs.html === normalize(EMBED), instance.view.state.doc.toJSON());
    const island = instance.root.querySelector(".pm-embed");
    check("embed shows its rendered content", island?.querySelector(".pm-embed__content .hello-embed")?.textContent === "Hello, world", island?.outerHTML);
    check("embed bar shows the plugin label", island?.querySelector(".pm-embed__label")?.textContent === "Hello box", island?.outerHTML);
    const edit = island?.querySelector("a.pm-embed__action");
    check("embed Edit links to the plugin's edit page with the id", edit && new URL(edit.href).searchParams.get("id") === "world" && new URL(edit.href).searchParams.get("page") === "greetings", edit?.href);
    check("rendered embed has no placeholder", island?.querySelector(".pm-embed__placeholder")?.hidden === true, island?.outerHTML);
    check("embed selection helper selects the whole island", instance.selectEmbedElement(island.querySelector(".hello-embed")) && instance.view.state.selection instanceof NodeSelection && instance.view.state.selection.from === pos, instance.view.state.selection.toJSON());
    await instance.save();
    check("embed page unedited save is byte-identical", stage.innerHTML === PAGE, stage.innerHTML);
  }
  {
    const instance = await mountEmbeds(PAGE);
    const { view } = instance;
    view.dispatch(view.state.tr.insertText("X", textPos(view.state.doc, "Before")));
    view.dispatch(view.state.tr.insertText("Y", textPos(view.state.doc, "After") + 5));
    await instance.save();
    check("editing text before and after an embed keeps it byte-identical", stage.innerHTML === normalize(`<p>XBefore</p>${EMBED}<p>AfterY</p>`), stage.innerHTML);
  }
  {
    const instance = await mountEmbeds(PAGE);
    const { view } = instance;
    const [pos] = embedPositions(view.state.doc);
    view.dispatch(view.state.tr.setSelection(NodeSelection.create(view.state.doc, pos)));
    check("move block moves the embed as a unit", moveBlock(-1)(view.state, view.dispatch), null);
    await instance.save();
    check("moved embed is byte-identical", stage.innerHTML === normalize(`${EMBED}<p>Before</p><p>After</p>`), stage.innerHTML);
  }
  {
    const instance = await mountEmbeds(PAGE);
    const { view } = instance;
    view.dispatch(view.state.tr.setSelection(TextSelection.create(view.state.doc, textPos(view.state.doc, "After"))));
    moveBlock(-1)(view.state, view.dispatch);
    await instance.save();
    check("moving a paragraph past an embed keeps it byte-identical", stage.innerHTML === normalize(`<p>Before</p><p>After</p>${EMBED}`), stage.innerHTML);
  }
  {
    const instance = await mountEmbeds(PAGE);
    const { view } = instance;
    instance.root.querySelector(".pm-embed button.pm-embed__action").click();
    check("Remove deletes the whole embed", embedPositions(view.state.doc).length === 0 && view.state.doc.childCount === 2, view.state.doc.toJSON());
    const { undo } = await import("../../assets/vendor/prosemirror-history.js");
    undo(view.state, view.dispatch);
    check("one undo brings the embed back", embedPositions(view.state.doc).length === 1 && instance.isDirty() === false, view.state.doc.toJSON());
    await instance.save();
    check("removed and undone embed is byte-identical", stage.innerHTML === PAGE, stage.innerHTML);
  }
  {
    const instance = await mountEmbeds(PAGE);
    instance.root.querySelector(".pm-embed button.pm-embed__action").click();
    await instance.save();
    check("removed embed leaves the rest byte-identical", stage.innerHTML === "<p>Before</p><p>After</p>", stage.innerHTML);
  }
  {
    const instance = await mountEmbeds("<p>Before</p><p>After</p>");
    const { view } = instance;
    const select = instance.root.querySelector("select.pm-insert");
    const labels = select ? Array.from(select.options, (o) => o.textContent) : [];
    check("Insert menu lists only insertable embeds", labels.length === 2 && labels[1] === "Insert ▸ Hello box", labels);
    view.dispatch(view.state.tr.setSelection(TextSelection.create(view.state.doc, textPos(view.state.doc, "Before") + 6)));
    select.value = "hello";
    select.dispatchEvent(new window.Event("change"));
    const dialog = instance.root.querySelector(".pm-embed-dialog");
    const chooser = dialog?.querySelector("select");
    check("embed chooser lists the plugin's items", chooser && Array.from(chooser.options, (o) => `${o.value}=${o.textContent}`).join(",") === "world=World,moon=Moon", dialog?.outerHTML);
    chooser.value = "moon";
    dialog.querySelector(".pm-btn--save").click();
    const island = instance.root.querySelector(".pm-embed");
    const placeholder = island?.querySelector(".pm-embed__placeholder");
    check("inserted embed shows a placeholder until saved", placeholder && placeholder.hidden === false && placeholder.textContent.includes("Hello box: Moon"), island?.outerHTML);
    await instance.save();
    check("insert writes the exact empty placeholder element", stage.innerHTML === '<p>Before</p><div class="wysite-embed" data-wysite-embed="hello" data-embed-id="moon"></div><p>After</p>', stage.innerHTML);
  }
  {
    // Attribute values that are odd but legal: quotes, angle brackets, ampersands, non-ASCII, empty.
    const odd = normalize(`<p>One</p><div data-embed-id="a&quot;b &lt;c&gt; &amp; ü 'q'" class="wysite-embed  x" data-wysite-embed="hello" data-extra="" style="--gap:1px;color:RED" title="x&amp;amp;y"><span>inner &amp; more</span><!-- note --></div><div class="box"><p>Two</p><div class="wysite-embed" data-wysite-embed="hello" data-embed-id="&#x1F600;"></div></div>`);
    const instance = await mountEmbeds(odd);
    const { view } = instance;
    view.dispatch(view.state.tr.insertText("1", textPos(view.state.doc, "One")));
    view.dispatch(view.state.tr.insertText("2", textPos(view.state.doc, "Two")));
    await instance.save();
    const expected = odd.replace("<p>One</p>", "<p>1One</p>").replace("<p>Two</p>", "<p>2Two</p>");
    check("embeds with odd attribute values survive edits byte-for-byte", stage.innerHTML === expected, { expected, got: stage.innerHTML });
  }
  {
    const two = normalize(`<div class="box"><div class="wysite-embed" data-wysite-embed="hello" data-embed-id="a"><p>A</p></div><p>Mid</p><div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="b"><p>B</p></div></div>`);
    const instance = await mountEmbeds(two);
    const { view } = instance;
    check("two embeds in one block are two atoms", embedPositions(view.state.doc).length === 2, view.state.doc.toJSON());
    view.dispatch(view.state.tr.insertText("!", textPos(view.state.doc, "Mid") + 3));
    await instance.save();
    check("two embeds in an edited block stay byte-identical", stage.innerHTML === two.replace("<p>Mid</p>", "<p>Mid!</p>"), stage.innerHTML);
  }
  {
    // Without a catalog the label falls back to the type and Edit is hidden.
    stage.innerHTML = PAGE;
    const instance = await DropInWysiwyg.mount(stage, { onSave: async () => {} });
    await instance.embedsReady;
    const island = instance.root.querySelector(".pm-embed");
    check("embed label falls back to the type", island?.querySelector(".pm-embed__label")?.textContent === "hello" && island.querySelector("a.pm-embed__action").hidden === true, island?.outerHTML);
    check("no Insert menu without insertable embeds", !instance.root.querySelector("select.pm-insert"), null);
    await instance.cancel();
  }
}

document.getElementById("results").textContent = JSON.stringify(results, null, 2);
document.title = results.fail === 0 ? "PASS" : "FAIL";
