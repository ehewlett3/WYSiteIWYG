(function () {
  'use strict';

  // Ask before a destructive button submits: <button data-members-confirm="Delete?">
  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-members-confirm]') : null;
    if (button && !window.confirm(button.getAttribute('data-members-confirm'))) {
      event.preventDefault();
    }
  });

  // Copy a one-time link: <button data-members-copy="input-id">
  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-members-copy]') : null;
    if (!button) {
      return;
    }
    var input = document.getElementById(button.getAttribute('data-members-copy'));
    if (!input) {
      return;
    }
    input.focus();
    input.select();
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(input.value).catch(function () { document.execCommand('copy'); });
    } else {
      document.execCommand('copy');
    }
    button.textContent = 'Copied';
  });
})();
