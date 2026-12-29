# Driftsättning: gob.betelkyrkan.se

Referens för hur kod, config och Drupal-uppdateringar tar sig mellan din Mac, GitHub och produktionsservern, och var gränsen går mot sådant som aldrig automatiseras (databasens innehåll, uppladdade filer).

<!-- Pipeline first verified end-to-end: 2026-07-19. Safety gate and server self-commit: 2026-11-18 -->

## Miljöuppgifter (byts vid serverflytt)

Allt serverspecifikt står här och i GitHub-secrets. Resten av dokumentet använder namnen i vänsterkolumnen.

| Namn | Nuvarande värde | Var det används |
|---|---|---|
| `$SERVER_USER` | `deploy` | SSH-inloggning för allt som driftsätter och rör koden (git, composer, `deploy.sh`), ägare av koden, secret `DEPLOY_USER` |
| `$SERVER_ADMIN_USER` | `mol` | Bara för det som kräver sudo: nginx, PHP-FPM, systemd. Drush för hand körs som `sudo -u php-gob HOME=/var/lib/php-pools/gob vendor/bin/drush` |
| `$SERVER_HOST` | `e-pro.se` | SSH, secret `DEPLOY_HOST` |
| `$SERVER_PORT` | `22` | SSH, secret `DEPLOY_PORT` |
| `$SERVER_PATH` | `/var/www/gob.betelkyrkan.se` | Projektroten på servern, secret `DEPLOY_PATH` |
| `$PRIVATE_PATH` | `/var/lib/drupal/gob` | Privata filer, ställs in i serverns `settings.php` |
| `$SITE_URL` | `https://gob.betelkyrkan.se` | Hälsokontrollen efter deploy (`drift/post-deploy.sh`) |
| `$UPDATE_COMMAND` | `~/bin/drupal-uppdatera.sh` | Hur uppdateringsskriptet startas på servern (en symbolisk länk till `drift/drupal-uppdatera.sh`), nämns i felmeddelanden |
| `$WEBROT` | `/var/www` | Katalogen med sajtkatalogerna som `drupal-uppdatera.sh` söker igenom. Standard: föräldern till projektroten |
| `$DUMPKATALOG` | `~/drupal-dumpar` | Databasdumpar från `drupal-uppdatera.sh` |

Secrets som ska sättas om på GitHub vid flytt: `DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`, `DEPLOY_SSH_KEY`, `DEPLOY_PATH`.

`$SITE_URL`, `$UPDATE_COMMAND`, `$WEBROT`, `$DUMPKATALOG` och `BACKUP_ROOT` (standard `$HOME/deploy-backup`) kan sättas i den ogitade filen `drift/miljo.local.sh` på servern. Kopiera `drift/miljo.example.sh` och ändra det som skiljer. Utan filen gäller standardvärdena ovan.

Utanför git och måste göras om på en ny server: `settings.php` (databas, `hash_salt`, privat sökväg), deploy-nyckeln i serverns `.git/config` (`core.sshCommand`), git-identiteten (`user.name`, `user.email`), nginx-snippeten för Drupal (se avsnitt j), cronjobbet för `drush cron` och den symboliska länken `~/bin/drupal-uppdatera.sh`.

## Grundprinciperna

1. **En deploy skriver aldrig tyst över något som bara finns på servern.** Vid minsta tvekan stoppas den innan något ändras, och meddelandet säger vad som är fel och vad du gör (se avsnitt h).
2. **Git är alltid i fas med produktionen.** När du uppdaterar Drupal på servern committar och pushar servern själv det som ändrats.
3. **Macen hålls automatiskt i fas med git.** Du behöver inte komma ihåg något: det som inte kan göras automatiskt och säkert stoppas med ett begripligt besked.

## a) Tre flöden

```
  MAC     --- kod + config (git push) ------------> GITHUB --- deploy.yml ---> SERVER
  SERVER  --- Drupal-uppdateringar ([skip ci]) ---> GITHUB --- pull / ddev start ---> MAC
  SERVER  --- innehåll + filer (manuellt, avsnitt e) ----------------------------> MAC
```

Innehåll och uppladdade filer går aldrig uppåt. Nytt innehåll som ska nå medlemmarna skapas direkt på produktionssajten.

## b) Deploy: push till main

Varje push till `main` startar `.github/workflows/deploy.yml`. Den loggar in på servern och kör `drift/deploy.sh`, **läst ur exakt den commit som pushades** (`github.sha`), så det är alltid den granskade versionen som körs. Två deploys körs aldrig samtidigt.

`drift/deploy.sh` gör, i ordning:

1. **Låset.** Väntar upp till 15 minuter om en serveruppdatering pågår (samma lås som uppdateringsskriptet).
2. **Kontrollen**, som stoppar utan att ändra något om:
   - committen inte finns på `origin/main`
   - servern har egna commits som inte nått GitHub
   - en ändrad, borttagen eller rättighetsändrad spårad fil på servern inte är byte-identisk med det som ska ut
   - en fil som deployen lägger till redan finns på servern utanför git (även gitignorerade filer)
   - `composer.json`/`composer.lock` inte klarar `composer validate` och `composer check-platform-reqs --lock --no-dev` (testas i en tillfällig katalog innan något ändras)
   - `drush config:status` visar config som ändrats på servern men inte exporterats (`block.block.*` undantas via config_ignore)
3. **Säkerhetskopia** av eventuella ändrade filer i `~/deploy-backup/<tid>-<commit>/`, sedan `git merge --ff-only <commit>`.
4. `composer install --no-dev --optimize-autoloader`, `drush deploy -y`, `drush cache:rebuild`.
5. **Efterkontroll** (`drift/post-deploy.sh`): spårade filer identiska med git, inga väntande databasuppdateringar, config i fas, startsidan svarar 200 och `/kalendarium` svarar 403 för anonyma (åtkomstskyddet lever). Rött vid fel.

**Omkörning:** misslyckas `composer install` eller `drush deploy` står koden redan på plats. Kör om jobbet i GitHub Actions ("Re-run jobs"). `deploy.sh` känner igen läget, hoppar över config-kontrollen (den nya configen är ju inte importerad än) och kör installation och `drush deploy` igen.

**Torrkörning** direkt på servern, ändrar ingenting (fungerar även för en commit på en testgren):

```sh
cd $SERVER_PATH
git fetch origin
git show <commit>:drift/deploy.sh | bash -s <commit> --dry-run
```

Efterkontrollen kan köras när som helst, den bara läser: `bash drift/post-deploy.sh`.

`drush deploy` kör i sin tur (se `vendor/drush/drush/docs/deploycommand.md`):

```
drush updatedb          # hook_update_N() - låg nivå
drush config:import     # importerar config/sync
drush cache:rebuild
drush deploy:hook       # hook_deploy_NAME() - körs EFTER config-importen
drush cache:warm
```

**Vad deployen ALDRIG rör:**

- **Produktionsdatabasens innehåll** (noder, användare, anmälningar). `config:import` ändrar bara *struktur*. `updatedb`/`deploy:hook` skriver bara om ett hook uttryckligen gör det (avsnitt g).
- **`web/sites/default/files/`**, **`web/sites/default/settings.php`** och **`$PRIVATE_PATH`**: inte git-spårade.

## c) Uppdatera Drupal på servern

Kör som vanligt, från vilken dator som helst:

```sh
~/bin/drupal-uppdatera.sh
```

Skriptet ligger i git som `drift/drupal-uppdatera.sh`; `~/bin/drupal-uppdatera.sh` är en symbolisk länk dit (se nedan). Det gäller alla Drupal-sajter i `$WEBROT` (standard: katalogen ovanför projektroten, `/var/www`). För sajter som har en `drift/`-katalog i sitt förråd (gob) gör det dessutom detta:

- **Vid skanningen** listas sajten även när den saknar nya paket men har ändringar som inte nått GitHub (en tidigare push som misslyckats, config ändrad i admin).
- **Före uppdateringen** tas låset och `drift/fore-uppdatering.sh` körs. Den kontrollerar att servern är i fas med GitHub. Den kan fråga:
  - *"Pusha dem till GitHub nu?"* om servern har en commit som aldrig nått GitHub.
  - *"Ta med allt detta i den här uppdateringens commit?"* om en tidigare uppdatering lämnat ocommittade composer-, scaffold- eller config-filer.
  - *"Exportera och committa den först, som en egen commit?"* om config ändrats i admin på produktionen.
  Svarar du nej hoppas sajten över och inget ändras.
- **Efter lyckad `composer update` + `drush updb` + `drush cr`** körs `drift/efter-uppdatering.sh`. Den kontrollerar att allt är installerat, exporterar config som uppdateringen ändrat, släpper bara igenom `composer.json`, `composer.lock`, `config/sync/` och Drupals scaffold-filer, och committar och pushar med `[skip ci]` (ingen deploy behövs, servern kör redan koden). Commit-meddelandet listar paketändringarna, till exempel *"Serveruppdatering: 11.4.12 -> 11.4.13 (drupal/core) + 3 paket [skip ci]"*.

Om composer inte kan kontrollera en sajt (nätfel, låsproblem, fel PHP-version) visas den som *"✗ ... composer kunde inte kontrollera uppdateringar"* med composers felmeddelande, aldrig som uppdaterad, och skriptet avslutas med felkod.

Uppdateringsskriptet ligger i git (`drift/drupal-uppdatera.sh`) och läser `drift/miljo.local.sh` för `$WEBROT` och `$DUMPKATALOG`. Det är samma skript som tidigare låg fristående i `~/bin/`; äldre versioner finns kvar som `~/bin/drupal-uppdatera.sh.bak-20261118` och `.bak-20261118b`.

**Engångssteg på servern efter att denna ändring deployats** (ersätter den fristående kopian med en länk, så att skriptet följer med git):

```sh
cd $SERVER_PATH
cp ~/bin/drupal-uppdatera.sh ~/bin/drupal-uppdatera.sh.bak-fore-git
ln -sfn $SERVER_PATH/drift/drupal-uppdatera.sh ~/bin/drupal-uppdatera.sh
~/bin/drupal-uppdatera.sh   # svara N: bara en kontroll att länken fungerar
```

Ändra aldrig skriptet direkt på servern; ändra det i git och deploya. Skriptet läses av bash medan det körs, så det ska inte bytas ut under en pågående uppdatering. Deployen tar samma lås som uppdateringen och väntar därför in den.

**Behörigheter på servern:** förrådet pushar med deploy-nyckeln `~/.ssh/id_gob_betelkyrkan` ("Server gob" i GitHub, skrivrätt), vald via `core.sshCommand` i förrådets `.git/config`. Commits görs som *Servern (gob)*.

## d) På Macen: allt sker automatiskt

| När | Vad som händer | Var |
|---|---|---|
| Ny Claude Code-session i projektet | Samma som vid `ddev start` nedan. Fångar serveruppdateringar som kommit medan DDEV redan kört i flera dagar | `.claude/settings.json` (SessionStart-krok) → `drift/lokal-synk.sh` |
| `ddev start` | Hämtar nya commits från GitHub (om du står på `main` utan osparade ändringar), kör `composer install` och vid behov `ddev snapshot` + `drush deploy` | `.ddev/config.drift.yaml` → `drift/lokal-synk.sh` |
| `git pull` / `git pull --rebase` | Samma synk av den lokala miljön | `drift/hooks/post-merge`, `post-rewrite` |
| `git push` till `main` | Stoppas om GitHub har nyare commits, om composer-filer eller config/sync har ocommittade ändringar, om DDEV inte körs, om `vendor` inte matchar låset, om databasuppdateringar inte körts eller om databasens config skiljer sig från `config/sync` | `drift/hooks/pre-push` |

Synken importerar aldrig config som git inte har ändrat: det kan vara ditt eget oexporterade arbete i admin. Då säger den till i stället. Före varje `drush deploy` tar den en ögonblicksbild som heter `fore-synk-<tid>`, återställs med `ddev snapshot restore fore-synk-<tid>`.

Hookarna aktiveras av `core.hooksPath=drift/hooks`, som `lokal-synk.sh` sätter automatiskt vid `ddev start`. På en ny dator eller klon: kör `ddev start` en gång. I ett verkligt nödläge kan kontrollen före push hoppas över med `git push --no-verify`.

## e) Daglig utvecklingscykel

**Innan ett utvecklingspass**, om du vill ha produktionens innehåll lokalt (databas + uppladdade filer, aldrig kod åt det hållet):

```sh
# Dumpen kräver sudo, så den görs som $SERVER_ADMIN_USER (mol), inte deploy.
# drush lägger själv till .gz med --gzip.
ssh -t -p $SERVER_PORT $SERVER_ADMIN_USER@$SERVER_HOST 'cd /var/www/gob.betelkyrkan.se && sudo -u php-gob HOME=/var/lib/php-pools/gob vendor/bin/drush sql:dump --gzip --result-file=/tmp/gob-prod.sql && sudo install -m 600 -o mol /tmp/gob-prod.sql.gz ~/gob-prod.sql.gz && sudo rm /tmp/gob-prod.sql.gz'
scp -P $SERVER_PORT $SERVER_ADMIN_USER@$SERVER_HOST:gob-prod.sql.gz ~/Web/gob/
ssh -p $SERVER_PORT $SERVER_ADMIN_USER@$SERVER_HOST 'rm ~/gob-prod.sql.gz'

# på Mac
cd ~/Web/gob && ddev import-db --file=gob-prod.sql.gz
rsync -avz -e "ssh -p $SERVER_PORT" $SERVER_USER@$SERVER_HOST:$SERVER_PATH/web/sites/default/files/ ~/Web/gob/web/sites/default/files/
ddev drush cache:rebuild
```

Räcker en dump från i natt finns nattliga dumpar i `/var/backups/db` på servern (ägs av root, sparas 14 dagar).

**Under utveckling**, exportera config efter varje strukturändring (nya fält, vyer, block):

```sh
ddev drush config:export -y
git add -A && git commit -m "..." && git push
```

Deployen sker automatiskt vid push till `main`.

**Lägga upp färdiga noter och ljud från Macen** (undantag, bara efter överenskommelse). Det enklaste är att ladda upp filerna i sångens formulär på produktionssajten. Är de många går det med ett skript, men då gäller:

- Privata filer ägs av `php-gob`. `$SERVER_USER` kan varken läsa eller skriva dem, så skriptet måste köras av `$SERVER_ADMIN_USER` med sudo, och Drush som `php-gob`.
- Provkör först utan att ändra något, och ta en databasdump och en kopia av notkatalogen före den skarpa körningen.
- Leta upp noder på titel. Nod-id för nytt innehåll skiljer sig mellan Macen och servern.

## f) Regeln om flödesriktning

- **Kod och config går uppåt** via git och pipelinen.
- **Det enda undantaget är Drupal-uppdateringar gjorda på servern**: de går från servern till GitHub, och därifrån till Macen. Det är bara `composer.json`, `composer.lock`, scaffold-filer och config som uppdateringen själv ändrat, och servern committar dem automatiskt (avsnitt c).
- **Innehåll och filer går nedåt**, manuellt (avsnitt e).
- Ingen ändrar kod direkt på servern. Gör någon det ändå stoppas nästa deploy.

## g) Deploy hooks: att avsiktligt och säkert röra befintlig produktionsdata

`config:import` skapar bara *tom fältstruktur*. Ett nytt fält på en befintlig innehållstyp har inget värde på de noder som redan finns - de måste fyllas i explicit. Gör det med ett `hook_deploy_NAME()` i valfri egen modul (t.ex. `gob_form.module`) - det körs automatiskt av `drush deploy`, EFTER att config importerats, så fältet garanterat redan finns när koden nedan kör:

```php
/**
 * Sätter startvärde 0 på field_weight för infokort som saknar det.
 *
 * hook_deploy_NAME() körs en gång per unikt funktionsnamn (namnet sparas
 * i key-value-lagret, precis som hook_update_N()) - säkert att lämna kvar
 * i koden permanent, det körs aldrig två gånger på samma server.
 */
function gob_form_deploy_infokort_field_weight_default(): string {
  $storage = \Drupal::entityTypeManager()->getStorage('node');
  $nids = \Drupal::entityQuery('node')
    ->condition('type', 'infokort')
    ->notExists('field_weight')
    ->accessCheck(FALSE)
    ->execute();

  $weight = 0;
  foreach ($storage->loadMultiple($nids) as $node) {
    $node->set('field_weight', $weight);
    $node->save();
    $weight += 10;
  }

  return count($nids) . ' infokort-noder fick ett startvärde.';
}
```

Skillnaden mot `hook_update_N()`: deploy-hooks körs *efter* `config:import`, så du kan lita på att nya fält/innehållstyper redan är på plats. `hook_update_N()` körs *före* - använd det bara för lågnivåändringar som inte beror på config som importeras i samma deploy.

Observera att även den lokala synken (avsnitt d) kör `drush deploy`, så ett nytt deploy-hook körs också mot din lokala databas första gången den synkas.

De engångsskript som redan finns i `_import/` (körs manuellt via `ddev drush php:script` mot en specifik databas) är ett annat, mer ad hoc-verktyg för just engångsmigreringar.

## h) När något stoppas: meddelande och åtgärd

**Deployen (GitHub Actions, mejl från GitHub):**

| Meddelandet säger | Gör så här |
|---|---|
| *Servern har egna commits som inte nått GitHub* | Kör `$UPDATE_COMMAND` på servern och svara ja på pushen. Kör sedan om deployen. Har GitHub också fått nya commits: se avsnitt i. |
| *Config har ändrats på servern ... utan att exporteras* | Kör `$UPDATE_COMMAND`, svara ja på exporten. Kör om deployen. |
| *Servern har ändringar som en deploy skulle skriva över* | Någon har ändrat filer direkt på servern. Läs `git status` och `git diff` på servern. Aldrig `git checkout .` eller `git reset --hard` utan att först ha förstått diffen. |
| *En serveruppdatering pågår fortfarande* | Vänta tills uppdateringen är klar, kör om deployen. |
| *composer validate underkände* / *passar inte serverns PHP-miljö* | Rätta låsfilen lokalt (`ddev composer update --lock` eller motsvarande), committa, pusha. |
| Fel i `composer install` eller `drush deploy` | Kör om jobbet. Upprepas felet: läs loggen, rätta, pusha. |
| *Efterkontrollen hittade N problem* | Koden är driftsatt men något stämmer inte. Läs listan. `/kalendarium svarar 200` betyder att åtkomstskyddet är borta: utred direkt. |

**Uppdateringsskriptet på servern:**

| Meddelandet säger | Gör så här |
|---|---|
| *GitHub har N commit(s) som inte deployats ännu* | En deploy väntar, pågår eller har misslyckats. Se GitHub Actions, låt den bli klar eller kör om den. Kör sedan uppdateringen igen. |
| *Committen är gjord på servern men pushen till GitHub misslyckades* | Kör uppdateringsskriptet igen, så erbjuds pushen på nytt. |
| *Servern och GitHub har gått isär* | Se avsnitt i. |
| *Ändrade filer på servern som inte hör till en Drupal-uppdatering* | Någon har ändrat kod på servern. Utred för hand. |
| *En deploy pågår för gob.betelkyrkan.se – hoppar över* | Kör skriptet igen om en stund. |

**På Macen:**

| Meddelandet säger | Gör så här |
|---|---|
| *GitHub har nyare commits* (vid push) | `git pull --rebase`, sedan push igen. Miljön synkas automatiskt. |
| *DDEV körs inte* (vid push) | `ddev start`, sedan push igen. |
| *Paketen i vendor matchar inte composer.lock* | `ddev composer install` |
| *Din lokala databas har uppdateringar som inte körts* | `ddev drush deploy -y` |
| *Config i din lokala databas skiljer sig från config/sync* | Är det ditt arbete: `ddev drush config:export -y` och committa. Annars: `ddev drush deploy -y`. |

## i) Servern och GitHub har gått isär (sällsynt)

Händer bara om du pushar från Macen just under de minuter en serveruppdatering pågår. Servern har då en commit (uppdateringen) som inte nått GitHub, och GitHub har din commit som inte kan deployas. Ingenting är förstört; deployen av din commit har stoppats. Så här löser du det utan att skriva om någon historik:

```sh
# 1. På servern: skicka serverns commit till en egen gren (ändrar inget på servern)
cd $SERVER_PATH
git push origin HEAD:refs/heads/serveruppdatering

# 2. På Macen: slå ihop den och pusha (miljön synkas automatiskt av hookarna)
git pull --no-rebase --no-edit origin serveruppdatering
git push

# 3. När deployen gått igenom: ta bort grenen
git push origin --delete serveruppdatering
```

Deployen går igenom eftersom serverns commit nu finns i historiken för det som deployas. Vägen är provad i testsviten (scenario D17). Har både din commit och servern ändrat `composer.lock` blir det en konflikt i steg 2: lös den med `ddev composer update --lock`.

## j) Felsökning

- **Filrättigheter och ägarskap på servern**: deployen körs som `$SERVER_USER` (deploy). Om något hamnar fel, rätta så här (kräver sudo, alltså som `$SERVER_ADMIN_USER`):
  - Koden (hela `$SERVER_PATH`): `deploy:deploy`.
  - `web/sites/default/settings.php`: `deploy:php-gob`, `640`.
  - `web/sites/default/files`: `php-gob:www-data`, kataloger `2775` (setgid).
  - Privata filer (`$PRIVATE_PATH`): `php-gob`, `750`.
  - `www-data` används bara av nginx för att läsa statiska filer. Ingen PHP körs som `www-data`.
- **PHP får skrivfel i `files/`**: leta först efter filer ägda av `deploy` (`find web/sites/default/files -user deploy`). Användaren `deploy` är medlem i `www-data`, en rest från gamla servern, och kan därför skriva där.
- **Git på servern som `mol`** ger "tveksamt ägarskap", vilket är väntat. Kör `sudo -u deploy git -C /var/www/gob.betelkyrkan.se ...`.
- **Serverns värdnyckel** (ed25519, verifierad 2026-12-21): `SHA256:U+k+Lu0RsMQAVwbwxVACsX5/OhK0QVctlxISISR0EjQ`.
- **`settings.php` får ALDRIG committas.** Den är gitignorerad (`web/sites/*/settings.php`).
- **Privata filer** (noter, feeds-import) ligger i `$PRIVATE_PATH`, utanför webroot och repot. Lokalt motsvaras det av `../private/`.
- **`php vendor/bin/drush ...` fungerar INTE**: `vendor/bin/drush` är ett skalskript (från Drush 13). Kör det direkt.
- **Uppladdning gör ingenting på produktionen men fungerar lokalt** (filen väljs men laddas aldrig upp, och Spara kastar den utan felmeddelande): nginx-regeln i `/etc/nginx/snippets/block-drupalgeddon.conf` slår troligen till. Den är rotägd, ligger utanför projektet och delas av alla Drupal-sajter på servern.
  - Filfält skickar `?element_parents=field_filer/widget/0&ajax_form=1`. Fram till 2026-11-01 kastade regeln alla anrop med `element_parents=` (`return 444`, tyst avbruten anslutning).
  - Den ska bara slå till när värdet innehåller `#` eller `%23` (attackens `#post_render`/`#value`): `if ($args ~* "element_parents=[^&]*(%23|#)")`.
  - Testa: `curl -sk -o /dev/null -w "%{http_code}" "https://gob.betelkyrkan.se/node/7/edit?element_parents=field_filer/widget/0&ajax_form=1"`. Svaret `000` betyder att regeln slår till.
- **Grenen `master` på GitHub** är en rest från den första flytten till servern i juli 2026. Servern spårar `main`.

## k) Tester

Allt i `drift/` har en testsvit som bygger egna tillfälliga git-världar i temp-kataloger och aldrig rör projektet eller servern:

```sh
drift/test/kor-alla.sh
```

Mac-delen körs med macOS egen bash 3.2 (som hookarna får), serverdelen i DDEV-containern (Linux, bash 5, flock, php som servern). Testerna omfattar även `drift/drupal-uppdatera.sh` (scenarierna U1-U5), inklusive att `drift/miljo.local.sh` styr `$WEBROT` och `$DUMPKATALOG`.

Kör testerna efter varje ändring i `drift/` eller i uppdateringsskriptet.
