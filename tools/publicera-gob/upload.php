<?php

/**
 * Puts the built files on the song. Run through drush php:script.
 *
 * Replaces the song's PDF and audio; other files are left alone.
 * With a second argument "prov" it only reports what would change.
 */

use Drupal\Core\File\FileExists;
use Drupal\node\Entity\Node;

$dir = $extra[0];
$dry_run = ($extra[1] ?? '') === 'prov';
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

if ($dry_run) {
  echo 'Sången ' . $node->label() . ' (nod ' . $node->id() . ')' . PHP_EOL;
  echo '  ersätts:  ' . (implode(', ', array_intersect($old, $manifest['files'])) ?: '-') . PHP_EOL;
  echo '  nytt:     ' . (implode(', ', array_diff($manifest['files'], $old)) ?: '-') . PHP_EOL;
  echo '  TAS BORT: ' . (implode(', ', array_diff($old, $manifest['files'])) ?: '-') . PHP_EOL;
  return;
}

$new = [];
foreach ($manifest['files'] as $name) {
  $file = \Drupal::service('file.repository')
    ->writeData(file_get_contents("$dir/$name"), "private://noter/$name", FileExists::Replace);
  $new[] = ['target_id' => $file->id()];
}
$node->set('field_filer', array_merge($new, $keep));
$node->save();

// Remembered so that nya.py can tell which songs have changed since.
if (isset($manifest['source'])) {
  $sources = \Drupal::state()->get('gob_publicera.sources', []);
  $sources[mb_strtolower($manifest['title'])] = $manifest['source'];
  \Drupal::state()->set('gob_publicera.sources', $sources);
}

echo 'Sången ' . $node->label() . ' (nod ' . $node->id() . ') har fått: ' . implode(', ', $manifest['files']) . PHP_EOL;
$removed = array_diff($old, $manifest['files']);
if ($removed) {
  echo 'Borttagna från sången: ' . implode(', ', $removed) . PHP_EOL;
}
