#!/usr/bin/env bash
# Copies the songs built by publicera.py to the production server and starts
# server.sh there. Run from the Mac; asks for the sudo password on the server.
# Arguments: folder names under _import/publicera. Without any, all are sent.
set -euo pipefail

tool=$(cd "$(dirname "$0")" && pwd)
built=$tool/../../_import/publicera
host=${SERVER_HOST:-e-pro.se}
user=${SERVER_ADMIN_USER:-mol}
port=${SERVER_PORT:-22}

compgen -G "$built/*/manifest.json" >/dev/null || { echo 'Stoppat: inget är byggt. Kör publicera.py först.'; exit 1; }

bundle=$(mktemp -d)
remote=gob-noter-upload
trap 'rm -rf "$bundle"' EXIT
mkdir "$bundle/sanger"
if (( $# )); then
  for name in "$@"; do
    [[ -f $built/$name/manifest.json ]] || { echo "Stoppat: $name är inte byggd."; exit 1; }
    cp -R "$built/$name" "$bundle/sanger/"
  done
else
  for dir in "$built"/*/; do
    [[ -f $dir/manifest.json ]] && cp -R "${dir%/}" "$bundle/sanger/"
  done
fi
cp "$tool/upload.php" "$tool/server.sh" "$bundle/"

echo 'Sånger som skickas:'
ls "$bundle/sanger"

ssh -p "$port" "$user@$host" "rm -rf $remote && mkdir -m 700 $remote"
rsync -a -e "ssh -p $port" "$bundle/" "$user@$host:$remote/"
ssh -t -p "$port" "$user@$host" "bash $remote/server.sh; status=\$?; rm -rf $remote; exit \$status"
