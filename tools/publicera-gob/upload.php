<?php

/**
 * Puts the built files on the song. Run through drush php:script.
 *
 * Replaces the song's PDF and audio; other files are left alone.
 */

use Drupal\Core\File\FileExists;
use Drupal\node\Entity\Node;

$dir = $extra[0];
$manifest = json_decode(file_get_contents("$dir/manifest.json"), TRUE);

$matches = [];
foreach (\Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'musik']) as $node) {
  if (mb_strtolower(trim($node->label())) === mb_strtolower($manifest['title'])) {
    $matches[] = $node;
  }
}
if (count($matches) !== 1) {
  throw new \Exception(count($matches) . " sånger heter \"{$manifest['title']}\" på sajten. Inget ändrat.");
}
$node = $matches[0];

$keep = [];
$old = [];
foreach ($node->get('field_filer') as $item) {
  $file = $item->entity;
  $name = $file ? $file->getFilename() : '';
  if (preg_match('/\.(pdf|mp3|wav|m4a|takt\.json|mid|midi)$/i', $name)) {
    $old[] = $name;
  }
  else {
    $keep[] = $item->getValue();
  }
}

$new = [];
foreach ($manifest['files'] as $name) {
  $file = \Drupal::service('file.repository')
    ->writeData(file_get_contents("$dir/$name"), "private://noter/$name", FileExists::Replace);
  $new[] = ['target_id' => $file->id()];
}
$node->set('field_filer', array_merge($new, $keep));
$node->save();

echo 'Sången ' . $node->label() . ' (nod ' . $node->id() . ') har fått: ' . implode(', ', $manifest['files']) . PHP_EOL;
$removed = array_diff($old, $manifest['files']);
if ($removed) {
  echo 'Borttagna från sången: ' . implode(', ', $removed) . PHP_EOL;
}
