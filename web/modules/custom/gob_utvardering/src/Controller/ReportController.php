<?php

namespace Drupal\gob_utvardering\Controller;

use Drupal\Component\Utility\Xss;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\Markup;

/**
 * Shows the survey report.
 */
class ReportController extends ControllerBase {

  /**
   * The repository is public and the results are for members only, so the
   * data file is uploaded to the private files directory by hand.
   */
  const DATA_FILE = 'private://gob-utvardering/rapport.json';

  /**
   * Builds the page.
   */
  public function view(): array {
    $report = is_readable(self::DATA_FILE)
      ? json_decode((string) file_get_contents(self::DATA_FILE), TRUE)
      : NULL;

    foreach ($report['sections'] ?? [] as $s => $section) {
      foreach ($section['cards'] as $c => $card) {
        foreach ($card['points'] ?? [] as $p => $point) {
          $report['sections'][$s]['cards'][$c]['points'][$p] = Markup::create(Xss::filter($point, ['strong']));
        }
      }
    }

    return [
      '#theme' => 'gob_utvardering',
      '#report' => $report,
      '#attached' => ['library' => ['gob/utvardering']],
      // The file can be replaced at any time without Drupal knowing.
      '#cache' => ['max-age' => 0],
    ];
  }

}
