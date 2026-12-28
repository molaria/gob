/**
 * @file
 * Drag-and-drop reordering of the /info cards, admin only. Pointer
 * events (not the HTML5 drag-and-drop API) so it works the same with
 * mouse, touch and pen. Only attached at all when the current user has
 * "administer nodes" - see gob_preprocess_views_view() in gob.theme,
 * which also supplies the save URL (with its route-scoped CSRF token
 * already baked in via Url::fromRoute()) through drupalSettings.
 */
(function (Drupal, drupalSettings, once) {
  'use strict';

  Drupal.behaviors.gobInfoDrag = {
    attach(context) {
      once('gob-info-drag', '.view-id-info .view-content', context).forEach((grid) => {
        let dragging = null; // the row being moved, card included

        once('gob-info-drag-handle', '.info-tile__drag', grid).forEach((handle) => {
          handle.addEventListener('pointerdown', (event) => {
            event.preventDefault();
            dragging = handle.closest('.views-row');
            dragging.classList.add('is-dragging');
            // Listening on the document, since moving the row in the page
            // would end a pointer capture on anything inside it. Touch is
            // the exception: it always reports to where it began.
            if (handle.hasPointerCapture(event.pointerId)) {
              handle.releasePointerCapture(event.pointerId);
            }
            document.addEventListener('pointermove', move);
            document.addEventListener('pointerup', stop);
            document.addEventListener('pointercancel', stop);
          });
        });

        function move(event) {
          const over = document
            .elementsFromPoint(event.clientX, event.clientY)
            .map((el) => el.closest('.views-row'))
            .find((row) => row && row !== dragging && row.parentNode === grid);
          if (!over) {
            return;
          }
          // Past the card when moving forwards, before it when moving back.
          const forwards = dragging.compareDocumentPosition(over) & Node.DOCUMENT_POSITION_FOLLOWING;
          grid.insertBefore(dragging, forwards ? over.nextSibling : over);
        }

        function stop() {
          document.removeEventListener('pointermove', move);
          document.removeEventListener('pointerup', stop);
          document.removeEventListener('pointercancel', stop);
          dragging.classList.remove('is-dragging');
          dragging = null;
          saveOrder(grid);
        }
      });
    },
  };

  function saveOrder(grid) {
    const order = Array.from(grid.querySelectorAll('.info-tile')).map((tile) => tile.dataset.nid);
    const url = drupalSettings.gobInfoDrag && drupalSettings.gobInfoDrag.saveUrl;
    if (!url) {
      return;
    }
    fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ order }),
    }).then((response) => {
      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }
    }).catch(() => {
      window.alert('Den nya ordningen kunde inte sparas. Ladda om sidan och försök igen.');
    });
  }
})(Drupal, drupalSettings, once);
