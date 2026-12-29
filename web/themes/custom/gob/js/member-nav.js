/**
 * @file
 * Marks the current tab and opens the "Mer" sheet. The native dialog
 * handles focus and Escape.
 */
(function () {
  'use strict';

  function init() {
    document.querySelectorAll('.tabbar a').forEach((link) => {
      const path = link.getAttribute('href');
      if (location.pathname === path || location.pathname.startsWith(`${path}/`)) {
        link.setAttribute('aria-current', 'page');
      }
    });

    const more = document.querySelector('.tabbar__more');
    const sheet = document.querySelector('.sheet');
    if (!more || !sheet) {
      return;
    }

    more.addEventListener('click', () => {
      sheet.showModal();
      // The browser focuses the first link, which draws a ring around the
      // logotype. Focus the sheet itself; Tab still leads to the links.
      sheet.focus();
      more.setAttribute('aria-expanded', 'true');
    });
    sheet.addEventListener('close', () => more.setAttribute('aria-expanded', 'false'));
    sheet.querySelector('.sheet__close').addEventListener('click', () => sheet.close());

    // A tap outside lands on the dialog element itself, but so does one on
    // its padding, so compare with the sheet's own box.
    sheet.addEventListener('click', (event) => {
      const box = sheet.getBoundingClientRect();
      const outside = event.clientY < box.top || event.clientX < box.left || event.clientX > box.right;
      if (event.target === sheet && outside) {
        sheet.close();
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  }
  else {
    init();
  }
})();
