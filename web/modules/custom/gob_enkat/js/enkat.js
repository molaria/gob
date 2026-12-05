/**
 * @file
 * Lägger till "Rensa mitt val" under varje enkätfråga med radioknappar.
 *
 * Inga frågor är obligatoriska, och ett radioval går annars inte att ångra.
 * Utan JS fungerar enkäten som vanligt, bara utan knappen.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.gobEnkatClear = {
    attach(context) {
      once('gob-enkat-clear', '.gob-enkat-form .form-radios', context).forEach((group) => {
        const radios = group.querySelectorAll('input[type="radio"]');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'gob-enkat-clear';
        button.textContent = 'Rensa mitt val';

        const update = () => {
          button.hidden = !Array.from(radios).some((radio) => radio.checked);
        };

        button.addEventListener('click', () => {
          radios.forEach((radio) => { radio.checked = false; });
          // Programmatisk ändring ger ingen change-händelse, och #states
          // (kommentarsfältet) lyssnar på just den, per radioknapp.
          radios.forEach((radio) => radio.dispatchEvent(new Event('change', { bubbles: true })));
          update();
        });
        radios.forEach((radio) => radio.addEventListener('change', update));

        group.after(button);
        update();
      });
    },
  };
})(Drupal, once);
