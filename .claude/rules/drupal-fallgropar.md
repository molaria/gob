---
paths:
  - "web/themes/custom/**"
  - "web/modules/custom/**"
  - "config/sync/**"
---

# Fallgropar i Drupal 11

## Twig

- `.entity` på ett tomt referensfält returnerar värdnoden via `getEntity()`. Använd `.0.entity`. `.value` kan på samma sätt ge en array, använd `.0.value`.
- Sandboxen tillåter inte `.count` på fältlistor. Använd `|length`.
- Mallar som läser refererade entiteter direkt (`item.entity`, `node.field_filer`) får inte med deras cache-taggar, så sidan visar gammalt innehåll tills cachen rensas. Lägg till taggarna i preprocess, som i `gob_preprocess_taxonomy_term`.

## Views

- En ny display ärver tyst huvuddisplayens `filters`, `sorts`, `footer`, `empty`, `title` och `path` om inte varje överskriven sektion också sätts till `false` i `display_options.defaults`. Den lagrade configen ser rätt ut; felet syns bara i renderad HTML.
- Exkluderade fält (`exclude: true`) når aldrig radmallen. Därför måste `edit_node` i vyn `musik` vara `exclude: false`.
- Ett fält byggt på `BulkForm` (t.ex. draggableviews) lägger hela displayen i ett `<form>`, även när fältet är exkluderat. Det bryter grid och flex som väntar sig `.views-row` direkt under `.view-content`. Använd sådana fält bara i en egen tabelldisplay.
- `flag_flagged` renderar strängen `0` eller `1`, aldrig tomt. Jämför mot `'1'`.

## PHP och data

- Datum lagras i UTC. Konvertera via Europe/Stockholm när de skapas, eftersom sommar- och vintertid skiljer.
- `Url::fromRoute(...)->toString()` för en rutt med `_csrf_token` ger en platshållare som bara ersätts i renderpipelinen. Ska token in i `drupalSettings` eller liknande: `\Drupal::csrfToken()->get($path)`, där `$path` är ruttens sökväg utan inledande snedstreck.
- `locale:update` rör aldrig översättningar som är sparade som anpassade. Felaktig svensk text där måste rättas för hand.
- `hook_deploy_NAME()` körs i bokstavsordning, inte i den ordning de står i filen. Bygger ett hook på ett annat måste namnet sortera efter det.
- `block.block.*` undantas av config_ignore, så blockplacering följer inte med `config:import`.
