<?php

/**
 * @file
 * One-time content fixes run by "drush deploy" after config import.
 */

/**
 * Fills the fact strip on the front page with what the info page says.
 */
function gob_form_deploy_startsida_fakta(): string {
  $storage = \Drupal::entityTypeManager()->getStorage('node');
  $values = [
    'field_start_ovning' => 'Onsdagar 18.20–20.35',
    'field_start_plats' => 'Equmeniakyrkan Betel, Örebro',
    'field_start_avgift' => '600 kr per termin',
  ];
  $count = 0;
  foreach ($storage->loadByProperties(['type' => 'startsida']) as $node) {
    foreach ($values as $field => $value) {
      if ($node->get($field)->isEmpty()) {
        $node->set($field, $value);
      }
    }
    $node->save();
    $count++;
  }
  return $count . ' startsida fick faktaraden.';
}
