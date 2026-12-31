#!/usr/bin/env bash
# Runs on the production server, started by till-servern.sh.
# Dry run first, then a question, then backup and upload.
set -euo pipefail

bundle=$(cd "$(dirname "$0")" && pwd)
site=${SITE_PATH:-/var/www/gob.betelkyrkan.se}
backup=${BACKUP_DIR:-$HOME/gob-noter-backup}/$(date +%Y-%m-%d-%H%M%S)

# GOB_TEST runs everything as the current user, for trying it in DDEV.
if [[ -n ${GOB_TEST:-} ]]; then
  root=() web=()
else
  root=(sudo) web=(sudo -u php-gob HOME=/var/lib/php-pools/gob)
fi

# The web user cannot read the admin's home, so it gets its own private copy.
# The admin's group may read it too, because this script lists the songs.
work=$(mktemp -d /var/tmp/gob-noter.XXXXXX)
trap '"${root[@]}" rm -rf "$work"' EXIT
"${root[@]}" cp -r "$bundle/." "$work/"
if [[ -z ${GOB_TEST:-} ]]; then
  sudo chown -R "php-gob:$(id -gn)" "$work"
  sudo chmod -R u=rwX,g=rX,o= "$work"
fi

cd "$site"
drush() { "${web[@]}" vendor/bin/drush "$@"; }

echo '=== Provkörning, inget ändras ==='
songs=() skipped=()
for dir in "$work"/sanger/*/; do
  if drush php:script "$work/upload.php" -- "${dir%/}" prov; then
    songs+=("${dir%/}")
  else
    skipped+=("$(basename "$dir")")
  fi
done

[[ ${#skipped[@]} -eq 0 ]] || echo "HOPPAS ÖVER (se felet ovan): ${skipped[*]}"
[[ ${#songs[@]} -gt 0 ]] || { echo 'Ingen sång kan laddas upp. Inget ändrat.'; exit 1; }

echo
read -r -p "Ladda upp ${#songs[@]} sånger till den skarpa sajten? Skriv ja: " answer
[[ $answer == ja ]] || { echo 'Avbrutet. Inget ändrat.'; exit 0; }

notes=$(drush php:eval 'echo \Drupal::service("file_system")->realpath("private://noter");')
[[ -n $notes ]] || { echo 'Stoppat: hittar inte notkatalogen. Inget ändrat.'; exit 1; }

mkdir -p "$backup"
chmod 700 "$backup"
need=$("${root[@]}" du -sk "$notes" | cut -f1)
free=$(df -Pk "$backup" | awk 'NR==2 {print $4}')
if (( free < need + 500000 )); then
  echo "Stoppat: för lite diskutrymme för säkerhetskopian (behöver ${need} kB, ledigt ${free} kB). Inget ändrat."
  exit 1
fi

echo 'Säkerhetskopierar databas och noter ...'
drush sql:dump --gzip --result-file="$work/db.sql" >/dev/null
"${root[@]}" cat "$work/db.sql.gz" > "$backup/db.sql.gz"
"${root[@]}" tar -C "$(dirname "$notes")" -cf - "$(basename "$notes")" > "$backup/noter.tar"
gzip -t "$backup/db.sql.gz"
tar -tf "$backup/noter.tar" >/dev/null
echo "Säkerhetskopia: $backup"

echo '=== Laddar upp ==='
for dir in "${songs[@]}"; do
  drush php:script "$work/upload.php" -- "$dir"
done
echo 'Klart.'
