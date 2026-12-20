<?php

namespace Drupal\gob_enkat;

/**
 * FPDF with the survey report's footer and a few drawing helpers.
 *
 * FPDF only handles single-byte text, so everything printed goes through
 * enc() first (UTF-8 to Windows-1252, which covers Swedish letters and the
 * en dash).
 */
class ReportPdf extends \FPDF {

  /** Text shown at the left of the footer. */
  public string $footerLeft = '';

  /** Marks every page as an example when set. */
  public string $exampleLabel = '';

  public static function enc(string $text): string {
    $out = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
    return $out === FALSE ? '' : $out;
  }

  public function Footer(): void {
    $this->SetY(-13);
    $this->SetDrawColor(231, 223, 208);
    $this->SetLineWidth(0.2);
    $this->Line(18, $this->GetY(), 192, $this->GetY());
    $this->SetY(-11);
    $this->SetFont('Helvetica', '', 8);
    $this->SetTextColor(139, 145, 160);
    $left = $this->footerLeft . ($this->exampleLabel !== '' ? '  |  ' . $this->exampleLabel : '');
    $this->SetX(18);
    $this->Cell(120, 5, self::enc($left), 0, 0, 'L');
    $this->Cell(54, 5, self::enc('Sida ' . $this->PageNo() . ' av {nb}'), 0, 0, 'R');
  }

  /**
   * Filled circle, used for the logotype dots.
   */
  public function Dot(float $cx, float $cy, float $r): void {
    $k = $this->k;
    $h = $this->h;
    $m = 0.5522847498;
    $f =fn (float $v) => sprintf('%.2F', $v);
    $out = $f(($cx + $r) * $k) . ' ' . $f(($h - $cy) * $k) . ' m ';
    $segments = [
      [$cx + $r, $cy - $m * $r, $cx + $m * $r, $cy - $r, $cx, $cy - $r],
      [$cx - $m * $r, $cy - $r, $cx - $r, $cy - $m * $r, $cx - $r, $cy],
      [$cx - $r, $cy + $m * $r, $cx - $m * $r, $cy + $r, $cx, $cy + $r],
      [$cx + $m * $r, $cy + $r, $cx + $r, $cy + $m * $r, $cx + $r, $cy],
    ];
    foreach ($segments as $s) {
      $out .= $f($s[0] * $k) . ' ' . $f(($h - $s[1]) * $k) . ' '
        . $f($s[2] * $k) . ' ' . $f(($h - $s[3]) * $k) . ' '
        . $f($s[4] * $k) . ' ' . $f(($h - $s[5]) * $k) . ' c ';
    }
    $this->_out($out . 'f');
  }

}
