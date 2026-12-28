/**
 * @file
 * Members: instant search on name. Voices without a hit are hidden.
 *
 * Uses Drupal.behaviors because the view content can arrive via BigPipe
 * after initial page load.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.gobMembers = {
    attach(context) {
      once('gob-members', '.view-id-medlemmar .view-content', context).forEach((content) => {
        const groups = [...content.querySelectorAll('.member-group')];
        if (!groups.length) {
          return;
        }
        const tools = document.createElement('div');
        tools.className = 'table-tools';
        const input = document.createElement('input');
        input.type = 'search';
        input.placeholder = 'Sök namn';
        input.setAttribute('aria-label', 'Sök medlem på namn');
        tools.append(input);
        content.before(tools);

        const none = document.createElement('p');
        none.className = 'member-none';
        none.setAttribute('role', 'status');
        content.after(none);

        input.addEventListener('input', () => {
          const needle = input.value.trim().toLowerCase();
          let hits = 0;
          groups.forEach((group) => {
            const rows = [...group.querySelectorAll('.member-row')];
            rows.forEach((row) => {
              const name = row.querySelector('.member-row__name').textContent.toLowerCase();
              row.hidden = !name.includes(needle);
            });
            const visible = rows.filter((row) => !row.hidden);
            rows.forEach((row) => row.classList.toggle('is-first', row === visible[0]));
            group.hidden = visible.length === 0;
            group.querySelector('.member-group__count').textContent = visible.length;
            hits += visible.length;
          });
          none.textContent = hits ? '' : 'Ingen medlem med det namnet.';
        });
      });
    },
  };
})(Drupal, once);
