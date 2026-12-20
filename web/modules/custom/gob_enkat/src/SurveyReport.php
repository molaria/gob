<?php

namespace Drupal\gob_enkat;

/**
 * Builds the summary PDF from the survey CSV and mails it.
 *
 * Works on the anonymous CSV only. Nothing here knows who answered.
 */
class SurveyReport {

  // Layout in millimetres (A4).
  const MARGIN = 18;
  const WIDTH = 174;

  // Palette from the site's design tokens.
  const INK = [34, 41, 59];
  const MUTED = [90, 98, 116];
  const FAINT = [139, 145, 160];
  const LINE = [231, 223, 208];
  const PAPER = [253, 250, 244];
  const ACCENT = [112, 62, 132];
  const NAVY = [30, 51, 82];
  const DOTS = [[112, 62, 132], [217, 33, 58], [242, 172, 67], [30, 51, 82], [145, 42, 125]];

  protected ReportPdf $pdf;

  public function __construct(
    protected array $questions,
    protected array $columns,
  ) {}

  /**
   * Reads the CSV into a list of rows keyed by column name.
   */
  public static function readCsv(string $path): array {
    $handle = fopen($path, 'r');
    if ($handle === FALSE) {
      throw new \RuntimeException('Could not read the survey file.');
    }
    $rows = [];
    $header = NULL;
    while (($cells = fgetcsv($handle, 0, ';', '"', '')) !== FALSE) {
      if ($header === NULL) {
        // Drop the UTF-8 byte order mark from the first column name.
        $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cells[0]);
        $header = $cells;
        continue;
      }
      if ($cells === [NULL]) {
        continue;
      }
      $row = [];
      foreach ($header as $i => $name) {
        $text = $cells[$i] ?? '';
        // Undo the apostrophe that protects spreadsheets from formulas.
        if (preg_match("/^'[=+\\-@\t]/", $text)) {
          $text = substr($text, 1);
        }
        $row[$name] = $text;
      }
      $rows[] = $row;
    }
    fclose($handle);
    return $rows;
  }

  /**
   * Returns the finished PDF as a string.
   *
   * @param array $rows
   *   Survey rows from readCsv().
   * @param string $example
   *   Non-empty marks the report as an example and is shown as the reason.
   */
  public function build(array $rows, string $example = ''): string {
    $pdf = new ReportPdf('P', 'mm', 'A4');
    $this->pdf = $pdf;
    $pdf->SetMargins(self::MARGIN, self::MARGIN, self::MARGIN);
    $pdf->SetAutoPageBreak(TRUE, 20);
    $pdf->AliasNbPages();
    $pdf->footerLeft = 'Kören Gott och Blandat  |  Utvärdering hösten 2026  |  Svaren är anonyma';
    $pdf->exampleLabel = $example !== '' ? 'EXEMPEL' : '';
    $pdf->SetTitle(ReportPdf::enc('Utvärdering hösten 2026'));
    $pdf->SetAuthor(ReportPdf::enc('Kören Gott och Blandat'));
    $pdf->AddPage();

    $stats = $this->analyse($rows);
    $this->cover(count($rows), $stats, $example);

    $theme = NULL;
    foreach ($this->questions as $q) {
      if ($q['theme'] !== $theme) {
        $theme = $q['theme'];
        $this->themeHeading($theme);
      }
      $this->question($q, $stats[$q['slug']]);
    }
    return $pdf->Output('S');
  }

  /**
   * Counts and collects answers per question.
   */
  protected function analyse(array $rows): array {
    $stats = [];
    foreach ($this->questions as $q) {
      $slug = $q['slug'];
      $s = ['answered' => 0, 'counts' => [], 'mean' => NULL, 'texts' => [], 'other' => [], 'comments' => []];
      $sum = 0;
      foreach ($rows as $row) {
        $cell = trim($row[$slug] ?? '');
        if ($cell !== '') {
          $s['answered']++;
          if ($q['type'] === 'multi') {
            foreach (explode(' | ', $cell) as $value) {
              $s['counts'][$value] = ($s['counts'][$value] ?? 0) + 1;
            }
          }
          elseif ($q['type'] === 'text') {
            $s['texts'][] = $cell;
          }
          else {
            $s['counts'][$cell] = ($s['counts'][$cell] ?? 0) + 1;
            if ($q['type'] === 'scale') {
              $sum += (int) $cell;
            }
          }
        }
        foreach (['other' => '_annat', 'comments' => '_kommentar'] as $key => $suffix) {
          $extra = trim($row[$slug . $suffix] ?? '');
          if ($extra !== '') {
            $s[$key][] = $extra;
          }
        }
      }
      if ($q['type'] === 'scale' && $s['answered'] > 0) {
        $s['mean'] = $sum / $s['answered'];
      }
      $stats[$slug] = $s;
    }
    return $stats;
  }

  protected function pct(int $part, int $whole): string {
    return $whole > 0 ? round($part / $whole * 100) . ' %' : '0 %';
  }

  protected function num(float $value): string {
    return number_format($value, 1, ',', '');
  }

  protected function color(array $rgb, string $kind = 'text'): void {
    match ($kind) {
      'fill' => $this->pdf->SetFillColor(...$rgb),
      'draw' => $this->pdf->SetDrawColor(...$rgb),
      default => $this->pdf->SetTextColor(...$rgb),
    };
  }

  /**
   * Breaks the text into lines that fit the width in the current font.
   */
  protected function wrap(string $text, float $width): array {
    $lines = [];
    $current = '';
    foreach (preg_split('/\s+/u', trim($text)) as $word) {
      // A single word wider than the line is cut at character level.
      while ($this->pdf->GetStringWidth(ReportPdf::enc($word)) > $width) {
        $cut = mb_strlen($word);
        while ($cut > 1 && $this->pdf->GetStringWidth(ReportPdf::enc(mb_substr($word, 0, $cut))) > $width) {
          $cut--;
        }
        if ($current !== '') {
          $lines[] = $current;
          $current = '';
        }
        $lines[] = mb_substr($word, 0, $cut);
        $word = mb_substr($word, $cut);
      }
      $try = $current === '' ? $word : $current . ' ' . $word;
      if ($current !== '' && $this->pdf->GetStringWidth(ReportPdf::enc($try)) > $width) {
        $lines[] = $current;
        $current = $word;
      }
      else {
        $current = $try;
      }
    }
    if ($current !== '') {
      $lines[] = $current;
    }
    return $lines ?: [''];
  }

  /**
   * Starts a new page unless $height fits on the current one.
   */
  protected function ensure(float $height): void {
    if ($this->pdf->GetY() + $height > 297 - 20) {
      $this->pdf->AddPage();
    }
  }

  protected function cover(int $n, array $stats, string $example): void {
    $pdf = $this->pdf;
    $this->color(self::ACCENT, 'fill');
    $pdf->Rect(0, 0, 210, 58, 'F');
    // The five dots from the logotype, as a signature.
    foreach (self::DOTS as $i => $rgb) {
      $this->color([255, 253, 249], 'fill');
      $pdf->Dot(self::MARGIN + 2 + $i * 6.5, 17, 2.5);
      $this->color($rgb, 'fill');
      $pdf->Dot(self::MARGIN + 2 + $i * 6.5, 17, 1.8);
    }
    $pdf->SetFont('Helvetica', 'B', 10);
    $this->color([240, 231, 243]);
    $pdf->SetXY(self::MARGIN, 24);
    $pdf->Cell(self::WIDTH, 5, ReportPdf::enc('KÖREN GOTT OCH BLANDAT'), 0, 1);
    $pdf->SetFont('Helvetica', 'B', 30);
    $this->color([255, 253, 249]);
    $pdf->SetX(self::MARGIN);
    $pdf->Cell(self::WIDTH, 14, ReportPdf::enc('Utvärdering hösten 2026'), 0, 1);
    $pdf->SetFont('Helvetica', '', 12);
    $this->color([240, 231, 243]);
    $pdf->SetX(self::MARGIN);
    $pdf->Cell(self::WIDTH, 7, ReportPdf::enc('Sammanställning av körens enkät, 17-20 december'), 0, 1);

    $y = 66;
    if ($example !== '') {
      $this->color([249, 227, 228], 'fill');
      $this->color([194, 35, 51], 'draw');
      $pdf->SetLineWidth(0.3);
      $pdf->Rect(self::MARGIN, $y, self::WIDTH, 11, 'DF');
      $pdf->SetFont('Helvetica', 'B', 9.5);
      $this->color([126, 23, 33]);
      $pdf->SetXY(self::MARGIN + 3, $y + 1.5);
      $pdf->Cell(self::WIDTH - 6, 4, ReportPdf::enc('EXEMPEL'), 0, 1);
      $pdf->SetFont('Helvetica', '', 9);
      $pdf->SetX(self::MARGIN + 3);
      $pdf->Cell(self::WIDTH - 6, 4, ReportPdf::enc($example), 0, 1);
      $y += 17;
    }

    // Key figures.
    $helhet = $stats['nojd_helhet']['mean'] ?? NULL;
    $valkommen = $stats['valkommen']['mean'] ?? NULL;
    $fort = $stats['fortsatta'];
    $tiles = [
      ['Antal svar', (string) $n, 'som skickats in'],
      ['Nöjd med hösten', $helhet === NULL ? '-' : $this->num($helhet), 'i snitt, skala 1-5'],
      ['Fortsätter till våren', $this->pct($fort['counts']['Ja'] ?? 0, $fort['answered']), 'svarade Ja (' . ($fort['counts']['Ja'] ?? 0) . ' av ' . $fort['answered'] . ')'],
      ['Känner sig välkomna', $valkommen === NULL ? '-' : $this->num($valkommen), 'i snitt, skala 1-5'],
    ];
    $gap = 4;
    $w = (self::WIDTH - 3 * $gap) / 4;
    foreach ($tiles as $i => [$label, $value, $note]) {
      $x = self::MARGIN + $i * ($w + $gap);
      $this->color(self::PAPER, 'fill');
      $this->color(self::LINE, 'draw');
      $pdf->SetLineWidth(0.3);
      $pdf->Rect($x, $y, $w, 30, 'DF');
      $pdf->SetFont('Helvetica', 'B', 22);
      $this->color(self::ACCENT);
      $pdf->SetXY($x, $y + 4);
      $pdf->Cell($w, 10, ReportPdf::enc($value), 0, 1, 'C');
      $pdf->SetFont('Helvetica', 'B', 8.5);
      $this->color(self::INK);
      $pdf->SetXY($x, $y + 15);
      $pdf->Cell($w, 4, ReportPdf::enc($label), 0, 1, 'C');
      $pdf->SetFont('Helvetica', '', 7.5);
      $this->color(self::MUTED);
      $pdf->SetXY($x, $y + 20);
      $pdf->Cell($w, 4, ReportPdf::enc($note), 0, 1, 'C');
    }
    $y += 38;

    // The four 1-5 questions side by side as a quick overview.
    $pdf->SetXY(self::MARGIN, $y);
    $pdf->SetFont('Helvetica', 'B', 12);
    $this->color(self::INK);
    $pdf->Cell(self::WIDTH, 7, ReportPdf::enc('Betyg i korthet'), 0, 1);
    $pdf->SetFont('Helvetica', '', 8.5);
    $this->color(self::MUTED);
    $pdf->SetX(self::MARGIN);
    $pdf->Cell(self::WIDTH, 5, ReportPdf::enc('Snitt på en skala från 1 till 5. Alla frågor med skala visas här.'), 0, 1);
    $pdf->Ln(2);
    foreach ($this->questions as $q) {
      if ($q['type'] !== 'scale') {
        continue;
      }
      $mean = $stats[$q['slug']]['mean'];
      $this->barRow($q['title'], $mean === NULL ? 0 : $mean / 5, $mean === NULL ? 'Inga svar' : $this->num($mean) . ' av 5', 92);
    }
    $pdf->Ln(4);

    $pdf->SetFont('Helvetica', 'B', 12);
    $this->color(self::INK);
    $pdf->SetX(self::MARGIN);
    $pdf->Cell(self::WIDTH, 7, ReportPdf::enc('Så läser du rapporten'), 0, 1);
    $pdf->SetFont('Helvetica', '', 9.5);
    $this->color(self::MUTED);
    $text = 'Svaren sparas utan namn, konto, IP-adress eller tidpunkt och kan inte kopplas till någon. Ingen fråga var obligatorisk, så antalet svar varierar mellan frågorna. Staplarna visar antal svar och andel av dem som besvarade just den frågan. I frågor där man kunde välja flera alternativ kan andelarna tillsammans bli mer än 100 %. Fritextsvar och kommentarer återges ordagrant.';
    foreach ($this->wrap($text, self::WIDTH) as $line) {
      $pdf->SetX(self::MARGIN);
      $pdf->Cell(self::WIDTH, 4.8, ReportPdf::enc($line), 0, 1);
    }
    $pdf->AddPage();
  }

  protected function themeHeading(string $theme): void {
    $pdf = $this->pdf;
    $this->ensure(40);
    $pdf->Ln(4);
    $y = $pdf->GetY();
    $this->color(self::ACCENT, 'fill');
    $pdf->Rect(self::MARGIN, $y, self::WIDTH, 9, 'F');
    $pdf->SetFont('Helvetica', 'B', 13);
    $this->color([255, 253, 249]);
    $pdf->SetXY(self::MARGIN + 4, $y + 1.5);
    $pdf->Cell(self::WIDTH - 8, 6, ReportPdf::enc($theme), 0, 1);
    $pdf->SetY($y + 13);
  }

  protected function question(array $q, array $s): void {
    $pdf = $this->pdf;
    $pdf->SetFont('Helvetica', 'B', 10.5);
    $titleLines = $this->wrap($q['title'], self::WIDTH);
    $meta = 'Svar: ' . $s['answered'];
    // Keep the title together with at least the first rows.
    $this->ensure(count($titleLines) * 5.2 + 30);
    $this->color(self::INK);
    foreach ($titleLines as $line) {
      $pdf->SetX(self::MARGIN);
      $pdf->Cell(self::WIDTH, 5.2, ReportPdf::enc($line), 0, 1);
    }
    $pdf->SetFont('Helvetica', '', 8.5);
    $this->color(self::FAINT);
    $pdf->SetX(self::MARGIN);
    $pdf->Cell(self::WIDTH, 5, ReportPdf::enc($meta), 0, 1);
    $pdf->Ln(1);

    if ($s['answered'] === 0 && !$s['comments'] && !$s['other']) {
      $pdf->SetFont('Helvetica', 'I', 9);
      $this->color(self::MUTED);
      $pdf->SetX(self::MARGIN);
      $pdf->Cell(self::WIDTH, 5, ReportPdf::enc('Ingen har svarat på den här frågan.'), 0, 1);
      $pdf->Ln(5);
      return;
    }

    switch ($q['type']) {
      case 'scale':
        $this->scaleBars($q, $s);
        break;

      case 'choice':
        $this->countBars($q['options'], $s, $s['answered'], FALSE);
        break;

      case 'multi':
        $this->countBars($q['options'], $s, $s['answered'], !empty($q['compact']));
        break;

      case 'text':
        $this->quotes($s['texts']);
        break;
    }
    if ($s['other']) {
      $this->quotes($s['other'], 'Annat, vad?');
    }
    if ($s['comments']) {
      $this->quotes($s['comments'], 'Kommentarer');
    }
    $pdf->Ln(5);
  }

  protected function scaleBars(array $q, array $s): void {
    for ($i = 1; $i <= 5; $i++) {
      $label = $i . (isset($q['labels'][$i]) ? '  (' . $q['labels'][$i] . ')' : '');
      $count = $s['counts'][(string) $i] ?? 0;
      $this->barRow($label, $s['answered'] > 0 ? $count / $s['answered'] : 0, $count . ' (' . $this->pct($count, $s['answered']) . ')', 62);
    }
    if ($s['mean'] !== NULL) {
      $pdf = $this->pdf;
      $pdf->SetFont('Helvetica', 'B', 9);
      $this->color(self::ACCENT);
      $pdf->SetX(self::MARGIN);
      $pdf->Cell(self::WIDTH, 5, ReportPdf::enc('Snitt: ' . $this->num($s['mean']) . ' av 5'), 0, 1);
    }
  }

  /**
   * Bars for choice and multi questions, in defined order or by popularity.
   */
  protected function countBars(array $options, array $s, int $answered, bool $sorted): void {
    // PHP turns numeric-looking keys such as "4" into integers, so the keys
    // are put back to strings before they are compared with the options.
    $counts = [];
    foreach ($s['counts'] as $value => $count) {
      $counts[(string) $value] = $count;
    }
    // Answers that are no longer in the option list still count.
    foreach (array_keys($counts) as $value) {
      if (!in_array((string) $value, $options, TRUE)) {
        $options[] = (string) $value;
      }
    }
    if ($sorted) {
      // Long lists (songs): most votes first, and leave out the ones nobody picked.
      $options = array_filter($options, fn ($o) => ($counts[$o] ?? 0) > 0);
      usort($options, fn ($a, $b) => ($counts[$b] ?? 0) <=> ($counts[$a] ?? 0) ?: strcoll($a, $b));
    }
    foreach ($options as $option) {
      $count = $counts[$option] ?? 0;
      $this->barRow($option, $answered > 0 ? $count / $answered : 0, $count . ' (' . $this->pct($count, $answered) . ')', 78);
    }
  }

  /**
   * One row: label on the left, bar in the middle, numbers on the right.
   *
   * The numbers always repeat the bar, so nothing depends on colour alone.
   *
   * @param float $fraction
   *   Bar length from 0 to 1 of the full track.
   */
  protected function barRow(string $label, float $fraction, string $value, float $labelWidth): void {
    $pdf = $this->pdf;
    $pdf->SetFont('Helvetica', '', 9);
    $lines = $this->wrap($label, $labelWidth);
    $lineHeight = 4.4;
    $height = max(count($lines) * $lineHeight, 5.6) + 1.2;
    $this->ensure($height);
    $y = $pdf->GetY();
    $this->color(self::INK);
    foreach ($lines as $i => $line) {
      $pdf->SetXY(self::MARGIN, $y + 0.6 + $i * $lineHeight);
      $pdf->Cell($labelWidth, $lineHeight, ReportPdf::enc($line), 0, 0);
    }
    $trackX = self::MARGIN + $labelWidth + 2;
    $valueWidth = 24;
    $trackW = self::WIDTH - $labelWidth - 2 - $valueWidth;
    $barY = $y + ($height - 4.2) / 2;
    $this->color(self::LINE, 'fill');
    $pdf->Rect($trackX, $barY, $trackW, 4.2, 'F');
    if ($fraction > 0) {
      $this->color(self::ACCENT, 'fill');
      $pdf->Rect($trackX, $barY, max(0.8, $trackW * min(1, $fraction)), 4.2, 'F');
    }
    $pdf->SetFont('Helvetica', 'B', 8.5);
    $pdf->SetXY($trackX + $trackW + 1.5, $y + ($height - 4.4) / 2);
    $pdf->Cell($valueWidth - 1.5, 4.4, ReportPdf::enc($value), 0, 0, 'L');
    $pdf->SetY($y + $height);
  }

  /**
   * Free text answers, each in its own quiet box.
   */
  protected function quotes(array $texts, ?string $heading = NULL): void {
    $pdf = $this->pdf;
    if ($heading !== NULL) {
      $this->ensure(20);
      $pdf->Ln(1.5);
      $pdf->SetFont('Helvetica', 'B', 8.5);
      $this->color(self::MUTED);
      $pdf->SetX(self::MARGIN);
      $pdf->Cell(self::WIDTH, 5, ReportPdf::enc($heading . ' (' . count($texts) . ')'), 0, 1);
    }
    $pdf->SetFont('Helvetica', '', 9.5);
    foreach ($texts as $text) {
      $lines = $this->wrap($text, self::WIDTH - 9);
      $height = count($lines) * 4.7 + 4;
      $this->ensure($height + 2);
      $y = $pdf->GetY();
      $this->color(self::PAPER, 'fill');
      $pdf->Rect(self::MARGIN, $y, self::WIDTH, $height, 'F');
      $this->color(self::ACCENT, 'fill');
      $pdf->Rect(self::MARGIN, $y, 1.2, $height, 'F');
      $this->color(self::INK);
      foreach ($lines as $i => $line) {
        $pdf->SetXY(self::MARGIN + 5, $y + 2 + $i * 4.7);
        $pdf->Cell(self::WIDTH - 9, 4.7, ReportPdf::enc($line), 0, 0);
      }
      $pdf->SetY($y + $height + 2);
    }
  }

  /**
   * Builds a MIME message with the PDF attached, ready for sendmail -t.
   */
  public static function buildMime(string $from, string $to, string $subject, string $body, string $pdf, string $filename): string {
    $boundary = 'gob-' . bin2hex(random_bytes(8));
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $lines = [
      'From: ' . $from,
      'To: ' . $to,
      'Subject: ' . $encodedSubject,
      'Date: ' . date('r'),
      'MIME-Version: 1.0',
      'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
      '',
      '--' . $boundary,
      'Content-Type: text/plain; charset=UTF-8',
      'Content-Transfer-Encoding: base64',
      '',
      chunk_split(base64_encode($body), 76, "\r\n"),
      '--' . $boundary,
      'Content-Type: application/pdf; name="' . $filename . '"',
      'Content-Transfer-Encoding: base64',
      'Content-Disposition: attachment; filename="' . $filename . '"',
      '',
      chunk_split(base64_encode($pdf), 76, "\r\n"),
      '--' . $boundary . '--',
      '',
    ];
    return implode("\r\n", $lines);
  }

  /**
   * Hands the message to the local sendmail. Returns FALSE on failure.
   */
  public static function send(string $mime): bool {
    foreach (['/usr/sbin/sendmail', '/usr/bin/sendmail'] as $binary) {
      if (is_executable($binary)) {
        $process = proc_open([$binary, '-t', '-i'], [0 => ['pipe', 'r']], $pipes);
        if (!is_resource($process)) {
          return FALSE;
        }
        fwrite($pipes[0], $mime);
        fclose($pipes[0]);
        return proc_close($process) === 0;
      }
    }
    return FALSE;
  }

}
