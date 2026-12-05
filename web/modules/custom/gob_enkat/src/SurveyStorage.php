<?php

namespace Drupal\gob_enkat;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;

/**
 * Skriver enkätsvar till en CSV-fil, utan någon koppling till användaren.
 *
 * Här sparas aldrig användar-id, IP, tidpunkt eller sessionsdata.
 */
class SurveyStorage {

  /**
   * Fil utanför webbroten. Kan skrivas över lokalt med
   * $settings['gob_enkat_csv_path'] (se settings.php i DDEV).
   */
  const CSV_PATH = '/var/www/private/gob-enkat/svar.csv';

  public function __construct(
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * Sökvägen som används (konstanten om inget är överstyrt).
   */
  public function getPath(): string {
    return Settings::get('gob_enkat_csv_path', self::CSV_PATH);
  }

  /**
   * Lägger till en rad. Returnerar FALSE om filen inte gick att skriva.
   *
   * @param string[] $header
   *   Kolumnnamn, skrivs när filen är tom eller saknas.
   * @param string[] $row
   *   Värden i samma ordning som $header.
   */
  public function append(array $header, array $row): bool {
    $path = $this->getPath();
    $handle = @fopen($path, 'a+');
    if ($handle === FALSE) {
      return $this->fail();
    }
    // Låset hålls under hela skrivningen så att två svar inte blandas.
    if (!flock($handle, LOCK_EX)) {
      fclose($handle);
      return $this->fail();
    }
    $ok = TRUE;
    // Storleken läses efter att låset tagits, annars kan två anrop skriva
    // rubrikraden var sitt.
    clearstatcache(TRUE, $path);
    if (filesize($path) === 0) {
      // BOM gör att Excel och Numbers tolkar filen som UTF-8.
      $ok = fwrite($handle, "\xEF\xBB\xBF") !== FALSE
        && fputcsv($handle, $header, ';', '"', '') !== FALSE;
      @chmod($path, 0640);
    }
    $ok = $ok && fputcsv($handle, $row, ';', '"', '') !== FALSE;
    $ok = $ok && fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    return $ok ? TRUE : $this->fail();
  }

  /**
   * Loggar ett tekniskt fel, utan användaruppgifter.
   */
  protected function fail(): bool {
    $this->loggerFactory->get('gob_enkat')->error('Enkätfilen gick inte att skriva.');
    return FALSE;
  }

}
