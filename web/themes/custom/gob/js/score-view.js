/**
 * @file
 * Renders a PDF score page by page into a container.
 *
 * iPhone Safari shows only the first page of an embedded PDF, so the pages
 * are drawn to canvases with PDF.js (see lib/pdfjs/README.md). The library
 * is loaded the first time a score is opened, not with the page.
 */
(function (Drupal) {
  'use strict';

  const VERSION = '6.5.438';
  // iPhones give all canvases of a page a shared limit, and leave the rest
  // blank beyond it. 50 million pixels are about 200 MB.
  const PIXEL_LIMIT = 50e6;
  let library = null; // Promise of the PDF.js module
  let run = 0; // bumped to abandon a rendering that is no longer wanted
  let task = null; // current loading task, destroyed on clear
  let sheets = []; // per page: element and the area of the page it shows
  let line = null; // playback cursor
  let system = ''; // the system the cursor is on, to scroll once per system
  let marks = []; // highlighted stretches of the score
  let edge = ''; // the system last scrolled to for a highlight

  function libraryUrl(file) {
    const base = (window.drupalSettings && window.drupalSettings.path && window.drupalSettings.path.baseUrl) || '/';
    return new URL(base + 'themes/custom/gob/lib/pdfjs/' + file, window.location.href).href;
  }

  function load() {
    if (!library) {
      library = import(libraryUrl('pdf.min.js?v=' + VERSION)).then((pdfjs) => {
        pdfjs.GlobalWorkerOptions.workerSrc = libraryUrl('pdf.worker.min.js?v=' + VERSION);
        return pdfjs;
      });
      // A failed download should be retried on the next attempt.
      library.catch(() => { library = null; });
    }
    return library;
  }

  function clear(container) {
    run++;
    if (task) {
      task.destroy();
      task = null;
    }
    // Safari keeps the memory of a removed canvas for a while, unless it is
    // emptied first.
    container.querySelectorAll('canvas').forEach((canvas) => {
      canvas.width = 0;
      canvas.height = 0;
    });
    container.textContent = '';
    sheets = [];
    line = null;
    system = '';
    marks = [];
    edge = '';
  }

  function message(container, text, url) {
    const note = document.createElement('p');
    note.className = 'gob-score__message';
    note.textContent = text;
    if (url) {
      const link = document.createElement('a');
      link.href = url;
      link.target = '_blank';
      link.rel = 'noopener';
      link.textContent = 'Öppna noten i en ny flik';
      note.append(' ', link);
    }
    container.appendChild(note);
    return note;
  }

  // Finds the printed area of a page, in page units, by drawing it small and
  // looking for anything darker than paper. Scans are rarely pure white,
  // hence the generous threshold.
  async function printedArea(page) {
    const full = page.getViewport({ scale: 1 });
    const scale = 240 / full.width;
    const viewport = page.getViewport({ scale: scale });
    const canvas = document.createElement('canvas');
    canvas.width = Math.ceil(viewport.width);
    canvas.height = Math.ceil(viewport.height);
    await page.render({ canvas: canvas, viewport: viewport }).promise;
    const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;

    let left = canvas.width;
    let top = canvas.height;
    let right = -1;
    let bottom = -1;
    for (let y = 0; y < canvas.height; y++) {
      for (let x = 0; x < canvas.width; x++) {
        const i = (y * canvas.width + x) * 4;
        if (pixels[i] + pixels[i + 1] + pixels[i + 2] < 660) {
          left = Math.min(left, x);
          right = Math.max(right, x);
          top = Math.min(top, y);
          bottom = Math.max(bottom, y);
        }
      }
    }
    if (right < 0) {
      // A blank page: keep it as it is.
      return { left: 0, top: 0, right: full.width, bottom: full.height };
    }
    const air = 3; // pixels of the small drawing, so nothing touches the edge
    return {
      left: Math.max(0, (left - air) / scale),
      top: Math.max(0, (top - air) / scale),
      right: Math.min(full.width, (right + 1 + air) / scale),
      bottom: Math.min(full.height, (bottom + 1 + air) / scale),
    };
  }

  async function show(container, url) {
    clear(container);
    const mine = run;
    const waiting = message(container, 'Hämtar noten ...');
    try {
      const pdfjs = await load();
      if (mine !== run) {
        return;
      }
      task = pdfjs.getDocument({
        url: url,
        standardFontDataUrl: libraryUrl('standard_fonts/'),
        wasmUrl: libraryUrl('wasm/'),
      });
      const pdf = await task.promise;
      // Sharp on retina screens, but capped: canvases are memory hungry.
      let density = Math.min(window.devicePixelRatio || 1, 2);
      const pages = [];
      const areas = [];
      for (let number = 1; number <= pdf.numPages; number++) {
        const page = await pdf.getPage(number);
        const area = await printedArea(page);
        if (mine !== run) {
          return;
        }
        pages.push(page);
        areas.push(area);
      }
      // One common left and right edge, so the staves have the same size on
      // every page. Top and bottom are trimmed page by page.
      const left = Math.min(...areas.map((a) => a.left));
      const right = Math.max(...areas.map((a) => a.right));
      // Drawn for the widest the page can get (the phone turned sideways),
      // so it stays sharp after rotating. 900 is the CSS max-width.
      const shown = Math.min(900, Math.max(window.innerWidth, window.innerHeight));
      const pixels = areas.reduce((sum, a) => sum + shown * shown * (a.bottom - a.top) / (right - left), 0) * density * density;
      if (pixels > PIXEL_LIMIT) {
        density = Math.max(1, density * Math.sqrt(PIXEL_LIMIT / pixels));
      }
      for (let index = 0; index < pages.length; index++) {
        const area = areas[index];
        const scale = (shown / (right - left)) * density;
        const viewport = pages[index].getViewport({
          scale: scale,
          offsetX: -left * scale,
          offsetY: -area.top * scale,
        });
        const canvas = document.createElement('canvas');
        canvas.className = 'gob-score__page';
        canvas.width = Math.floor((right - left) * scale);
        canvas.height = Math.floor((area.bottom - area.top) * scale);
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label', 'Sida ' + (index + 1) + ' av ' + pages.length);
        await pages[index].render({ canvas: canvas, viewport: viewport }).promise;
        if (mine !== run) {
          return;
        }
        waiting.remove();
        const sheet = document.createElement('div');
        sheet.className = 'gob-score__sheet';
        sheet.appendChild(canvas);
        container.appendChild(sheet);
        sheets[index] = { element: sheet, left: left, width: right - left, top: area.top, height: area.bottom - area.top };
      }
    }
    catch (error) {
      if (mine !== run) {
        return;
      }
      container.textContent = '';
      message(container, 'Noten kunde inte visas här.', url);
    }
  }

  // Brings a system to the top, leaving room above it for what is printed
  // over the notes: chord names and rehearsal marks. A position starts just
  // above the highest note, so those would otherwise be out of sight.
  function scrollToSystem(container, element, sheet) {
    const above = 44 * (sheet.element.clientWidth / sheet.width); // PDF points
    const offset = element.getBoundingClientRect().top - container.getBoundingClientRect().top;
    container.scrollTo({ top: container.scrollTop + offset - above - 8, behavior: 'smooth' });
  }

  // Draws the cursor at a position given in PDF points from the top left of a
  // page, and scrolls when the music moves to a new system.
  function cursor(container, at, follow) {
    const sheet = at && sheets[at.page];
    if (!sheet) {
      if (line) {
        line.remove();
      }
      return;
    }
    if (!line) {
      line = document.createElement('div');
      line.className = 'gob-score__cursor';
    }
    line.style.left = ((at.x - sheet.left) / sheet.width) * 100 + '%';
    line.style.top = ((at.top - sheet.top) / sheet.height) * 100 + '%';
    line.style.height = ((at.bottom - at.top) / sheet.height) * 100 + '%';
    if (line.parentNode !== sheet.element) {
      sheet.element.appendChild(line);
    }
    const here = at.page + ':' + at.top;
    if (follow && here !== system) {
      system = here;
      scrollToSystem(container, line, sheet);
    }
  }

  // Highlights parts of systems, given like the cursor position but with a
  // left and right x (a right of null reaches the edge of the page). With a
  // focus the score also scrolls, so that system is in sight.
  function highlight(container, parts, focus) {
    marks.forEach((mark) => mark.remove());
    marks = [];
    let focused = null;
    parts.forEach((part) => {
      const sheet = sheets[part.page];
      if (!sheet) {
        return;
      }
      const right = part.right === null ? sheet.left + sheet.width : part.right;
      const mark = document.createElement('div');
      mark.className = 'gob-score__mark';
      mark.style.left = ((part.left - sheet.left) / sheet.width) * 100 + '%';
      mark.style.width = (Math.max(0, right - part.left) / sheet.width) * 100 + '%';
      mark.style.top = ((part.top - sheet.top) / sheet.height) * 100 + '%';
      mark.style.height = ((part.bottom - part.top) / sheet.height) * 100 + '%';
      sheet.element.appendChild(mark);
      marks.push(mark);
      if (focus && part.page === focus.page && part.top === focus.top) {
        focused = mark;
      }
    });
    if (!focus) {
      edge = '';
      return;
    }
    const here = focus.page + ':' + focus.top;
    if (focused && here !== edge) {
      edge = here;
      scrollToSystem(container, focused, sheets[focus.page]);
    }
  }

  Drupal.gobScoreView = { show: show, clear: clear, cursor: cursor, highlight: highlight };
})(Drupal);
