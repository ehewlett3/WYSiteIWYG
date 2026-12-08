(function () {
  const galleries = document.querySelectorAll('.wysite-gallery[data-wg-viewer="1"]');
  if (!galleries.length) return;

  const dialog = document.createElement('dialog');
  dialog.className = 'wg-lightbox';
  dialog.setAttribute('aria-label', 'Image viewer');

  const inner = document.createElement('div');
  inner.className = 'wg-lightbox__inner';
  const img = document.createElement('img');
  img.className = 'wg-lightbox__img';
  const cap = document.createElement('p');
  const bar = document.createElement('div');
  bar.className = 'wg-lightbox__bar';

  const prevBtn = document.createElement('button');
  prevBtn.type = 'button';
  prevBtn.className = 'wg-lightbox__btn';
  prevBtn.textContent = '← Prev';

  const nextBtn = document.createElement('button');
  nextBtn.type = 'button';
  nextBtn.className = 'wg-lightbox__btn';
  nextBtn.textContent = 'Next →';

  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.className = 'wg-lightbox__btn';
  closeBtn.textContent = 'Close';

  bar.append(prevBtn, nextBtn, closeBtn);
  inner.append(img, cap, bar);
  dialog.append(inner);
  document.body.append(dialog);

  let currentLinks = [];
  let index = 0;

  function show(i) {
    if (!currentLinks.length) return;
    index = (i + currentLinks.length) % currentLinks.length;
    const link = currentLinks[index];
    img.src = link.href;
    img.alt = link.querySelector('img')?.alt || '';
    cap.textContent = link.dataset.caption || img.alt || '';
  }

  prevBtn.addEventListener('click', () => show(index - 1));
  nextBtn.addEventListener('click', () => show(index + 1));
  closeBtn.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (e) => { if (e.target === dialog) dialog.close(); });
  dialog.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowLeft') show(index - 1);
    else if (e.key === 'ArrowRight') show(index + 1);
  });

  galleries.forEach((gallery) => {
    const links = Array.from(gallery.querySelectorAll('a.wg-link'));
    links.forEach((link, idx) => {
      link.addEventListener('click', (e) => {
        e.preventDefault();
        currentLinks = links;
        show(idx);
        dialog.showModal();
      });
    });
  });
})();
