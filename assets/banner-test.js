(function () {
  'use strict';
  if (!window.pmcbPreviewConfig) return;
  document.getElementById('pmcb-test-preferences').addEventListener('click', function () {
    window.PMCookieBanner?.openPreferences();
  });
  document.getElementById('pmcb-test-reset').addEventListener('click', function () {
    window.dispatchEvent(new Event('pmcb:preview-reset'));
    document.querySelectorAll('[data-test-action]').forEach(function (item) {
      item.removeAttribute('data-done'); item.textContent = item.textContent.replace(/^✓ /, '');
    });
  });
  window.addEventListener('pmcb:consent-changed', function (event) {
    const action = event.detail?.action;
    if (!['reject_all', 'accept_all', 'withdraw'].includes(action)) return;
    const item = document.querySelector('[data-test-action="' + action + '"]');
    if (item && !item.hasAttribute('data-done')) {
      item.setAttribute('data-done', 'true'); item.textContent = '✓ ' + item.textContent;
    }
  });
})();
