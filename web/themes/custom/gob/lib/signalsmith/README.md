# Signalsmith Stretch

Pitch shifter (WASM in an AudioWorklet), used by the player to keep the
pitch when the tempo is changed.

- Version: 1.3.2, license MIT (as stated in the package's package.json;
  the package ships no license file)
- Source: npm package `signalsmith-stretch`,
  https://signalsmith-audio.co.uk/code/stretch.git
- `SignalsmithStretch.mjs` is renamed to `signalsmith-stretch.js`, otherwise
  unchanged, so the web server sends it with a JavaScript MIME type
- To update: `npm pack signalsmith-stretch@<version>` and copy the same file
