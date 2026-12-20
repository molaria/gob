<?php

/**
 * @file
 * Builds the survey summary PDF and mails it. Run with drush php:script.
 *
 * Normal run (from cron, after the survey has closed): reads the real CSV,
 * mails the report once and leaves a marker file so a second run does nothing.
 *
 * Environment variables for tests:
 *   GOB_ENKAT_CSV      Read this CSV instead of the real one.
 *   GOB_ENKAT_EXAMPLE  Text that marks the report as an example. Skips the
 *                      "survey must be closed" check and the marker file.
 *   GOB_ENKAT_OUT      Write the PDF to this path and send nothing.
 *   GOB_ENKAT_MIME     Write the finished mail to this path and send nothing.
 */

use Drupal\gob_enkat\Form\SurveyForm;
use Drupal\gob_enkat\SurveyReport;

const GOB_ENKAT_REPORT_TO = 'mol@e-pro.se';
const GOB_ENKAT_REPORT_FROM = 'Kören Gott och Blandat <mol@e-pro.se>';

$example = (string) getenv('GOB_ENKAT_EXAMPLE');
$marker = (getenv('HOME') ?: sys_get_temp_dir()) . '/.gob-enkat-rapport-skickad';

if ($example === '') {
  if (SurveyForm::getPeriod() !== 'closed') {
    echo "Enkäten har inte stängt än. Ingen rapport skickad.\n";
    return;
  }
  if (is_file($marker)) {
    echo "Rapporten är redan skickad ($marker finns). Inget gjort.\n";
    return;
  }
}

$path = getenv('GOB_ENKAT_CSV') ?: \Drupal::service('gob_enkat.storage')->getPath();
$rows = SurveyReport::readCsv($path);
if (!$rows) {
  echo "Inga svar i filen. Ingen rapport skickad.\n";
  return;
}

$report = new SurveyReport(SurveyForm::getQuestions(), SurveyForm::getColumns());
$pdf = $report->build($rows, $example);
$count = count($rows);

if ($out = getenv('GOB_ENKAT_OUT')) {
  file_put_contents($out, $pdf);
  echo "PDF skriven till $out ($count svar).\n";
  return;
}

$body = ($example !== '' ? "EXEMPEL: $example\n\n" : '')
  . "Hej!\n\nBifogat finns sammanställningen av utvärderingen hösten 2026.\n"
  . "Antal svar: $count.\n\n"
  . "Rapporten bygger bara på den anonyma svarsfilen och skapades automatiskt "
  . date('Y-m-d H:i') . ".\n";
$mime = SurveyReport::buildMime(
  GOB_ENKAT_REPORT_FROM,
  GOB_ENKAT_REPORT_TO,
  ($example !== '' ? 'EXEMPEL: ' : '') . 'Utvärdering hösten 2026: sammanställning (' . $count . ' svar)',
  $body,
  $pdf,
  'utvardering-hosten-2026.pdf',
);

if ($mimeOut = getenv('GOB_ENKAT_MIME')) {
  file_put_contents($mimeOut, $mime);
  echo "Mejlet skrivet till $mimeOut ($count svar).\n";
  return;
}

if (!SurveyReport::send($mime)) {
  fwrite(STDERR, "Mejlet kunde inte skickas.\n");
  exit(1);
}
if ($example === '') {
  touch($marker);
}
echo "Rapporten mejlad till " . GOB_ENKAT_REPORT_TO . " ($count svar).\n";
