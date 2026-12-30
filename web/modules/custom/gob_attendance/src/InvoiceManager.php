<?php

namespace Drupal\gob_attendance;

use Dompdf\Dompdf;
use Drupal\Component\Utility\Html;
use Drupal\Core\Database\Connection;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Issues and mails invoices in the congregation's name.
 *
 * The details are kept in state, not config: config is committed to a public
 * repository. Nothing is created or sent until they are all filled in.
 */
class InvoiceManager {

  public const STATE_KEY = 'gob_attendance.invoice';
  public const REQUIRED = ['name', 'address', 'org_no', 'payment', 'email'];

  public function __construct(protected Connection $database) {}

  public function settings(): array {
    return \Drupal::state()->get(self::STATE_KEY, []) + array_fill_keys([...self::REQUIRED, 'from', 'note', 'reference'], '') + ['first_number' => 1];
  }

  public function isReady(): bool {
    $settings = $this->settings();
    foreach (self::REQUIRED as $key) {
      if (trim((string) $settings[$key]) === '') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Creates the invoice if needed and mails it. TRUE when it has been sent.
   */
  public function issue(int $uid, int $nid): bool {
    $lock = \Drupal::lock();
    if (!$this->isReady() || !$lock->acquire('gob_invoice')) {
      return FALSE;
    }
    try {
      $number = $this->activeNumber($uid, $nid) ?? $this->create($uid, $nid);
      return $number !== NULL && $this->send($number);
    }
    catch (\Exception $e) {
      // A failed invoice must never break the sign-up; cron tries again.
      \Drupal::logger('gob_attendance')->error('Faktura för uid @uid misslyckades: @error', ['@uid' => $uid, '@error' => $e->getMessage()]);
      return FALSE;
    }
    finally {
      $lock->release('gob_invoice');
    }
  }

  /**
   * Handles every binding sign-up that still lacks a sent invoice.
   */
  public function sendPending(): void {
    if (!$this->isReady()) {
      return;
    }
    $bound = $this->database->select('gob_attendance', 'a')
      ->fields('a', ['uid', 'nid'])
      ->condition('binding', 1)
      ->orderBy('changed')
      ->execute();
    foreach ($bound as $row) {
      $this->issue((int) $row->uid, (int) $row->nid);
    }
  }

  /**
   * Marks the invoice as void and tells the treasurer.
   */
  public function revoke(int $uid, int $nid): ?int {
    $number = $this->activeNumber($uid, $nid);
    if ($number === NULL) {
      return NULL;
    }
    $this->database->update('gob_invoice')
      ->fields(['revoked' => time()])
      ->condition('number', $number)
      ->execute();
    $invoice = $this->load($number);
    $this->mail($this->settings()['email'], "Faktura $number ska krediteras", "Anmälan för {$invoice->name} är hävd. Faktura $number gäller inte längre.\n");
    return $number;
  }

  public function load(int $number): ?object {
    return $this->database->select('gob_invoice', 'i')->fields('i')->condition('number', $number)->execute()->fetchObject() ?: NULL;
  }

  public function all(): array {
    return $this->database->select('gob_invoice', 'i')
      ->fields('i', ['number', 'name', 'created', 'sent', 'revoked'])
      ->orderBy('number')
      ->execute()
      ->fetchAll();
  }

  protected function activeNumber(int $uid, int $nid): ?int {
    $number = $this->database->select('gob_invoice', 'i')
      ->fields('i', ['number'])
      ->condition('uid', $uid)
      ->condition('nid', $nid)
      ->condition('revoked', 0)
      ->execute()
      ->fetchField();
    return $number === FALSE ? NULL : (int) $number;
  }

  /**
   * Returns the new number, or NULL when something needed is missing.
   */
  protected function create(int $uid, int $nid): ?int {
    $entities = \Drupal::entityTypeManager();
    $node = $entities->getStorage('node')->load($nid);
    $user = $entities->getStorage('user')->load($uid);
    if (!$node || !$user || $node->get('field_bindande')->value != 1) {
      return NULL;
    }
    $address = $user->get('field_adress')->first();
    $missing = !$address?->address_line1 || !$address->postal_code || !$address->locality || !$user->getEmail();
    if ($missing || !$node->get('field_avgift')->value || !$node->get('field_betalas_senast')->value) {
      \Drupal::logger('gob_attendance')->warning('Ingen faktura för uid @uid: adress, e-post, avgift eller betalningsdag saknas.', ['@uid' => $uid]);
      return NULL;
    }

    $next = 1 + (int) $this->database->query('SELECT MAX(number) FROM {gob_invoice}')->fetchField();
    $number = max($next, (int) $this->settings()['first_number']);
    $name = trim("{$address->given_name} {$address->family_name}") ?: $user->getDisplayName();
    $this->database->insert('gob_invoice')
      ->fields([
        'number' => $number,
        'uid' => $uid,
        'nid' => $nid,
        'name' => $name,
        'created' => time(),
        'pdf' => $this->render($number, $name, $node, $user),
      ])
      ->execute();
    return $number;
  }

  protected function render(int $number, string $name, NodeInterface $node, UserInterface $user): string {
    $s = $this->settings();
    $address = $user->get('field_adress')->first();
    $e = static fn (string $text): string => nl2br(Html::escape($text));
    $buyer = implode("\n", array_filter([$name, $address->address_line1, $address->address_line2, "{$address->postal_code} {$address->locality}"]));
    $amount = number_format((int) $node->get('field_avgift')->value, 2, ',', ' ');
    $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
    $mark = trim($s['reference']) === ''
      ? "Ange fakturanummer $number vid betalning."
      : "Märk inbetalningen med <strong>Nr $number {$e($s['reference'])}</strong>.";
    $note = trim($s['note']) === '' ? '' : '<p>' . $e($s['note']) . '</p>';

    $html = '<meta charset="utf-8"><style>body{font-family:"DejaVu Sans";font-size:10pt;margin:20px}h1{font-size:20pt}'
      . 'table{width:100%;border-collapse:collapse}td,th{padding:6px 0;text-align:left;vertical-align:top}.r{text-align:right}'
      . '.lines th{border-bottom:1px solid #000}.sum td{border-top:1px solid #000;font-weight:bold}</style>'
      . "<table><tr><td><strong>{$e($s['name'])}</strong><br>{$e($s['address'])}<br>Org.nr {$e($s['org_no'])}<br>{$e($s['email'])}</td>"
      . "<td><h1>Faktura</h1>Nummer $number<br>Fakturadatum $today<br>Förfallodatum {$e($node->get('field_betalas_senast')->value)}<br><br>{$e($buyer)}</td></tr></table>"
      . '<br><table class="lines"><tr><th>Beskrivning</th><th class="r">Belopp, kr</th></tr>'
      . "<tr><td>Anmälningsavgift, {$e($node->label())}</td><td class=\"r\">$amount</td></tr>"
      . "<tr class=\"sum\"><td>Att betala</td><td class=\"r\">$amount</td></tr></table>"
      . "$note<h3>Betalning</h3><p>{$e($s['payment'])}<br>$mark</p>";

    $pdf = new Dompdf();
    $pdf->setPaper('A4');
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->render();
    return $pdf->output();
  }

  protected function send(int $number): bool {
    $invoice = $this->load($number);
    if ($invoice->sent) {
      return TRUE;
    }
    $user = \Drupal::entityTypeManager()->getStorage('user')->load($invoice->uid);
    if (!$user?->getEmail()) {
      return FALSE;
    }
    $s = $this->settings();
    $ok = $this->mail($user->getEmail(), "Faktura $number från {$s['name']}",
      "Hej!\n\nTack för din anmälan. Här kommer faktura $number som PDF.\n\nVänliga hälsningar\n{$s['name']}\n",
      $invoice->pdf, "faktura-$number.pdf", $s['email']);
    if ($ok) {
      $this->database->update('gob_invoice')->fields(['sent' => time()])->condition('number', $number)->execute();
    }
    return $ok;
  }

  /**
   * Core's mail plugin cannot attach files, so PHPMailer is used directly.
   */
  protected function mail(string $to, string $subject, string $body, ?string $pdf = NULL, string $filename = '', string $copy = ''): bool {
    $s = $this->settings();
    try {
      $mail = new PHPMailer(TRUE);
      $mail->isMail();
      $mail->CharSet = 'UTF-8';
      // The sender has to be on a domain the mail server may send for, or the
      // mail is rejected; replies go to the congregation.
      $mail->setFrom($s['from'] ?: \Drupal::config('system.site')->get('mail'), $s['name']);
      $mail->addReplyTo($s['email'], $s['name']);
      $mail->addAddress($to);
      if ($copy) {
        $mail->addBCC($copy);
      }
      $mail->Subject = $subject;
      $mail->Body = $body;
      if ($pdf !== NULL) {
        $mail->addStringAttachment($pdf, $filename, PHPMailer::ENCODING_BASE64, 'application/pdf');
      }
      return $mail->send();
    }
    catch (\Exception $e) {
      \Drupal::logger('gob_attendance')->error('Mejl kunde inte skickas: @error', ['@error' => $e->getMessage()]);
      return FALSE;
    }
  }

}
