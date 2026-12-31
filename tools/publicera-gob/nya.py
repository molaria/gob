#!/usr/bin/env python3
"""Build and upload the marked songs that have changed since they were published.

Usage: nya.py [--visa]     --visa only lists them, nothing is built or sent.

With GOB_TEST set the local DDEV site is asked and nothing is sent.
"""
import json
import os
import pathlib
import re
import subprocess
import sys

TOOL = pathlib.Path(__file__).resolve().parent
sys.path.insert(0, str(TOOL))
from publicera import LILY, SITE, fingerprint, stop  # noqa: E402

HOST = os.environ.get('SERVER_HOST', 'e-pro.se')
PORT = os.environ.get('SERVER_PORT', '22')
READ = 'state:get gob_publicera.sources --format=json'


def marked_songs():
    songs = {}
    for path in sorted(LILY.glob('verk/*/*.ly')):
        match = re.search(r'^\s*gob\s*=\s*"([^"]+)"', path.read_text(encoding='utf-8', errors='replace'), re.M)
        if not match:
            continue
        title = match.group(1)
        if title.casefold() in (t.casefold() for t in songs):
            stop(f'flera filer har gob = "{title}". Bara en får ha det.')
        songs[title] = path
    return songs


def published():
    """Fingerprints of the versions the site has, by lower case title."""
    if os.environ.get('GOB_TEST'):
        command = ['ddev', 'drush', *READ.split()]
    else:
        # The deploy user may read the site without a sudo password.
        command = ['ssh', '-p', PORT, f'deploy@{HOST}',
                   f'cd /var/www/gob.betelkyrkan.se && vendor/bin/drush {READ}']
    done = subprocess.run(command, cwd=SITE, capture_output=True, text=True)
    if done.returncode:
        stop('kunde inte läsa av sajten:\n' + done.stderr[-1000:])
    data = json.loads(done.stdout.strip() or 'null') or {}
    # drush wraps the value in the key name.
    return data.get('gob_publicera.sources', data) or {}


def main():
    if sys.argv[1:] not in ([], ['--visa']):
        stop('använd: nya.py [--visa]')
    on_site = published()
    songs = marked_songs()
    new = [title for title, path in songs.items() if on_site.get(title.lower()) != fingerprint(path)]
    if not new:
        print(f'Inget nytt. Alla {len(songs)} märkta sånger på sajten är aktuella.')
        return
    print(f'Nyare än på sajten ({len(new)} av {len(songs)}):')
    for title in new:
        print(f'  {title}' + ('' if title.lower() in on_site else ' (inte noterad som uppladdad)'))
    if '--visa' in sys.argv:
        return

    built, failed = [], []
    for title in new:
        print(f'\nBygger {title} ...', flush=True)
        done = subprocess.run([sys.executable, '-I', str(TOOL / 'publicera.py'), title, '--bara-bygg'])
        if done.returncode:
            failed.append(title)
        else:
            built.append(re.sub(r'\W+', '-', title.casefold()))
    if failed:
        print('\nKunde inte byggas, skickas inte: ' + ', '.join(failed))
    if not built:
        stop('ingen sång kunde byggas.')
    if os.environ.get('GOB_TEST'):
        print('\nTestläge, skickar inget. Byggda: ' + ' '.join(built))
        return
    print()
    sys.exit(subprocess.run(['bash', str(TOOL / 'till-servern.sh'), *built]).returncode)


if __name__ == '__main__':
    main()
