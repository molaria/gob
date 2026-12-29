/**
 * @file
 * Instant filtering for catalogue views: typing hides every row that
 * does not match. Shared by the note register and the song tips.
 *
 * Uses Drupal.behaviors because the view content can arrive via
 * BigPipe after initial page load.
 */
(function (Drupal, once) {
  'use strict';

  const VIEWS = {
    'view-id-musik': { placeholder: 'Sök titel, kompositör ...', label: 'Sök i notregistret' },
    'view-id-lattips': { placeholder: 'Sök titel, kompositör ...', label: 'Sök bland tipsen' },
  };

  // Å, Ä and Ö are letters of their own in Swedish; other accents are
  // not, so "Édith" belongs under E. Leading quotes and the like are
  // skipped, and anything that is not a letter goes under "#".
  function initialOf(title) {
    const first = (title.match(/[\p{L}\p{N}]/u) || ['#'])[0].toUpperCase();
    if ('ÅÄÖ'.includes(first)) {
      return first;
    }
    const plain = first.normalize('NFD')[0];
    return /\p{L}/u.test(plain) ? plain : '#';
  }

  // Inserts a heading before the first row of each letter. The rows are
  // already sorted by title, and stay siblings so filtering is unchanged.
  function addLetterHeadings(rows) {
    const groups = [];
    rows.forEach((row) => {
      const title = row.querySelector('.note-row__title');
      const letter = initialOf(title ? title.textContent.trim() : '');
      let group = groups[groups.length - 1];
      if (!group || group.letter !== letter) {
        const heading = document.createElement('h2');
        heading.className = 'note-letter';
        heading.textContent = letter;
        row.before(heading);
        group = { letter: letter, heading: heading, rows: [] };
        groups.push(group);
      }
      group.rows.push(row);
    });
    markGroups(groups);
    return groups;
  }

  // Hides empty letters and marks the outer rows of each visible group,
  // so the stylesheet can round their corners.
  function markGroups(groups) {
    groups.forEach((group) => {
      const visible = group.rows.filter((row) => !row.hidden);
      group.heading.hidden = visible.length === 0;
      group.rows.forEach((row) => {
        row.classList.toggle('is-group-first', row === visible[0]);
        row.classList.toggle('is-group-last', row === visible[visible.length - 1]);
      });
    });
  }

  Drupal.behaviors.gobCatalogueFilter = {
    attach(context) {
      Object.entries(VIEWS).forEach(([cls, opts]) => {
        once('gob-catalogue-filter', '.' + cls, context).forEach((view) => {
          const content = view.querySelector('.view-content');
          if (!content) {
            return;
          }

          const tools = document.createElement('div');
          tools.className = 'table-tools';
          const input = document.createElement('input');
          input.type = 'search';
          input.placeholder = opts.placeholder;
          input.setAttribute('aria-label', opts.label);
          tools.appendChild(input);
          content.before(tools);

          const rows = [...content.querySelectorAll(':scope > .views-row')];
          const groups = cls === 'view-id-musik' ? addLetterHeadings(rows) : [];
          // Clicking a voicing or a name lists every song that has it,
          // matched exactly, so "SSA" does not also give "SSAA".
          const active = document.createElement('button');
          active.type = 'button';
          active.className = 'note-filter-active';
          active.hidden = true;
          tools.appendChild(active);

          function clearFilter() {
            active.hidden = true;
            rows.forEach((row) => { row.hidden = false; });
            markGroups(groups);
          }

          content.addEventListener('click', (e) => {
            const chosen = e.target.closest('.note-filter');
            if (!chosen) {
              return;
            }
            const { filterKind, filterValue } = chosen.dataset;
            input.value = '';
            rows.forEach((row) => {
              row.hidden = ![...row.querySelectorAll('.note-filter')].some(
                (f) => f.dataset.filterKind === filterKind && f.dataset.filterValue === filterValue);
            });
            markGroups(groups);
            const count = rows.filter((row) => !row.hidden).length;
            active.textContent = filterValue + ' (' + count + ') – visa alla ✕';
            active.hidden = false;
            view.scrollIntoView({ block: 'start' });
          });
          active.addEventListener('click', clearFilter);

          input.addEventListener('input', () => {
            active.hidden = true;
            const needle = input.value.trim().toLowerCase();
            // A single letter is found inside nearly every row, so in the
            // note register it means "titles beginning with".
            const byInitial = groups.length > 0 && needle.length === 1;
            rows.forEach((row) => {
              if (byInitial) {
                const title = row.querySelector('.note-row__title');
                row.hidden = initialOf(title ? title.textContent.trim() : '') !== needle.toUpperCase();
                return;
              }
              row.hidden = needle !== '' && !row.textContent.toLowerCase().includes(needle);
            });
            markGroups(groups);
          });
        });
      });
    },
  };
})(Drupal, once);
