#!/usr/bin/env python3
"""Build a marked LilyPond song and put it on the choir site (local DDEV only).

Usage: publicera.py "Song title" [--bara-bygg]
A song is marked with  gob = "Song title"  in the .ly file's \\header.
"""
import hashlib
import json
import math
import os
import pathlib
import re
import shutil
import struct
import subprocess
import sys
import tempfile
import wave

TOOL = pathlib.Path(__file__).resolve().parent
SITE = TOOL.parent.parent
LILY = pathlib.Path.home() / 'Web/LilyPond'
SOUNDFONT = SITE / '_import/soundfont/MuseScore_General.sf3'
PDFJS = SITE / 'web/themes/custom/gob/lib/pdfjs'
RATE = 44100
# Track name in the score -> (name on the site, General MIDI program).
VOICES = {
    'soprano1': ('Sopran 1', 73), 'soprano2': ('Sopran 2', 68),
    'alto1': ('Alt 1', 71), 'alto2': ('Alt 2', 70),
    'soprano': ('Sopran', 73), 'alto': ('Alt', 71),
    'tenor': ('Tenor', 71), 'bass': ('Bas', 70),
    'melody': ('Solist', 69),
    'band': ('Piano', 0),
}
# Every voice is brought to the same measured loudness.
LOUDNESS = -20.0
# Silence before a repeated note, as a share of a quarter note.
REPEAT_GAP = 0.16


def stop(message):
    sys.exit('Stoppat: ' + message)


def run(*command, cwd=None):
    done = subprocess.run(command, cwd=cwd, capture_output=True, text=True,
                          env={**os.environ, 'LANG': 'en_US.UTF-8', 'LC_ALL': 'en_US.UTF-8'})
    if done.returncode:
        stop(f'{command[0]} misslyckades (kod {done.returncode}):\n{(done.stdout + done.stderr)[-2000:]}')
    return done.stdout + done.stderr


def find_song(title):
    found = []
    for path in sorted(LILY.glob('verk/*/*.ly')):
        match = re.search(r'^\s*gob\s*=\s*"([^"]+)"', path.read_text(encoding='utf-8', errors='replace'), re.M)
        if match and match.group(1).casefold() == title.casefold():
            found.append((path, match.group(1)))
    if len(found) != 1:
        stop(f'{len(found)} filer har gob = "{title}". Exakt en ska ha det.')
    return found[0]


def fingerprint(source):
    """Identify the LilyPond input, to tell whether the site has this version.

    Content is compared, not file times: a git checkout changes the times.
    """
    digest = hashlib.sha256()
    for path in sorted(source.parent.glob('*.ly*')) + sorted((LILY / 'include').glob('*.ly*')):
        digest.update(path.name.encode() + b'\0' + path.read_bytes() + b'\0')
    return digest.hexdigest()


def varlen(data, i):
    value = 0
    while True:
        byte = data[i]
        i += 1
        value = (value << 7) | (byte & 127)
        if byte < 128:
            return value, i


def read_midi(path):
    """Return ticks per quarter and, per track, its name, events and bytes."""
    data = path.read_bytes()
    division = struct.unpack('>H', data[12:14])[0]
    position, tracks = 14, []
    while position < len(data):
        length = struct.unpack('>I', data[position + 4:position + 8])[0]
        chunk = bytearray(data[position:position + 8 + length])
        position += 8 + length
        i, tick, status = 8, 0, 0
        track = {'name': '', 'tempos': [], 'signatures': [], 'programs': [], 'end': 0, 'chunk': chunk}
        while i < len(chunk):
            delta, i = varlen(chunk, i)
            tick += delta
            if chunk[i] & 128:
                status = chunk[i]
                i += 1
            if status == 0xFF:
                kind = chunk[i]
                size, i = varlen(chunk, i + 1)
                body = bytes(chunk[i:i + size])
                if kind == 0x03:
                    track['name'] = body.decode('utf-8', 'replace')
                elif kind == 0x51:
                    track['tempos'].append((tick / division, 60_000_000 / int.from_bytes(body, 'big')))
                elif kind == 0x58:
                    track['signatures'].append((tick / division, body[0], 2 ** body[1]))
                i += size
            elif status in (0xF0, 0xF7):
                size, i = varlen(chunk, i)
                i += size
            else:
                if status >> 4 == 12:
                    track['programs'].append(i)
                if status >> 4 in (8, 9):
                    track['end'] = max(track['end'], tick / division)
                i += 1 if status >> 4 in (12, 13) else 2
        tracks.append(track)
    return division, tracks


def write_varlen(value):
    out = [value & 127]
    while value := value >> 7:
        out.append((value & 127) | 128)
    return bytes(reversed(out))


def separate_repeats(chunk, gap):
    """End a note a little early when the same note follows directly.

    The English horn sample has a soft attack and a long release, so repeated
    notes otherwise melt together and sound like one.
    """
    events, sounding, ended = [], {}, {}
    i, tick, status = 8, 0, 0
    while i < len(chunk):
        delta, i = varlen(chunk, i)
        tick += delta
        if chunk[i] & 128:
            status = chunk[i]
            i += 1
        start = i
        if status in (0xFF, 0xF0, 0xF7):
            size, i = varlen(chunk, i + 1 if status == 0xFF else i)
            i += size
        else:
            i += 1 if status >> 4 in (12, 13) else 2
        events.append([tick, bytes([status]) + bytes(chunk[start:i])])
        key = (status & 15, chunk[start])
        if status >> 4 == 9 and chunk[start + 1]:
            if key in ended:
                began, off = ended.pop(key)
                if tick - off[0] < gap:
                    # Short notes keep at least two thirds of their length.
                    off[0] = max(tick - gap, began + (tick - began) * 2 // 3)
            sounding[key] = tick
        elif status >> 4 in (8, 9) and key in sounding:
            ended[key] = (sounding.pop(key), events[-1])
    last = events.pop()
    events.sort(key=lambda event: event[0])
    out, previous = b'', 0
    for tick, body in events + [last]:
        out += write_varlen(tick - previous) + body
        previous = tick
    return b'MTrk' + struct.pack('>I', len(out)) + out


def seconds(quarter, tempos):
    time = 0
    for index, (start, bpm) in enumerate(tempos):
        if start >= quarter:
            break
        end = min(tempos[index + 1][0], quarter) if index + 1 < len(tempos) else quarter
        time += (end - start) * 60 / bpm
    return time


def write_clicks(path, bar_times, signatures, tempos, length):
    samples = [0.0] * int(length * RATE)
    for index, bar in enumerate(bar_times):
        quarter = bar
        stop_at = bar_times[index + 1] if index + 1 < len(bar_times) else None
        numerator, denominator = 4, 4
        for start, n, d in signatures:
            if start <= bar + 1e-6:
                numerator, denominator = n, d
        beat = 4 / denominator
        if stop_at is None:
            stop_at = bar + numerator * beat
        first_beat = True
        while quarter < stop_at - 1e-6:
            frequency, level = (1760, 0.6) if first_beat else (1175, 0.35)
            first = int(seconds(quarter, tempos) * RATE)
            for k in range(int(0.04 * RATE)):
                if first + k < len(samples):
                    samples[first + k] = level * math.sin(2 * math.pi * frequency * k / RATE) * math.exp(-k / (0.008 * RATE))
            quarter += beat
            first_beat = False
    with wave.open(str(path), 'wb') as out:
        out.setnchannels(1)
        out.setsampwidth(2)
        out.setframerate(RATE)
        out.writeframes(b''.join(struct.pack('<h', int(s * 32767)) for s in samples))


def render(midi, wav):
    # FluidSynth is sometimes terminated mid-render on this Mac, cause unknown.
    # Only a run that ends normally leaves a complete file, so try again.
    # Its own reverb and chorus are off: reverb is added with ffmpeg.
    for _ in range(12):
        done = subprocess.run(['fluidsynth', '-ni', '-q', '-R', '0', '-C', '0', '-r', str(RATE),
                               '-F', str(wav), str(SOUNDFONT), str(midi)], capture_output=True)
        if done.returncode == 0:
            return
    stop(f'fluidsynth avbröts 12 gånger i rad (kod {done.returncode}).')


def mean_volume(*arguments):
    log = run('ffmpeg', '-hide_banner', *arguments, '-f', 'null', '-')
    return float(re.findall(r'mean_volume: (-?[\d.]+)', log)[-1])


def loudness(path):
    log = run('ffmpeg', '-hide_banner', '-i', str(path), '-af', 'ebur128', '-f', 'null', '-')
    return float(re.findall(r'I:\s+(-?[\d.]+) LUFS', log)[-1])


def main():
    arguments = [a for a in sys.argv[1:] if a != '--bara-bygg']
    if len(arguments) != 1:
        stop('ange sångens titel, till exempel: publicera.py "A Thousand Miles"')
    source, title = find_song(arguments[0])
    text = source.read_text(encoding='utf-8')
    # Taken before the build, so an edit made meanwhile counts as newer.
    built_from = fingerprint(source)
    if '\\tempo' not in text:
        stop('filen saknar \\tempo.')
    if not re.search(r'^fullScore\s*=', text, re.M):
        stop('filen saknar variabeln fullScore.')

    out = SITE / '_import/publicera' / re.sub(r'\W+', '-', title.casefold())
    shutil.rmtree(out, ignore_errors=True)
    out.mkdir(parents=True)
    with tempfile.TemporaryDirectory() as temporary:
        root = pathlib.Path(temporary)
        work = root / 'verk' / 'song'
        work.mkdir(parents=True)
        (root / 'include').symlink_to(LILY / 'include')
        for part in source.parent.glob('*.ly*'):
            shutil.copy(part, work)

        # The PDF and MIDI the members get, without links to local files.
        clean = root / 'clean'
        (clean / 'pdf').mkdir(parents=True)
        (clean / 'midi').mkdir()
        run('lilypond', '-dno-point-and-click', '-o', f'{clean}/', str(work / source.name), cwd=work)

        # A second build, only for measuring: with links, and with the song
        # written out once more in the order it is played.
        mapped = root / 'mapped'
        (mapped / 'pdf').mkdir(parents=True)
        (mapped / 'midi').mkdir()
        (work / 'score.ly').write_text(
            text.replace('\\pointAndClickOff', '') +
            '\n\\book { \\bookOutputName "played" \\score {\n'
            "  \\removeWithTag #'print \\unfoldRepeats \\fullScore \\layout { } } }\n",
            encoding='utf-8')
        run('lilypond', '-dpoint-and-click', f'-dinclude-settings={TOOL / "engrave.ily"}',
            '-o', f'{mapped}/', str(work / 'score.ly'), cwd=work)
        logs = list(root.rglob('moments.txt'))
        if not logs:
            stop('LilyPond skrev ingen tidslogg.')

        pdfs = sorted((clean / 'pdf').glob('*.pdf'))
        if len(pdfs) != 1:
            stop(f'väntade en pdf, fick {len(pdfs)}.')
        stem = pdfs[0].stem
        full = clean / 'midi' / f'{stem}.midi'
        if not full.exists():
            stop(f'hittar ingen midi för hela satsen ({full.name}).')
        division, tracks = read_midi(full)
        tempos = sorted(t for track in tracks for t in track['tempos']) or stop('midin saknar tempo.')
        signatures = sorted(s for track in tracks for s in track['signatures'])
        parts = {}
        for track in tracks:
            for key in VOICES:
                if re.search(rf'(^|[^a-z]){key}($|[^a-z0-9])', track['name'].lower()) and track['end']:
                    parts[key] = track
        if len(parts) < 2:
            stop('hittar inte stämmorna i midin: ' + ', '.join(t['name'] for t in tracks))
        # The band may stop long before the singers, so its length says nothing.
        ends = {VOICES[k][0]: t['end'] for k, t in parts.items() if k != 'band'}
        if max(ends.values()) - min(ends.values()) > 4:
            stop(f'stämmorna är olika långa (i fjärdedelar): {ends}. Saknas en repris i någon stämma?')
        length = seconds(max(t['end'] for t in parts.values()), tempos) + 2

        timing = out / f'{stem}.takt.json'
        (root / 'tempos.json').write_text(json.dumps(tempos))
        report = run('node', str(TOOL / 'map.mjs'), str(PDFJS), str(mapped / 'pdf' / f'{stem}.pdf'),
                     str(logs[0]), str(root / 'tempos.json'), str(timing))
        print(next(line for line in report.splitlines() if 'takter' in line))
        shutil.copy(pdfs[0], out / f'{stem}.pdf')

        hall = root / 'hall.wav'
        run('ffmpeg', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i',
            'anoisesrc=d=1.8:c=pink:r=44100:a=0.5:seed=7', '-af',
            'afade=t=out:st=0:d=1.8:curve=exp,highpass=f=200,lowpass=f=6000,adelay=25', str(hall))
        dry = 'pan=mono|c0=0.5*c0+0.5*c1,volume=16dB,aformat=sample_fmts=fltp'
        files = [f'{stem}.pdf', timing.name]
        gain = None
        for key, (name, program) in VOICES.items():
            if key not in parts:
                continue
            # Only this voice, plus the track that carries the tempo.
            chunk = bytearray(parts[key]['chunk'])
            for position in parts[key]['programs']:
                chunk[position] = program
            if key == 'melody':
                chunk = separate_repeats(chunk, round(division * REPEAT_GAP))
            solo = root / f'{key}.mid'
            header = b'MThd' + struct.pack('>IHHH', 6, 1, 2, division)
            solo.write_bytes(header + bytes(tracks[0]['chunk']) + bytes(chunk))
            wav = root / f'{key}.wav'
            render(solo, wav)
            if gain is None:
                # Reverb level relative to the dry sound, measured once.
                wet = mean_volume('-i', str(wav), '-i', str(hall), '-filter_complex',
                                  f'[0:a]{dry}[send];[send][1:a]afir=dry=1:wet=1:irnorm=2,volume=-40dB,volumedetect') + 40
                gain = round(-28.0 - wet, 1)
            mixed = root / f'{key}-mixed.wav'
            run('ffmpeg', '-loglevel', 'error', '-y', '-i', str(wav), '-i', str(hall), '-filter_complex',
                f'[0:a]{dry},asplit[dry][send];[send][1:a]afir=dry=1:wet=1:irnorm=2,volume={gain}dB[wet];'
                '[dry][wet]amix=inputs=2:weights=1 1:normalize=0',
                '-t', f'{length:.3f}', '-ac', '1', '-c:a', 'pcm_f32le', str(mixed))
            mp3 = out / f'{title} {name}.mp3'
            run('ffmpeg', '-loglevel', 'error', '-y', '-i', str(mixed), '-af',
                f'volume={LOUDNESS - loudness(mixed):.2f}dB,alimiter=limit=0.95:level=false',
                '-ac', '1', '-b:a', '128k', str(mp3))
            # The site lists the audio in file order; the soloist goes first.
            files.insert(2 if key == 'melody' else len(files), mp3.name)

        last_score = max(int(line.split('\t')[1]) for line in logs[0].read_text().splitlines())
        bar_quarters = sorted({float(f[3]) * 4 for f in (l.split('\t') for l in logs[0].read_text().splitlines())
                               if f[0] == 'B' and int(f[1]) == last_score})
        bar_quarters = [q for q in bar_quarters if q < max(ends.values())]
        click = root / 'click.wav'
        write_clicks(click, bar_quarters, signatures, tempos, length)
        metronome = out / f'{title} Metronom.mp3'
        run('ffmpeg', '-loglevel', 'error', '-y', '-i', str(click), '-ac', '1', '-b:a', '128k', str(metronome))
        files.append(metronome.name)

    (out / 'manifest.json').write_text(json.dumps({'title': title, 'files': files, 'source': built_from},
                                             ensure_ascii=False))
    print(f'Byggt: {len(parts)} stämmor och metronom, {length:.0f} sekunder, tempo {tempos[0][1]:.0f}.')
    if '--bara-bygg' in sys.argv:
        print(f'Filerna ligger i {out}')
        return
    # The database can be restored; replaced files can be fetched from the live site.
    run('ddev', 'snapshot', cwd=SITE)
    inside = '/var/www/html/' + str(out.relative_to(SITE))
    print(run('ddev', 'drush', 'php:script', str((TOOL / 'upload.php').relative_to(SITE)), '--', inside, cwd=SITE).strip())


if __name__ == '__main__':
    main()
