// Turns the point-and-click links of a PDF and the engraver log into the
// timing file the player reads: {bpm, bars, steps} in seconds and PDF points.
import fs from 'node:fs';
import { createRequire } from 'node:module';

const [libDir, pdfPath, logPath, temposPath, outPath] = process.argv.slice(2);
const pdfjs = createRequire(import.meta.url)(libDir + '/pdf.min.js');
pdfjs.GlobalWorkerOptions.workerSrc = libDir + '/pdf.worker.min.js';

const log = fs.readFileSync(logPath, 'utf8').trim().split('\n').map((line) => {
  const [kind, score, where, moment] = line.split('\t');
  return { kind, score: Number(score), where, moment: Number(moment) };
});
// The last score is the unfolded one that was appended: it gives playing order.
const played = Math.max(...log.map((e) => e.score));

// Where on the pages each place in the source was printed.
const places = new Map();
const pdf = await pdfjs.getDocument({ data: new Uint8Array(fs.readFileSync(pdfPath)) }).promise;
for (let number = 1; number <= pdf.numPages; number++) {
  const page = await pdf.getPage(number);
  const height = page.getViewport({ scale: 1 }).height;
  for (const link of await page.getAnnotations()) {
    const match = /([^/]+):(\d+):(\d+):\d+$/.exec(decodeURI(link.unsafeUrl || link.url || ''));
    if (!match) continue;
    const key = match.slice(1, 4).join(':');
    const [x1, y1, x2, y2] = link.rect;
    if (!places.has(key)) places.set(key, []);
    places.get(key).push({ page: number - 1, x: (x1 + x2) / 2, top: height - y2, bottom: height - y1 });
  }
}

// Systems are found in written order: a new one starts when x jumps back.
// Only the first score is followed: extra staves printed after the song (a
// second verse, say) would otherwise pull the line to the last page.
const main = Math.min(...log.map((e) => e.score));
const written = [];
const seen = new Set();
for (const e of log) {
  if (e.kind !== 'N' || e.score !== main) continue;
  for (const p of places.get(e.where) || []) {
    if (!seen.has(p)) {
      seen.add(p);
      written.push({ score: e.score, moment: e.moment, p });
    }
  }
}
written.sort((a, b) => a.score - b.score || a.moment - b.moment || a.p.x - b.p.x);
let system = null;
let lastX = 0;
let lastMoment = -1;
for (const n of written) {
  // Notes sounding together may be offset sideways without starting a line.
  if (!system || n.score !== system.score || n.p.page !== system.page || (n.moment !== lastMoment && n.p.x < lastX)) {
    system = { score: n.score, page: n.p.page, top: n.p.top, bottom: n.p.bottom };
  }
  system.top = Math.min(system.top, n.p.top);
  system.bottom = Math.max(system.bottom, n.p.bottom);
  n.p.system = system;
  lastX = n.p.x;
  lastMoment = n.moment;
}

const tempos = JSON.parse(fs.readFileSync(temposPath, 'utf8'));
const seconds = (moment) => {
  const quarter = moment * 4;
  let time = 0;
  for (let i = 0; i < tempos.length && tempos[i][0] < quarter; i++) {
    const end = i + 1 < tempos.length ? Math.min(tempos[i + 1][0], quarter) : quarter;
    time += (end - tempos[i][0]) * 60 / tempos[i][1];
  }
  return Math.round(time * 100) / 100;
};

const moments = new Map();
for (const e of log) {
  if (e.kind !== 'N' || e.score !== played) continue;
  for (const p of places.get(e.where) || []) {
    if (!p.system) continue;
    if (!moments.has(e.moment)) moments.set(e.moment, []);
    moments.get(e.moment).push(p);
  }
}
const round = (v) => Math.round(v * 100) / 100;
const steps = [...moments.keys()].sort((a, b) => a - b).map((moment) => {
  // Voices can be printed in different places: follow the line most are on.
  const found = moments.get(moment);
  const count = (s) => found.filter((p) => p.system === s).length;
  const best = found.reduce((a, b) => (count(b.system) > count(a.system) ? b : a)).system;
  const x = Math.min(...found.filter((p) => p.system === best).map((p) => p.x));
  return { t: seconds(moment), page: best.page, x: round(x), top: round(best.top - 8), bottom: round(best.bottom + 8) };
});
const bars = [...new Set(log.filter((e) => e.kind === 'B' && e.score === played).map((e) => e.moment))]
  .sort((a, b) => a - b).map(seconds);

fs.writeFileSync(outPath, JSON.stringify({ bpm: Math.round(tempos[0][1]), bars, steps }));
console.log(`${bars.length} takter, ${steps.length} steg, linjen slutar vid ${steps.at(-1).t} s`);
