const heading = document.querySelector("#headline");
const original = heading.textContent;
const edit = document.querySelector("#edit-title");
const reset = document.querySelector("#reset-title");
const statusLine = document.querySelector("#state");
const field = document.createElement("input");
field.type = "text";
field.maxLength = 48;
field.className = "headline";
field.setAttribute("aria-label", "Sample page title");

function finish(text, message) {
  heading.textContent = text;
  field.replaceWith(heading);
  edit.textContent = "✎   Edit title";
  reset.textContent = "Reset";
  reset.hidden = text === original;
  statusLine.textContent = message;
  edit.focus();
}

edit.addEventListener("click", () => {
  if (field.isConnected) {
    if (field.value.trim()) finish(field.value.trim(), "Saved in this tab");
    else { statusLine.textContent = "Enter a title"; field.focus(); }
    return;
  }
  field.value = heading.textContent;
  heading.replaceWith(field);
  edit.textContent = "Save";
  reset.hidden = false;
  reset.textContent = "Cancel";
  statusLine.textContent = "Editing";
  field.select();
});
field.addEventListener("keydown", event => {
  if (event.key === "Enter") { event.preventDefault(); edit.click(); }
  if (event.key === "Escape") { event.preventDefault(); reset.click(); }
});
reset.addEventListener("click", () => finish(field.isConnected ? heading.textContent : original, "Try it here"));
heading.addEventListener("dblclick", () => edit.click());
document.querySelector(".toolbar").hidden = false;
