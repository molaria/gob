/**
 * @file
 * Voice-part mixer popup for the note register.
 *
 * Every song button carries its sheet music and its playlist as JSON
 * (label + url per audio file, in node field order). The mixer plays all parts in sync
 * through Web Audio so a member can raise her own voice part and
 * lower the others. One shared <dialog> is built on first use.
 *
 * Web Audio is started from the play click, which satisfies the
 * autoplay policies on iOS and Android.
 *
 * The mixed output is routed into a hidden <audio> element (through a
 * MediaStreamAudioDestinationNode) so mobile browsers treat playback as
 * real media: audible with the iPhone silent switch on, kept alive when
 * the screen locks, and shown on the lock screen via Media Session.
 * Without MediaStream support the output goes straight to the speakers.
 */
(function (Drupal, once) {
  'use strict';

  let ctx = null;
  let dialog = null;
  let streamDest = null; // MediaStreamAudioDestinationNode, or null
  let audioEl = null; // hidden <audio> playing streamDest's stream
  let masterGain = null; // headroom stage shared by all parts
  let limiter = null; // DynamicsCompressorNode acting as peak limiter
  let directOutput = false; // true when the stream route failed or is unavailable
  let stretch = null; // Promise of the pitch shifter, loaded on first tempo change
  let shifter = null; // the loaded pitch shifter node
  let tempo = 100; // percent of the recorded tempo
  let baseBpm = null; // the recorded tempo, when the timing file states it
  let shownScore = null; // url of the score whose timing is wanted
  let timing = null; // where each moment of the shown score is, or null
  let current = null; // { tracks, buffers, gains, sources, startedAt, offset, playing, raf, duration, solo }

  function formatTime(seconds) {
    const s = Math.max(0, Math.floor(seconds));
    return Math.floor(s / 60) + '.' + String(s % 60).padStart(2, '0');
  }

  function buildDialog() {
    dialog = document.createElement('dialog');
    dialog.className = 'gob-player';
    dialog.innerHTML =
      '<div class="gob-player__head">' +
      '  <h2 class="gob-player__title"></h2>' +
      '  <a class="gob-player__download">Ladda ner</a>' +
      '  <button type="button" class="gob-player__close">Stäng</button>' +
      '</div>' +
      '<div class="gob-player__scores"></div>' +
      '<div class="gob-player__status" hidden></div>' +
      '<div class="gob-player__master" hidden>' +
      '  <button type="button" class="gob-player__play" aria-label="Spela">' +
      '    <svg class="gob-player__icon-play" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>' +
      '    <svg class="gob-player__icon-pause" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" hidden><path d="M7 5h4v14H7zM13 5h4v14h-4z"/></svg>' +
      '  </button>' +
      '  <input class="gob-player__progress" type="range" min="0" max="1000" value="0" aria-label="Position i låten">' +
      '  <span class="gob-player__time">0.00 / 0.00</span>' +
      '  <button type="button" class="gob-player__parts" aria-expanded="false">Stämmor</button>' +
      '</div>' +
      '<div class="gob-player__tracks"></div>' +
      // Right after the parts: the metronome is the last of them.
      '<div class="gob-player__tempo" hidden>' +
      '  <span class="gob-player__tempo-value">Tempo</span>' +
      '  <span class="gob-player__tempo-scale">' +
      '    <input class="gob-player__tempo-slider" type="range" min="60" max="130" step="5" value="100" aria-label="Tempo i procent">' +
      '    <span class="gob-player__tempo-normal" aria-hidden="true">100 %</span>' +
      '  </span>' +
      '</div>' +
      '<div class="gob-score"></div>';
    document.body.appendChild(dialog);

    dialog.querySelector('.gob-player__close').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
      clearScore();
      stopAll();
    });
    dialog.querySelector('.gob-player__parts').addEventListener('click', (e) => {
      const shown = dialog.classList.toggle('gob-player--parts');
      e.currentTarget.setAttribute('aria-expanded', shown ? 'true' : 'false');
    });
    // Click on the backdrop closes too - the dialog itself covers the
    // inner surface, so a click landing on the dialog element is a
    // click outside it.
    dialog.addEventListener('click', (e) => {
      if (e.target === dialog && !dialog.classList.contains('gob-player--score')) {
        dialog.close();
      }
    });

    const slider = dialog.querySelector('.gob-player__tempo-slider');
    // The value follows the finger; the sound changes when it is let go.
    slider.addEventListener('input', () => {
      dialog.querySelector('.gob-player__tempo-value').textContent = tempoText(Number(slider.value));
    });
    slider.addEventListener('change', () => setTempo(Number(slider.value)));
    dialog.querySelector('.gob-player__play').addEventListener('click', togglePlay);
    dialog.querySelector('.gob-player__progress').addEventListener('input', (e) => {
      if (!current || !current.duration) {
        return;
      }
      seek((e.target.value / 1000) * current.duration);
    });
  }

  function stopSources() {
    if (current && current.sources) {
      current.sources.forEach((s) => {
        // Detach first: stop() fires "ended" too, and only a natural
        // end of the song may be treated as one.
        s.onended = null;
        try { s.stop(); } catch (e) { /* already stopped */ }
      });
      current.sources = null;
    }
  }

  function stopAll() {
    stopSources();
    if (current) {
      cancelAnimationFrame(current.raf);
      current.playing = false;
      current = null;
    }
    if (audioEl) {
      audioEl.pause();
    }
    clearMediaSession();
    if (ctx && ctx.state === 'running') {
      ctx.suspend();
    }
  }

  // Where the gain nodes send their sound.
  function outputNode() {
    return streamDest && !directOutput ? streamDest : ctx.destination;
  }

  // Safety net: if the <audio> element refuses to play, the stream route
  // would be silent, so send the sound straight to the speakers instead.
  function fallBackToDirectOutput() {
    directOutput = true;
    if (limiter) {
      limiter.disconnect();
      limiter.connect(ctx.destination);
    }
  }

  function startAudioElement() {
    if (!audioEl) {
      return;
    }
    const result = audioEl.play();
    if (result && result.catch) {
      result.catch(fallBackToDirectOutput);
    }
  }

  // One-time setup of the audio context and the media route.
  function ensureContext() {
    if (ctx) {
      return;
    }
    ctx = new (window.AudioContext || window.webkitAudioContext)();

    // Make iOS treat the page as media playback, not ambient sound.
    if (navigator.audioSession) {
      try { navigator.audioSession.type = 'playback'; } catch (e) { /* unsupported value */ }
    }

    if (ctx.createMediaStreamDestination) {
      streamDest = ctx.createMediaStreamDestination();
      audioEl = document.createElement('audio');
      audioEl.hidden = true;
      audioEl.playsInline = true;
      audioEl.srcObject = streamDest.stream;
      document.body.appendChild(audioEl);
      // The system (lock screen, headset button) can pause the element.
      audioEl.addEventListener('pause', () => {
        if (current && current.playing) {
          pausePlayback();
        }
      });
    }
    else {
      directOutput = true;
    }

    // Shared output bus: parts -> master (headroom) -> limiter -> output.
    // Summing many full-level parts exceeds 0 dBFS and clips hard, which
    // is heard as distortion. The master gain leaves headroom and the
    // compressor, set up as a fast limiter, catches any peaks that remain.
    masterGain = ctx.createGain();
    limiter = ctx.createDynamicsCompressor();
    limiter.threshold.value = -3;
    limiter.knee.value = 0;
    limiter.ratio.value = 20;
    limiter.attack.value = 0.003;
    limiter.release.value = 0.25;
    masterGain.connect(limiter);
    limiter.connect(outputNode());

    ctx.addEventListener('statechange', checkRunning);
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible' && current && current.duration) {
        updateProgress(position());
        checkRunning();
      }
    });

    if ('mediaSession' in navigator) {
      const session = navigator.mediaSession;
      const handlers = {
        play: play,
        pause: pausePlayback,
        seekto: (d) => { if (current && current.duration && d.seekTime != null) { seek(d.seekTime); } },
        seekbackward: (d) => { if (current && current.duration) { seek(Math.max(0, position() - (d.seekOffset || 10))); } },
        seekforward: (d) => { if (current && current.duration) { seek(Math.min(current.duration, position() + (d.seekOffset || 10))); } },
      };
      Object.keys(handlers).forEach((action) => {
        try { session.setActionHandler(action, handlers[action]); } catch (e) { /* action unsupported */ }
      });
    }
  }

  function clearMediaSession() {
    if (!('mediaSession' in navigator)) {
      return;
    }
    try {
      navigator.mediaSession.playbackState = 'none';
      navigator.mediaSession.metadata = null;
    } catch (e) { /* ignore */ }
  }

  function updateMediaSession() {
    if (!('mediaSession' in navigator) || !current || !current.duration) {
      return;
    }
    const session = navigator.mediaSession;
    try {
      session.playbackState = current.playing ? 'playing' : 'paused';
      session.setPositionState({
        duration: current.duration,
        playbackRate: tempo / 100,
        position: Math.min(Math.max(position(), 0), current.duration),
      });
    } catch (e) { /* position state unsupported */ }
  }

  // The system pauses the context during calls, Siri and screen lock.
  // If playback should be running but is not, try to resume, and if that
  // fails show the paused state so the UI never claims it is playing.
  function checkRunning() {
    if (!current || !current.playing) {
      return;
    }
    if (ctx.state === 'running') {
      if (audioEl && audioEl.paused) {
        startAudioElement();
      }
      return;
    }
    const giveUp = () => {
      if (current && current.playing && ctx.state !== 'running') {
        pausePlayback();
      }
    };
    // resume() may stay pending during an interruption, so do not wait for it.
    ctx.resume().then(() => { if (ctx.state !== 'running') { giveUp(); } }, giveUp);
    setTimeout(giveUp, 1500);
  }

  function effectiveGain(i) {
    const t = current.tracks[i];
    const soloActive = current.solo.some(Boolean);
    if (t.muted || (soloActive && !current.solo[i])) {
      return 0;
    }
    return t.volume;
  }

  function applyGains() {
    current.tracks.forEach((t, i) => {
      current.gains[i].gain.value = effectiveGain(i);
      const row = current.rows[i];
      row.classList.toggle('is-muted', effectiveGain(i) === 0);
      row.querySelector('.gob-player__mute').classList.toggle('is-on', t.muted);
      row.querySelector('.gob-player__solo').classList.toggle('is-on', current.solo[i]);
    });
  }

  // Tempo is changed by playing the parts faster or slower, which also moves
  // the pitch. A pitch shifter on the mixed sound moves it back.
  const TEMPO_MIN = 60;
  const TEMPO_MAX = 130;

  function loadShifter() {
    if (!stretch) {
      const base = (window.drupalSettings && window.drupalSettings.path && window.drupalSettings.path.baseUrl) || '/';
      const url = new URL(base + 'themes/custom/gob/lib/signalsmith/signalsmith-stretch.js?v=1.3.2', window.location.href).href;
      stretch = import(url)
        .then((module) => module.default(ctx))
        .then((node) => {
          node.connect(limiter);
          shifter = node;
          return node;
        });
      // A failed download should be retried on the next attempt.
      stretch.catch(() => { stretch = null; });
    }
    return stretch;
  }

  // At 100 % the shifter is bypassed, so the sound is untouched.
  function routeSound() {
    masterGain.disconnect();
    if (tempo !== 100 && shifter) {
      masterGain.connect(shifter);
      shifter.schedule({ active: true, semitones: -12 * Math.log2(tempo / 100) });
    }
    else {
      masterGain.connect(limiter);
      if (shifter) {
        shifter.schedule({ active: false });
      }
    }
  }

  // BPM can only be told for songs whose tempo is known from the score.
  function tempoText(percent) {
    const first = baseBpm ? Math.round(baseBpm * percent / 100) + ' BPM' : 'Tempo';
    return first + '\n' + percent + ' %';
  }

  function showTempo() {
    dialog.querySelector('.gob-player__tempo-value').textContent = tempoText(tempo);
    dialog.querySelector('.gob-player__tempo-slider').value = tempo;
  }

  async function setTempo(value) {
    const wanted = Math.min(TEMPO_MAX, Math.max(TEMPO_MIN, value));
    const state = current;
    if (!state || !state.buffers) {
      return;
    }
    if (wanted !== 100 && !shifter) {
      try {
        await loadShifter();
      }
      catch (error) {
        dialog.querySelector('.gob-player__tempo-value').textContent = 'Tempot kan inte ändras här';
        return;
      }
      if (current !== state) {
        return;
      }
    }
    // Read the position at the old tempo before changing it.
    const pos = position();
    tempo = wanted;
    showTempo();
    routeSound();
    seek(pos);
  }

  function startSources(offset) {
    stopSources();
    current.sources = current.buffers.map((buffer, i) => {
      const src = ctx.createBufferSource();
      src.buffer = buffer;
      src.playbackRate.value = tempo / 100;
      src.connect(current.gains[i]);
      return src;
    });
    const when = ctx.currentTime + 0.05;
    current.sources.forEach((s) => s.start(when, offset));
    current.startedAt = when - offset / (tempo / 100);

    // Song end is detected from the longest source, not from the
    // animation loop, which does not run while the screen is off.
    const sources = current.sources;
    let longest = 0;
    current.buffers.forEach((b, i) => {
      if (b.duration > current.buffers[longest].duration) {
        longest = i;
      }
    });
    sources[longest].onended = () => {
      if (current && current.sources === sources && current.playing) {
        songEnded();
      }
    };
  }

  function songEnded() {
    cancelAnimationFrame(current.raf);
    current.playing = false;
    current.offset = 0;
    stopSources();
    if (audioEl) {
      audioEl.pause();
    }
    updateProgress(0);
    setPlayIcon(false);
    updateMediaSession();
  }

  function position() {
    if (!current) {
      return 0;
    }
    return current.playing ? Math.min(Math.max(0, (ctx.currentTime - current.startedAt) * (tempo / 100)), current.duration) : current.offset;
  }

  function tick() {
    if (!current || !current.playing) {
      return;
    }
    // Drawing only; the end of the song is handled by onended.
    updateProgress(position());
    current.raf = requestAnimationFrame(tick);
  }

  function updateProgress(pos) {
    moveCursor(pos);
    dialog.querySelector('.gob-player__progress').value = current.duration ? Math.round((pos / current.duration) * 1000) : 0;
    dialog.querySelector('.gob-player__time').textContent = formatTime(pos) + ' / ' + formatTime(current.duration);
  }

  function setPlayIcon(playing) {
    dialog.querySelector('.gob-player__icon-play').hidden = playing;
    dialog.querySelector('.gob-player__icon-pause').hidden = !playing;
    dialog.querySelector('.gob-player__play').setAttribute('aria-label', playing ? 'Pausa' : 'Spela');
  }

  function play() {
    if (!current || !current.buffers || current.playing) {
      return;
    }
    if (ctx.state !== 'running') {
      ctx.resume();
    }
    // Must run inside the user gesture (button or media key).
    startAudioElement();
    if (current.offset >= current.duration) {
      current.offset = 0;
    }
    startSources(current.offset);
    current.playing = true;
    tick();
    setPlayIcon(true);
    updateMediaSession();
  }

  function pausePlayback() {
    if (!current || !current.playing) {
      return;
    }
    // ctx.currentTime stands still while the system has paused the
    // context, so this is also the right position after an interruption.
    current.offset = position();
    current.playing = false;
    stopSources();
    cancelAnimationFrame(current.raf);
    if (audioEl) {
      audioEl.pause();
    }
    setPlayIcon(false);
    updateMediaSession();
  }

  function togglePlay() {
    if (!current || !current.buffers) {
      return;
    }
    if (current.playing) {
      pausePlayback();
    }
    else {
      play();
    }
  }

  function seek(pos) {
    if (current.playing) {
      startSources(pos);
    }
    else {
      current.offset = pos;
    }
    updateProgress(pos);
    updateMediaSession();
  }

  function buildTrackRows(tracks) {
    const wrap = dialog.querySelector('.gob-player__tracks');
    wrap.innerHTML = '';
    return tracks.map((track, i) => {
      const row = document.createElement('div');
      row.className = 'gob-player__track';
      row.innerHTML =
        '<span class="gob-player__name"></span>' +
        '<input class="gob-player__volume" type="range" min="0" max="120" value="80" aria-label="Volym">' +
        '<span class="gob-player__buttons">' +
        '  <button type="button" class="gob-player__mute">Tyst</button>' +
        '  <button type="button" class="gob-player__solo">Solo</button>' +
        '</span>';
      row.querySelector('.gob-player__name').textContent = track.label;
      if (track.label === 'Metronom') {
        row.classList.add('gob-player__track--metronome');
      }
      row.querySelector('.gob-player__volume').setAttribute('aria-label', 'Volym för ' + track.label);
      row.querySelector('.gob-player__volume').addEventListener('input', (e) => {
        current.tracks[i].volume = e.target.value / 100;
        applyGains();
      });
      row.querySelector('.gob-player__mute').addEventListener('click', () => {
        current.tracks[i].muted = !current.tracks[i].muted;
        applyGains();
      });
      row.querySelector('.gob-player__solo').addEventListener('click', () => {
        current.solo[i] = !current.solo[i];
        applyGains();
      });
      wrap.appendChild(row);
      return row;
    });
  }

  // The score fills the screen while the transport stays at the bottom, so
  // the music is never interrupted.
  function showScore(score) {
    const link = dialog.querySelector('.gob-player__download');
    link.href = score.url;
    link.download = decodeURIComponent(score.url.split('/').pop().split('?')[0]);
    dialog.querySelectorAll('.gob-player__score').forEach((button) => {
      button.setAttribute('aria-pressed', button.dataset.url === score.url ? 'true' : 'false');
    });
    Drupal.gobScoreView.show(dialog.querySelector('.gob-score'), score.url);
    loadTiming(score);
  }

  // Scores built from LilyPond come with a file telling where each moment is.
  async function loadTiming(score) {
    timing = null;
    if (!score.map) {
      return;
    }
    const wanted = score.url;
    shownScore = wanted;
    try {
      const response = await fetch(score.map, { credentials: 'same-origin' });
      const data = response.ok ? await response.json() : null;
      if (shownScore === wanted && data) {
        timing = data.steps;
        baseBpm = data.bpm;
        showTempo();
      }
    }
    catch (error) {
      // Without the file there is simply no cursor.
    }
  }

  // The last step that has started, glided towards the next one on the line.
  function moveCursor(pos) {
    if (!timing || !timing.length) {
      return;
    }
    let low = 0;
    let high = timing.length - 1;
    while (low < high) {
      const middle = Math.ceil((low + high) / 2);
      if (timing[middle].t <= pos) {
        low = middle;
      }
      else {
        high = middle - 1;
      }
    }
    const step = timing[low];
    const next = timing[low + 1];
    let x = step.x;
    if (next && next.page === step.page && next.top === step.top && next.t > step.t) {
      x += (next.x - step.x) * Math.min(1, Math.max(0, (pos - step.t) / (next.t - step.t)));
    }
    Drupal.gobScoreView.cursor(dialog.querySelector('.gob-score'), { page: step.page, x: x, top: step.top, bottom: step.bottom });
  }

  function clearScore() {
    timing = null;
    baseBpm = null;
    shownScore = null;
    dialog.classList.remove('gob-player--score', 'gob-player--parts');
    dialog.querySelector('.gob-player__parts').setAttribute('aria-expanded', 'false');
    dialog.querySelector('.gob-player__scores').innerHTML = '';
    Drupal.gobScoreView.clear(dialog.querySelector('.gob-score'));
  }

  // Choices are only needed when a song has several scores.
  function buildScoreButtons(scores) {
    if (scores.length < 2) {
      return;
    }
    const wrap = dialog.querySelector('.gob-player__scores');
    scores.forEach((score) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'gob-player__score';
      button.dataset.url = score.url;
      // Drupal appends _0, _1 to re-uploaded files; members need not see it.
      button.textContent = (score.voice || '').replace(/_\d+$/, '') || 'Noter';
      button.addEventListener('click', () => showScore(score));
      wrap.appendChild(button);
    });
  }

  async function open(title, tracks, scores, maps) {
    // A timing file belongs to the score with the same file name.
    scores.forEach((score) => {
      const name = decodeURIComponent(score.url.split('/').pop().split('?')[0]).replace(/\.pdf$/i, '');
      score.map = tracks.length ? maps[name + '.takt'] : undefined;
    });
    if (!dialog) {
      buildDialog();
    }
    // A song with only sheet music needs no audio setup.
    if (tracks.length) {
      ensureContext();
    }

    stopAll();
    tempo = 100;
    if (masterGain) {
      routeSound();
    }
    dialog.querySelector('.gob-player__title').textContent = title;
    const status = dialog.querySelector('.gob-player__status');
    const master = dialog.querySelector('.gob-player__master');
    status.hidden = !tracks.length;
    master.hidden = true;
    const tempoBox = dialog.querySelector('.gob-player__tempo');
    tempoBox.hidden = true;
    // Back to its own place before the track rows are thrown away.
    dialog.querySelector('.gob-player__tracks').after(tempoBox);
    status.textContent = 'Hämtar ljudfiler ...';
    dialog.querySelector('.gob-player__tracks').innerHTML = '';
    clearScore();
    buildScoreButtons(scores);
    dialog.classList.toggle('gob-player--score', scores.length > 0);
    dialog.showModal();
    // After showModal: the pages are drawn to the width of the open dialog.
    if (scores.length) {
      showScore(scores[0]);
    }
    if (!tracks.length) {
      return;
    }

    const state = {
      tracks: tracks.map((t) => ({ label: t.label, muted: false, volume: 0.8 })),
      solo: tracks.map(() => false),
      buffers: null,
      sources: null,
      offset: 0,
      playing: false,
      duration: 0,
    };
    current = state;

    try {
      let loaded = 0;
      const buffers = await Promise.all(tracks.map(async (track) => {
        const response = await fetch(track.url, { credentials: 'same-origin' });
        if (!response.ok) {
          throw new Error(track.label);
        }
        const data = await response.arrayBuffer();
        loaded++;
        if (current === state) {
          status.textContent = 'Hämtar ljudfiler ... ' + loaded + ' av ' + tracks.length;
        }
        return ctx.decodeAudioData(data);
      }));

      // The dialog may have been closed or reopened while loading.
      if (current !== state) {
        return;
      }

      state.buffers = buffers;
      state.duration = Math.max(...buffers.map((b) => b.duration));
      // Uncorrelated parts add roughly by power, so scale by 1/sqrt(n).
      masterGain.gain.value = Math.min(1, 1 / Math.sqrt(buffers.length));
      state.gains = buffers.map(() => {
        const gain = ctx.createGain();
        gain.connect(masterGain);
        return gain;
      });
      state.rows = buildTrackRows(state.tracks);
      // The tempo slider belongs to the metronome, when there is one.
      const metronome = dialog.querySelector('.gob-player__track--metronome');
      if (metronome) {
        metronome.appendChild(dialog.querySelector('.gob-player__tempo'));
      }
      applyGains();

      if ('mediaSession' in navigator && window.MediaMetadata) {
        navigator.mediaSession.metadata = new MediaMetadata({ title: title, artist: 'Gott och Blandat' });
      }

      status.hidden = true;
      master.hidden = false;
      dialog.querySelector('.gob-player__tempo').hidden = false;
      showTempo();
      updateProgress(0);
      setPlayIcon(false);
    }
    catch (error) {
      if (current === state) {
        status.textContent = 'Ljudfilen för ' + error.message + ' kunde inte hämtas. Prova igen senare.';
      }
    }
  }

  Drupal.behaviors.gobPlayer = {
    attach(context) {
      once('gob-player', '.note-row__listen', context).forEach((button) => {
        button.addEventListener('click', () => {
          open(button.dataset.playerTitle, JSON.parse(button.dataset.playerTracks), JSON.parse(button.dataset.playerScores || '[]'), JSON.parse(button.dataset.playerMaps || '{}'));
        });
      });
    },
  };
})(Drupal, once);
