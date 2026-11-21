/* WYSiteIWYG Gallery viewer. Progressive enhancement: without this file the
 * thumbnails are plain links to the full images. One labelled <dialog> is shared
 * by every gallery on the page; it navigates within the gallery that was opened. */
(function () {
  'use strict';
  if (typeof document === 'undefined' || typeof HTMLDialogElement === 'undefined') return;

  var dialog = null;
  var parts = null;
  var items = [];
  var current = 0;
  var opener = null;
  var touchStartX = null;

  function make(tag, className, attrs) {
    var el = document.createElement(tag);
    if (className) el.className = className;
    Object.keys(attrs || {}).forEach(function (key) { el.setAttribute(key, attrs[key]); });
    return el;
  }

  function build() {
    dialog = make('dialog', 'wg-viewer', { 'aria-label': 'Image viewer' });
    var top = make('div', 'wg-viewer__bar');
    var count = make('p', 'wg-viewer__count', { 'aria-live': 'polite' });
    var close = make('button', 'wg-viewer__button', { type: 'button', 'aria-label': 'Close viewer' });
    close.textContent = '×';
    top.appendChild(count);
    top.appendChild(close);
    var stage = make('div', 'wg-viewer__stage');
    var prev = make('button', 'wg-viewer__button wg-viewer__prev', { type: 'button', 'aria-label': 'Previous image' });
    prev.textContent = '‹';
    var next = make('button', 'wg-viewer__button wg-viewer__next', { type: 'button', 'aria-label': 'Next image' });
    next.textContent = '›';
    var image = make('img', 'wg-viewer__image', { alt: '' });
    stage.appendChild(prev);
    stage.appendChild(image);
    stage.appendChild(next);
    var caption = make('p', 'wg-viewer__caption');
    dialog.appendChild(top);
    dialog.appendChild(stage);
    dialog.appendChild(caption);
    document.body.appendChild(dialog);
    parts = { count: count, close: close, prev: prev, next: next, image: image, caption: caption };

    close.addEventListener('click', function () { dialog.close(); });
    prev.addEventListener('click', function () { show(current - 1); });
    next.addEventListener('click', function () { show(current + 1); });
    dialog.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowLeft') { event.preventDefault(); show(current - 1); }
      else if (event.key === 'ArrowRight') { event.preventDefault(); show(current + 1); }
    });
    dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener('close', function () {
      document.documentElement.classList.remove('wg-viewer-open');
      if (opener && typeof opener.focus === 'function') opener.focus();
      opener = null;
    });
    stage.addEventListener('touchstart', function (event) {
      touchStartX = event.changedTouches && event.changedTouches[0] ? event.changedTouches[0].clientX : null;
    }, { passive: true });
    stage.addEventListener('touchend', function (event) {
      if (touchStartX === null || !event.changedTouches || !event.changedTouches[0]) return;
      var delta = event.changedTouches[0].clientX - touchStartX;
      touchStartX = null;
      if (Math.abs(delta) > 50) show(current + (delta < 0 ? 1 : -1));
    }, { passive: true });
  }

  function show(index) {
    if (!items.length) return;
    current = (index + items.length) % items.length;
    var link = items[current];
    var thumb = link.querySelector('img');
    var figure = link.closest('figure');
    var note = figure ? figure.querySelector('figcaption') : null;
    parts.image.src = link.href;
    parts.image.alt = thumb ? thumb.getAttribute('alt') || '' : '';
    parts.count.textContent = 'Image ' + (current + 1) + ' of ' + items.length;
    parts.caption.textContent = note ? note.textContent : '';
    parts.caption.hidden = !note;
    var single = items.length < 2;
    parts.prev.hidden = single;
    parts.next.hidden = single;
  }

  function open(gallery, link) {
    if (!dialog) build();
    items = Array.prototype.slice.call(gallery.querySelectorAll('a.wysite-gallery__item'));
    opener = link;
    dialog.setAttribute('aria-label', (gallery.getAttribute('aria-label') || 'Gallery') + ' viewer');
    show(items.indexOf(link));
    document.documentElement.classList.add('wg-viewer-open');
    dialog.showModal();
    parts.close.focus();
  }

  function init(root) {
    var galleries = (root || document).querySelectorAll('.wysite-gallery[data-wg-viewer="1"]');
    Array.prototype.forEach.call(galleries, function (gallery) {
      if (gallery.getAttribute('data-wg-ready')) return;
      gallery.setAttribute('data-wg-ready', '1');
      gallery.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        var link = event.target.closest ? event.target.closest('a.wysite-gallery__item') : null;
        if (!link || !gallery.contains(link)) return;
        if (typeof HTMLDialogElement.prototype.showModal !== 'function') return; // the link opens the image itself
        event.preventDefault();
        open(gallery, link);
      });
    });
  }

  window.WYSiteGallery = { init: init };
  init(document);
}());
