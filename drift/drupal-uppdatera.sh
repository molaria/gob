#!/usr/bin/env bash
#
# drupal-uppdatera.sh
# Kontrollerar alla Drupal-sajter i WEBROT efter tillgängliga
# composer-uppdateringar, visar en lista och frågar om de ska köras.
# Vid ja: databasdump, composer update, drush updb och drush cr per sajt.
#
# Uppdaterar bara inom de versionskrav som står i respektive composer.json,
# så större versionshopp (t.ex. Drupal 11 -> 12) görs aldrig automatiskt.
#
# Körs som den vanliga driftanvändaren (inte root). Skriptet ligger i drift/
# i gob-förrådet. Lägg gärna en symbolisk länk i ~/bin så att det går att
# köra från var som helst:
#   ln -s <projektroten>/drift/drupal-uppdatera.sh ~/bin/drupal-uppdatera.sh
#
# Serverspecifika värden (WEBROT, DUMPKATALOG) sätts i drift/miljo.local.sh,
# se drift/miljo.example.sh. Utan den gäller:
#   WEBROT       katalogen som innehåller sajtkatalogerna, dvs. föräldern till
#                den projektrot som detta skript ligger i
#   DUMPKATALOG  $HOME/drupal-dumpar

set -u

# Resolve symlinks so the settings file is found next to the real script.
SKRIPTKATALOG="$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")"

# shellcheck disable=SC1091
[[ -f "$SKRIPTKATALOG/miljo.local.sh" ]] && source "$SKRIPTKATALOG/miljo.local.sh"

WEBROT="${WEBROT:-$(dirname "$(dirname "$SKRIPTKATALOG")")}"
DUMPKATALOG="${DUMPKATALOG:-$HOME/drupal-dumpar}"
DATUM="$(date +%Y%m%d-%H%M)"

# Färger för läsbarhet i terminalen
FET=$'\e[1m'; GRON=$'\e[32m'; GUL=$'\e[33m'; ROD=$'\e[31m'; NOLL=$'\e[0m'

declare -a SAJTER_MED_UPPDATERINGAR=()
declare -a KONTROLL_FEL=()
declare -A ANDRINGAR=()

echo "${FET}Söker efter uppdateringar i $WEBROT ...${NOLL}"
echo

for katalog in "$WEBROT"/*/; do
  katalog="${katalog%/}"
  namn="$(basename "$katalog")"

  # Hoppa över backupkataloger och sådant som inte är Drupal med lokal drush
  [[ "$namn" == *.bak* ]] && continue
  [[ -f "$katalog/composer.json" && -x "$katalog/vendor/bin/drush" ]] || continue

  # Torrkörning: visar exakt vad en riktig uppdatering skulle ändra.
  # Composer skriver till stderr, därav 2>&1. Deprecation-brus filtreras bort.
  # The output and exit status are captured before filtering: piped straight
  # into grep, a failing composer (network, lock, PHP version) produced no
  # matching lines and the site was wrongly reported as up to date.
  if ! composer_utdata="$(cd "$katalog" && composer update --with-all-dependencies \
                          --dry-run --no-interaction 2>&1)"; then
    echo "${ROD}✗ $namn: composer kunde inte kontrollera uppdateringar${NOLL}"
    tail -n 15 <<< "$composer_utdata" | sed 's/^/    /'
    echo
    KONTROLL_FEL+=("$namn")
    continue
  fi
  utdata="$(grep -E '^\s+- (Upgrading|Downgrading|Installing|Removing) ' <<< "$composer_utdata" \
            | sed -E 's/^\s+- //' | sort -u)"

  # Sites with a git deploy pipeline (drift/ in their repo) are also listed
  # when the server holds changes that never reached GitHub, so an earlier
  # failed commit/push or config changed in admin is picked up even when
  # there are no new packages.
  if [[ -x "$katalog/drift/fore-uppdatering.sh" ]]; then
    osynkat="$(cd "$katalog" && drift/fore-uppdatering.sh --status 2>&1)"
    [[ -n "$osynkat" ]] && utdata="${utdata:+$utdata$'\n'}$osynkat"
  fi

  if [[ -n "$utdata" ]]; then
    SAJTER_MED_UPPDATERINGAR+=("$namn")
    ANDRINGAR["$namn"]="$utdata"
    echo "${GUL}● $namn${NOLL}"
    sed 's/^/    /' <<< "$utdata"
    echo
  else
    echo "${GRON}✓ $namn är uppdaterad${NOLL}"
  fi
done

echo
if [[ ${#KONTROLL_FEL[@]} -gt 0 ]]; then
  echo "${ROD}${FET}Kunde inte kontrolleras (se felen ovan):${NOLL} ${KONTROLL_FEL[*]}"
fi
if [[ ${#SAJTER_MED_UPPDATERINGAR[@]} -eq 0 ]]; then
  if [[ ${#KONTROLL_FEL[@]} -gt 0 ]]; then
    echo "Inga andra sajter har uppdateringar."
    exit 1
  fi
  echo "${GRON}${FET}Alla sajter är uppdaterade.${NOLL}"
  exit 0
fi

echo "${FET}${#SAJTER_MED_UPPDATERINGAR[@]} sajt(er) har uppdateringar:${NOLL} ${SAJTER_MED_UPPDATERINGAR[*]}"
read -r -p "Vill du uppdatera dem nu? [j/N] " svar
[[ "$svar" =~ ^[jJyY]$ ]] || { echo "Avbrutet, inget ändrat."; exit 0; }

mkdir -p "$DUMPKATALOG"
declare -a LYCKADES=() MISSLYCKADES=()

for namn in "${SAJTER_MED_UPPDATERINGAR[@]}"; do
  katalog="$WEBROT/$namn"
  exec 9>&-   # release the previous site's deploy lock, if any
  echo
  echo "${FET}=== $namn ===${NOLL}"
  cd "$katalog" || { MISSLYCKADES+=("$namn (cd)"); continue; }

  # Sites with a git deploy pipeline: hold the lock shared with the deploy
  # for the whole update, and let the site's own check make sure the server
  # is in step with GitHub before anything changes.
  har_drift=false
  if [[ -x drift/fore-uppdatering.sh && -x drift/efter-uppdatering.sh ]]; then
    har_drift=true
    exec 9>"$(git rev-parse --git-dir)/drift.lock"
    if ! flock -n 9; then
      echo "${ROD}En deploy pågår för $namn – hoppar över, kör skriptet igen om en stund.${NOLL}"
      MISSLYCKADES+=("$namn (deploy pågår)"); continue
    fi
    if ! DRIFT_LOCK_HELD=1 drift/fore-uppdatering.sh; then
      MISSLYCKADES+=("$namn (före-kontroll)"); continue
    fi
  fi

  # 1. Databasdump före ändring, så att det går att backa
  dump="$DUMPKATALOG/$namn-$DATUM.sql.gz"
  # --no-tablespaces: sajtkontona saknar PROCESS-rättighet, och Drupal behöver inga tablespaces
  if ! vendor/bin/drush sql:dump --gzip --extra-dump=--no-tablespaces \
         --result-file="${dump%.gz}" >/dev/null; then
    echo "${ROD}Databasdumpen misslyckades – hoppar över $namn.${NOLL}"
    MISSLYCKADES+=("$namn (dump)"); continue
  fi
  echo "Dump sparad: $dump"

  # 2. Composer-uppdatering inom versionskraven
  if ! composer update --with-all-dependencies --no-interaction; then
    echo "${ROD}composer update misslyckades för $namn – kör inte drush.${NOLL}"
    MISSLYCKADES+=("$namn (composer)"); continue
  fi

  # 3. Databasuppdateringar och cacherensning
  if vendor/bin/drush updb -y && vendor/bin/drush cr; then
    # Commit and push what the update changed, so git matches production.
    if [[ "$har_drift" == true ]] && ! DRIFT_LOCK_HELD=1 drift/efter-uppdatering.sh; then
      MISSLYCKADES+=("$namn (git-commit)")
    else
      LYCKADES+=("$namn")
    fi
  else
    echo "${ROD}drush updb/cr misslyckades för $namn.${NOLL}"
    MISSLYCKADES+=("$namn (drush)")
  fi
done

exec 9>&-   # release the last deploy lock, if any

# Sammanfattning
echo
echo "${FET}Sammanfattning${NOLL}"
[[ ${#LYCKADES[@]} -gt 0 ]]      && echo "${GRON}Klara:${NOLL} ${LYCKADES[*]}"
[[ ${#MISSLYCKADES[@]} -gt 0 ]]  && echo "${ROD}Fel:${NOLL}   ${MISSLYCKADES[*]}"
[[ ${#KONTROLL_FEL[@]} -gt 0 ]]  && echo "${ROD}Kunde inte kontrolleras:${NOLL} ${KONTROLL_FEL[*]}"
echo "Dumpar i $DUMPKATALOG (rensas inte automatiskt)."

[[ ${#MISSLYCKADES[@]} -eq 0 && ${#KONTROLL_FEL[@]} -eq 0 ]]
