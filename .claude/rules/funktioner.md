---
paths:
  - "web/themes/custom/gob/**"
  - "web/modules/custom/**"
  - "config/sync/views.view.*.yml"
  - "config/sync/field.*.yml"
---

# Beslut bakom funktionerna

Hur det är byggt framgår av koden. Här står det som är avsiktligt och inte ska "rättas".

## Kalendarium och anmälan

- Tre lägen är ett hårt krav: attending, declined och ej svarat. I `gob_attendance` betyder ingen rad "ej svarat"; tolka det aldrig som nej.
- Vyn `kalendarium` kör cache none, eftersom raderna skiljer sig per användare.
- Svarsknapparna uppdaterar kortet på plats (`attendance-ajax.js`, DOM-utbyte på `data-nid`). Länkarna måste fortsätta fungera som vanlig sidladdning utan JS eller vid fel.
- `/kalendarium/tidigare` visar bara status, inga svarsknappar.
- Närvarosidorna (`/gob/narvaro`) använder temats `gob/kalendarium`-bibliotek och samma gräns som kalendariet för vad som är kommande (midnatt idag). Ändra dem tillsammans.
- En post vid midnatt utan sluttid betyder att klockslag saknas och visas som "Heldag".

## Fika

- `field_fikafixare` på noden är datalagret, ingen egen tabell. Rutten `/fika/{node}/{ja|nej}` tar medvetet ingen användarparameter: man kan bara lägga till eller ta bort sig själv.
- Fika och anmälan hänger ihop: den som avanmäler sig tas bort från fikat, den som tar fikat utan att ha svarat blir anmäld, och en avanmäld kan inte ta fikat.

## Noter och konsertprogram

- Konsertprogrammet (`field_program` på termer i `datum_framforande`) och sångens Framförd-lista (`field_hepp`) synkas åt båda hållen i `gob_form`. Den sida som sparas gäller. En sång som läggs till från sin egen sida hamnar sist i programmet, och den dragna ordningen ändras inte.
- Programmet på termsidan är bara för inloggade (`gob_form_taxonomy_term_access`).
- Notregistret och låttipsen delar snabbsöket `notes-filter.js`.
- Stämmixerns spellista (`player.js`) följer nodens fältordning.
- Notlinjen i spelaren styrs av en tidsfil, `<namn>.takt.json`, som måste ha exakt samma namn som PDF:en den hör till. Saknas den visas noten utan linje.
- Tidsfiler görs bara för LilyPond-noter. Automatisk tolkning av andra PDF:er är prövad och släppt.
- `tools/publicera-gob/` bygger PDF, ljud och tidsfil ur LilyPond på Macen och lägger dem i lokala DDEV. Till produktionen krävs `DEPLOY.md` avsnitt e.
- `python3 -I tools/publicera-gob/nya.py` (`--visa` för att bara lista) bygger och skickar till produktionen de märkta sånger vars LilyPond-källa ändrats sedan de lades upp. Vilka versioner sajten har står i Drupals state `gob_publicera.sources`.
- `PrivateFileRevalidationSubscriber` låter webbläsaren återanvända noter och ljud, men frågan går alltid till Drupal så att åtkomsten prövas varje gång. Byt inte till en vanlig cachetid.

## Navigering för inloggade

- Inloggade har flikrad i stället för sidhuvud, utom på startsidan. Panelen "Mer" byggs ur menyerna `main` och `account`, så nya sidor läggs till i menyn och inte i mallen.
- Sidrubriken döljs visuellt på översiktssidor men finns kvar för skärmläsare (`gob_preprocess_page_title`).

## Utskick och utvärdering

- PDF:en av ett utskick byggs med dompdf i `gob_utskick` och använder typsnitten i temats `lib/pdfjs/standard_fonts/`. Ta inte bort dem om PDF.js byts ut.
- `/utvardering` läser `private://gob-utvardering/rapport.json`. Resultatet är bara för medlemmar och förrådet är publikt, så filen får aldrig committas.

## Publikt innehåll

- Vyn `konserter` på startsidan har node access-omskrivningen avstängd med flit: bocken `field_publik` avgör vad som blir publikt. `gob_vapn_default` öppnar samtidigt noden för anonyma, annars nekas bilden.
- `/info` är medvetet öppen för alla. Kortens ordning ligger i `field_weight` och dras direkt på sidan (`gob_infokort`). `draggableviews` provades och förkastades.
- `/historik` är publik.
- `/info`, `/historik` och kontaktsidan ser likadana ut för medlemmar och besökare (`_gob_reading_page()`, `reading.css`).
- Besökarnas sidhuvud (`public-header.html.twig`) har fasta länkar med flit: menylänkar är innehåll och följer inte med till produktion. Faktaraden och körfotot på startsidan redigeras på startsidans nod.

## Inloggning

- `gob_login_redirect` skickar till kalendariet efter vanlig inloggning, men lämnar engångslänkar ifred så att medlemmen når lösenordsformuläret.

## Bruksanvisningen

- Medlemmarnas PDF byggs från `manual/manual.html` med Playwright-skripten i samma katalog (gitignorerad). Ett kapitel per sidstart. Låttips är en adminfunktion och ska inte vara med. Den färdiga PDF:en måste laddas upp direkt på produktionssajten.
