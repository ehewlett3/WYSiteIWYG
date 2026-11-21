/* Gallery editor (dashboard). No inline script: the page carries its data in
 * data-config and this file does the rest. The state is the gallery JSON itself;
 * Save sends it whole and the server validates it. */
(function () {
  'use strict';
  var root = document.querySelector('[data-wg-admin]');
  if (!root) return;

  var config = JSON.parse(root.getAttribute('data-config') || '{}');
  var state = config.gallery;
  var listEl = root.querySelector('[data-wg-items]');
  var emptyEl = root.querySelector('[data-wg-empty]');
  var statusEl = root.querySelector('[data-wg-status]');
  var replaceInput = root.querySelector('[data-wg-replace-file]');
  var picker = root.querySelector('[data-wg-picker]');
  var pickerGrid = root.querySelector('[data-wg-picker-grid]');
  var pickerSearch = root.querySelector('[data-wg-picker-search]');
  var pickerStatus = root.querySelector('[data-wg-picker-status]');
  var dirty = false;
  var busy = 0;
  var replaceTarget = null; // item id being replaced (picker or upload)
  var pickerMode = 'add';
  var selected = [];
  var searchTimer = null;

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }

  function say(message, isError) {
    statusEl.textContent = message;
    statusEl.classList.toggle('is-error', !!isError);
  }

  function markDirty() { dirty = true; }

  function index(id) {
    for (var i = 0; i < state.items.length; i++) if (state.items[i].id === id) return i;
    return -1;
  }

  /** Smallest variant that is at least 240px wide, else the original: a cheap thumbnail for the grid. */
  function thumb(item) {
    var chosen = item.src;
    var variants = item.variants || [];
    for (var i = 0; i < variants.length; i++) {
      if (variants[i].width >= 240) { chosen = variants[i].src; break; }
    }
    return config.siteBase + chosen.split('/').map(encodeURIComponent).join('/');
  }

  function render(focusSelector) {
    listEl.textContent = '';
    state.items.forEach(function (item, position) {
      var li = el('li', 'wg-card');
      li.setAttribute('data-id', item.id);

      var handle = el('button', 'wg-card__handle', 'Drag');
      handle.type = 'button';
      handle.setAttribute('aria-label', 'Drag image ' + (position + 1) + ' to reorder');
      handle.addEventListener('mousedown', function () { li.draggable = true; });
      handle.addEventListener('touchstart', function () { li.draggable = true; }, { passive: true });
      li.addEventListener('dragend', function () { li.draggable = false; li.classList.remove('is-dragging'); clearDropMarks(); });
      li.addEventListener('dragstart', function (event) {
        li.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', item.id);
      });

      var img = el('img', 'wg-card__image');
      img.src = thumb(item);
      img.alt = '';
      img.width = 120;
      img.height = Math.max(1, Math.round(120 * item.height / item.width));
      img.loading = 'lazy';

      var alt = el('input');
      alt.type = 'text';
      alt.maxLength = 500;
      alt.value = item.alt;
      alt.addEventListener('input', function () { item.alt = alt.value; markDirty(); });
      var caption = el('input');
      caption.type = 'text';
      caption.maxLength = 1000;
      caption.value = item.caption;
      caption.addEventListener('input', function () { item.caption = caption.value; markDirty(); });

      var fields = el('div', 'wg-card__fields');
      var altLabel = el('label');
      altLabel.appendChild(el('span', '', 'Alt text'));
      altLabel.appendChild(alt);
      var capLabel = el('label');
      capLabel.appendChild(el('span', '', 'Caption (optional)'));
      capLabel.appendChild(caption);
      fields.appendChild(altLabel);
      fields.appendChild(capLabel);
      fields.appendChild(el('p', 'wysite-muted wg-card__meta', item.src.split('/').pop() + ' · ' + item.width + '×' + item.height + ((item.variants || []).length ? ' · ' + item.variants.length + ' sizes' : '')));

      var actions = el('div', 'wg-card__actions');
      function button(label, name, disabled) {
        var b = el('button', 'wysite-button wysite-button--ghost', label);
        b.type = 'button';
        b.setAttribute('data-wg-card', name);
        b.setAttribute('aria-label', label + ' (image ' + (position + 1) + ')');
        b.disabled = !!disabled;
        actions.appendChild(b);
        return b;
      }
      button('Move up', 'up', position === 0).addEventListener('click', function () { move(item.id, -1, 'up'); });
      button('Move down', 'down', position === state.items.length - 1).addEventListener('click', function () { move(item.id, 1, 'down'); });
      button('Replace', 'replace').addEventListener('click', function () { replaceTarget = item.id; replaceInput.click(); });
      button('Replace from library', 'replace-library').addEventListener('click', function () { replaceTarget = item.id; openPicker('replace'); });
      button('Remove', 'remove').addEventListener('click', function () { remove(item.id, position); });

      li.appendChild(handle);
      li.appendChild(img);
      li.appendChild(fields);
      li.appendChild(actions);
      listEl.appendChild(li);
    });
    emptyEl.hidden = state.items.length > 0;
    if (focusSelector) {
      var target = listEl.querySelector(focusSelector);
      if (target) target.focus();
    }
  }

  function cardSelector(id, name) {
    return 'li[data-id="' + id + '"] [data-wg-card="' + name + '"]';
  }

  function move(id, delta, name) {
    var from = index(id);
    var to = from + delta;
    if (from < 0 || to < 0 || to >= state.items.length) return;
    state.items.splice(to, 0, state.items.splice(from, 1)[0]);
    markDirty();
    // Keep focus on the control that was used, or its sibling when it is now disabled.
    var again = (to === 0 && name === 'up') ? 'down' : (to === state.items.length - 1 && name === 'down') ? 'up' : name;
    render(cardSelector(id, again));
    say('Moved image to position ' + (to + 1) + ' of ' + state.items.length + '.');
  }

  function remove(id, position) {
    var i = index(id);
    if (i < 0) return;
    state.items.splice(i, 1);
    markDirty();
    var next = state.items[Math.min(position, state.items.length - 1)];
    render(next ? cardSelector(next.id, 'remove') : '[data-wg-action="library"]');
    if (!next) root.querySelector('[data-wg-action="library"]').focus();
    say('Image removed (' + state.items.length + ' left). Save to keep the change.');
  }

  // ------------------------------------------------------------ drag and drop

  function clearDropMarks() {
    Array.prototype.forEach.call(listEl.querySelectorAll('.is-drop-before,.is-drop-after'), function (n) {
      n.classList.remove('is-drop-before', 'is-drop-after');
    });
  }

  function dropTarget(event) {
    var card = event.target.closest ? event.target.closest('.wg-card') : null;
    if (!card) return null;
    var rect = card.getBoundingClientRect();
    var after = event.clientY > rect.top + rect.height / 2;
    return { card: card, after: after };
  }

  listEl.addEventListener('dragover', function (event) {
    var target = dropTarget(event);
    if (!target) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    clearDropMarks();
    target.card.classList.add(target.after ? 'is-drop-after' : 'is-drop-before');
  });
  listEl.addEventListener('drop', function (event) {
    var target = dropTarget(event);
    var id = event.dataTransfer.getData('text/plain');
    clearDropMarks();
    if (!target || index(id) < 0) return;
    event.preventDefault();
    var from = index(id);
    var item = state.items.splice(from, 1)[0];
    var to = index(target.card.getAttribute('data-id')) + (target.after ? 1 : 0);
    state.items.splice(to, 0, item);
    markDirty();
    render(cardSelector(id, 'up').replace('[data-wg-card="up"]', '.wg-card__handle'));
    say('Moved image to position ' + (to + 1) + ' of ' + state.items.length + '.');
  });

  // ------------------------------------------------------------ server calls

  function post(url, body) {
    var options = { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' } };
    if (body instanceof FormData) {
      body.append('csrfToken', config.csrf);
      options.body = body;
    } else {
      body.csrfToken = config.csrf;
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(body);
    }
    return fetch(url, options).then(function (response) {
      return response.json().catch(function () { return { ok: false, message: 'The server sent an unexpected answer (' + response.status + ').' }; });
    });
  }

  function working(delta) {
    busy += delta;
    root.classList.toggle('is-busy', busy > 0);
  }

  function room() { return config.limit - state.items.length; }

  function addItem(item) {
    state.items.push(item);
    markDirty();
  }

  function uploadFiles(files) {
    var list = Array.prototype.slice.call(files);
    if (!list.length) return Promise.resolve();
    if (list.length > room()) {
      say('A gallery holds at most ' + config.limit + ' images.', true);
      return Promise.resolve();
    }
    working(1);
    var added = 0;
    var failed = [];
    return list.reduce(function (chain, file, n) {
      return chain.then(function () {
        say('Uploading ' + (n + 1) + ' of ' + list.length + '…');
        var form = new FormData();
        form.append('image', file);
        return post(config.urls.upload, form).then(function (answer) {
          if (answer.ok) { addItem(answer.item); added++; render(); } else failed.push(file.name + ': ' + answer.message);
        });
      });
    }, Promise.resolve()).then(function () {
      working(-1);
      say(added + ' image(s) added. Save to keep the change.' + (failed.length ? ' Not added: ' + failed.join(' ') : ''), failed.length > 0);
    }, function () {
      working(-1);
      say('The upload failed. Check your connection and try again.', true);
    });
  }

  function replaceWith(newItem) {
    var i = index(replaceTarget);
    if (i < 0) return;
    var old = state.items[i];
    state.items[i] = {
      id: old.id, src: newItem.src, width: newItem.width, height: newItem.height,
      variants: newItem.variants, large: '', alt: old.alt, caption: old.caption
    };
    markDirty();
    render(cardSelector(old.id, 'replace'));
    say('Image replaced. Alt text and caption were kept. Save to keep the change.');
  }

  replaceInput.addEventListener('change', function () {
    var file = replaceInput.files && replaceInput.files[0];
    replaceInput.value = '';
    if (!file || !replaceTarget) return;
    working(1);
    say('Uploading…');
    var form = new FormData();
    form.append('image', file);
    post(config.urls.upload, form).then(function (answer) {
      working(-1);
      if (answer.ok) replaceWith(answer.item); else say(answer.message, true);
    }, function () { working(-1); say('The upload failed.', true); });
  });

  root.querySelector('[data-wg-upload]').addEventListener('change', function (event) {
    var input = event.target;
    var files = input.files;
    uploadFiles(files).then(function () { input.value = ''; });
  });

  // ------------------------------------------------------------ media library picker

  function openPicker(mode) {
    pickerMode = mode;
    selected = [];
    pickerSearch.value = '';
    loadPicker('');
    if (typeof picker.showModal === 'function') picker.showModal(); else picker.setAttribute('open', '');
    pickerSearch.focus();
  }

  function closePicker() {
    if (typeof picker.close === 'function') picker.close(); else picker.removeAttribute('open');
  }

  function loadPicker(search) {
    pickerStatus.textContent = 'Loading…';
    fetch(config.urls.media + '&q=' + encodeURIComponent(search), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) { return response.json(); })
      .then(function (answer) {
        pickerGrid.textContent = '';
        if (!answer.ok) { pickerStatus.textContent = answer.message || 'Could not load the library.'; return; }
        pickerStatus.textContent = answer.images.length ? answer.images.length + ' image(s). ' + (pickerMode === 'replace' ? 'Choose one.' : 'Tick the ones to add.') : 'No images found.';
        answer.images.forEach(function (image) {
          var li = el('li');
          var label = el('label', 'wg-picker__item');
          var box = el('input');
          box.type = pickerMode === 'replace' ? 'radio' : 'checkbox';
          box.name = 'wg-pick';
          box.value = image.path;
          box.addEventListener('change', function () {
            if (pickerMode === 'replace') selected = box.checked ? [image.path] : [];
            else selected = selected.filter(function (p) { return p !== image.path; }).concat(box.checked ? [image.path] : []);
          });
          var img = el('img');
          img.src = config.siteBase + image.path.split('/').map(encodeURIComponent).join('/');
          img.alt = '';
          img.loading = 'lazy';
          img.width = 120;
          img.height = 90;
          label.appendChild(box);
          label.appendChild(img);
          label.appendChild(el('span', 'wg-picker__name', image.path.split('/').pop()));
          li.appendChild(label);
          pickerGrid.appendChild(li);
        });
      }, function () { pickerStatus.textContent = 'Could not load the library.'; });
  }

  pickerSearch.addEventListener('input', function () {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(function () { loadPicker(pickerSearch.value); }, 250);
  });
  pickerSearch.addEventListener('keydown', function (event) { if (event.key === 'Enter') event.preventDefault(); });

  function addPicked() {
    var paths = selected.slice();
    if (!paths.length) { pickerStatus.textContent = 'Choose at least one image.'; return; }
    if (pickerMode === 'add' && paths.length > room()) { pickerStatus.textContent = 'Only ' + room() + ' more image(s) fit in a gallery.'; return; }
    closePicker();
    working(1);
    say('Adding…');
    var failed = [];
    paths.reduce(function (chain, path) {
      return chain.then(function () {
        return post(config.urls.item, { path: path }).then(function (answer) {
          if (!answer.ok) { failed.push(path.split('/').pop() + ': ' + answer.message); return; }
          if (pickerMode === 'replace') replaceWith(answer.item); else { addItem(answer.item); render(); }
        });
      });
    }, Promise.resolve()).then(function () {
      working(-1);
      if (pickerMode === 'add') say(paths.length - failed.length + ' image(s) added. Save to keep the change.' + (failed.length ? ' Not added: ' + failed.join(' ') : ''), failed.length > 0);
      else if (failed.length) say(failed.join(' '), true);
    }, function () { working(-1); say('Could not add the images.', true); });
  }

  // ------------------------------------------------------------ settings and save

  function readSettings() {
    var field = function (name) { return root.querySelector('[data-wg-field="' + name + '"]'); };
    state.title = field('title').value;
    state.layout.columns = {
      desktop: parseInt(field('desktop').value, 10),
      tablet: parseInt(field('tablet').value, 10),
      mobile: parseInt(field('mobile').value, 10)
    };
    state.layout.gap = parseInt(field('gap').value, 10);
    state.viewer.enabled = field('viewer').checked;
  }

  root.addEventListener('change', function (event) {
    if (event.target.hasAttribute && event.target.hasAttribute('data-wg-field')) markDirty();
  });
  root.addEventListener('input', function (event) {
    if (event.target.hasAttribute && event.target.getAttribute('data-wg-field') === 'title') markDirty();
  });

  function save() {
    readSettings();
    if (busy > 0) { say('Wait for the uploads to finish first.', true); return; }
    working(1);
    say('Saving…');
    post(config.urls.save, { gallery: state }).then(function (answer) {
      working(-1);
      if (answer.ok) {
        state = answer.gallery;
        dirty = false;
        render();
        root.querySelector('h2').textContent = state.title;
        say(answer.message);
      } else {
        say(answer.message || 'Not saved.', true);
      }
    }, function () { working(-1); say('Not saved: the server could not be reached.', true); });
  }

  root.addEventListener('click', function (event) {
    var trigger = event.target.closest ? event.target.closest('[data-wg-action]') : null;
    if (!trigger) return;
    var action = trigger.getAttribute('data-wg-action');
    if (action === 'save') save();
    else if (action === 'library') openPicker('add');
    else if (action === 'picker-add') addPicked();
  });

  window.addEventListener('beforeunload', function (event) {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
  });

  render();
}());
