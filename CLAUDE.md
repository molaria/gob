# Gott och Blandat (gob.betelkyrkan.se)

Sajt för kören Gott och Blandat vid Equmeniakyrkan Betel i Örebro. Kyrkan hette Betelkyrkan fram till 2026; använd det nya namnet i all ny text, men domänen gob.betelkyrkan.se lever kvar. Drupal 11, Composer-hanterad. Publik presentationssida plus intranät för ca 40 körmedlemmar: kalendarium med anmälan, notregister med lyssning, medlemsmatrikel, fikalista. Sajten är i skarp drift med riktiga medlemssvar.

## Grundbult: extrem enkelhet för medlemmarna

Många av körens medlemmar är ovana vid webben. En inloggad körmedlem ska omedelbart förstå vad man ska göra och hur, utan instruktioner. Detta väger tyngre än teknisk eller visuell elegans.

- Kärnfunktioner (anmälan, avanmälan, ändra besked) syns och går att använda direkt, aldrig gömda bakom klick, utfällning, menyer eller extra steg.
- Knappar säger vad som händer ("Kommer", "Kommer inte"), aldrig tekniska ord.
- Medlemmen ser alltid sitt eget läge (Anmäld / Avanmäld / Ej svarat) utan att göra något.
- Stora klickytor och tydliga färger enligt designsystemet, aldrig färg ensam som betydelsebärare.
- Vid varje ny funktion: förstår en webbovan körmedlem detta på tre sekunder? Om inte, gör om.

## Miljö

- Lokalt: DDEV, https://gob.ddev.site, docroot `web/`. Kör alltid drush och composer genom DDEV (`ddev drush ...`, `ddev composer ...`).
- Privata filer lokalt: `../private/` räknat från docroot (gitignorerad).
- Macen synkas automatiskt mot git vid ny Claude-session, `ddev start` och `git pull`. `git push` till `main` stoppas om den lokala miljön ligger efter.

## Produktion

- **Push till `main` driftsätter.** Produktion rörs aldrig härifrån utan uttrycklig överenskommelse.
- Ändra aldrig kod direkt på servern. Drupal-uppdateringar görs däremot där, med `~/bin/drupal-uppdatera.sh`, som själv committar och pushar (`[skip ci]`).
- Läs `DEPLOY.md` innan du arbetar med driftsättning, serveråtkomst, rättigheter eller felmeddelanden från pipelinen. Där står användare, sökvägar och åtgärder.
- **Innehåll följer inte med git.** Noder, termer, menylänkar och uppladdade filer som skapas i DDEV når aldrig medlemmarna. Skapa dem på produktionssajten, eller fyll befintlig data med ett `hook_deploy_NAME()` (`DEPLOY.md` avsnitt g).
- **Förrådet är publikt på GitHub.** Medlemsuppgifter, dörrkoder, enkätsvar, noter och ljud får aldrig committas, inte heller i ett deploy-hook. Sådant läggs upp som innehåll.

## Konfiguration

- Efter varje ändring av innehållstyper, fält, vyer eller block: `ddev drush config:export` och commita YAML-diffen. Inga ändringar i datamodellen utan motsvarande export.
- Engångsskript läggs i `_import/` (gitignorerad) och körs med `ddev drush php:script`.

## Arbetssätt

- Visa förslag och invänta godkännande innan större saker implementeras. Små granskbara steg, en sak i taget. Inga oombedda förbättringar.
- Ta `ddev snapshot` före ändringar som rör befintligt innehåll.
- Verifiera varje ändring i webbläsaren, mot live-DOM och inte bara skärmdump. Laddas sidan ostylad med `ERR_BLOCKED_BY_CLIENT` är det webbläsarpanelen som blockerar, inte sajten: testa med Playwright i stället. Det lokala kontot `testmedlem` visar sajten som en vanlig körmedlem (`ddev drush uli --name=testmedlem`).

## Kodstil

- Eget tema `gob`: designtokens i `css/tokens.css`, komponenter i `css/components/`. Egen CSS och vanilla JS (Drupal.behaviors där BigPipe kräver det). Ingen Bootstrap, ingen Tailwind.
- Engelska kommentarer och identifierare i kod. Svenska för gränssnittstext och innehåll.
- Typografi i text: aldrig em-streck. Tankstreck (–) för intervall, annars bindestreck.

## Fällor som gäller även utan att en fil öppnas

- **VAPN skyddar inte bulklistor.** Modulen implementerar bara `hook_node_access`, så databastabellen `node_access` säger "alla ser allt". Enskilda noder, filnedladdningar och dagens listsidor är skyddade, men en ny funktion som filtrerar via tabellen läcker musik, kalendarium och internt till anonyma. Kontrollera detta innan du slår på JSON:API, RSS, sitemap eller sökning. Av samma skäl har anonym inte `search content` eller `access content overview`.
- **Avinstallation av en modul raderar config som beror på den.** En vy kan ha modulen kvar i `dependencies.module` fast ingen display använder den. Rensa beroendet i `config/sync` först, annars försvinner vyn.
- **Contact ska vara installerad** (kontaktformuläret), trots att statusrapporten kallar modulen avvecklad. "Protection disabled" för `settings.php` lokalt är en DDEV-begränsning, inte ett fel.
- **Uppladdning som "gör ingenting" på produktion men fungerar lokalt** beror troligen på serverns nginx-regel, se `DEPLOY.md` avsnitt j.

Fler fällor och besluten bakom varje funktion ligger i `.claude/rules/` och laddas när du läser filer i temat, de egna modulerna, `config/sync` eller `drift/`. Läs dem själv om du ändrar sådant bara via drush eller skalet.

## Öppet

- `composer audit` varnar för `masterminds/html5` 2.12.0. Drupal core 11.5.1 låser versionen, så rättelsen kommer med en core-uppdatering på servern.
- Lösenordsnollställningen för medlemmarna är medvetet inte gjord. Den hör ihop med lanseringsbeskedet till kören och är inte en teknisk migrering.
- Gamla flaggdata (modulen `flag`, fyra flaggor och koden `kalendarium_deltagande`, som inte är installerad) ligger kvar som säkerhetsnät efter bytet till `gob_attendance`. Städas när Mats-Olof säger till.
