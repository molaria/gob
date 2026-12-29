# PDF.js

Mozilla's PDF renderer, used to show sheet music inside the mixer (iPhone
Safari only shows the first page of an embedded PDF).

- Version: 6.5.438, legacy build (for older phones)
- Source: npm package `pdfjs-dist`, unchanged apart from the file names
- `pdf.min.mjs` and `pdf.worker.min.mjs` are renamed to `.js`, so the web
  server sends them with a JavaScript MIME type without extra configuration
- To update: `npm pack pdfjs-dist@<version>` and copy the same files
