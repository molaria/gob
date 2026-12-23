---
paths:
  - "drift/**"
  - ".github/workflows/**"
  - ".ddev/**"
  - "DEPLOY.md"
---

# Ändringar i driftflödet

- Läs `DEPLOY.md` först och håll den i fas med skripten.
- Kör `drift/test/kor-alla.sh` efter varje ändring i `drift/`. Mac-delen måste klara macOS bash 3.2.
- `drift/drupal-uppdatera.sh` körs för alla Drupal-sajter på servern, inte bara gob.
- Rutiner ska vara säkra av sig själva. Det som inte kan automatiseras säkert ska stoppa innan något ändras, med ett meddelande som säger vad som är fel och vilket kommando som löser det. Mats-Olof ska inte behöva minnas extra steg.
- Serverspecifika värden hör hemma i `drift/miljo.local.sh` (ogitad), inte i skripten.
