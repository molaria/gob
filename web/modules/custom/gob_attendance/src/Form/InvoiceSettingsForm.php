<?php

namespace Drupal\gob_attendance\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\gob_attendance\InvoiceManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The congregation's details and the list of issued invoices.
 */
class InvoiceSettingsForm extends FormBase {

  public function __construct(protected InvoiceManager $invoices) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('gob_attendance.invoices'));
  }

  public function getFormId(): string {
    return 'gob_invoice_settings';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $s = $this->invoices->settings();
    $form['status'] = [
      '#markup' => $this->invoices->isReady()
        ? '<p><strong>Fakturering är påslagen.</strong> Nya anmälningar faktureras direkt.</p>'
        : '<p><strong>Inga fakturor skickas</strong> förrän alla obligatoriska fält är ifyllda.</p>',
    ];
    $fields = [
      'name' => ['textfield', 'Avsändarens namn'],
      'address' => ['textarea', 'Adress'],
      'org_no' => ['textfield', 'Organisationsnummer'],
      'payment' => ['textarea', 'Betalningsuppgifter (bankgiro eller Swish)'],
      'reference' => ['textfield', 'Märk inbetalningen med (”Nr” och fakturanumret sätts före)'],
      'email' => ['email', 'Kassörens e-post (får kopia och svar)'],
      'from' => ['email', 'Avsändaradress för fakturamejlen (tom: sajtens adress)'],
      'note' => ['textarea', 'Text på fakturan, till exempel om moms'],
      'first_number' => ['number', 'Första fakturanummer'],
    ];
    foreach ($fields as $key => [$type, $label]) {
      $form[$key] = ['#type' => $type, '#title' => $label, '#default_value' => $s[$key], '#required' => in_array($key, InvoiceManager::REQUIRED, TRUE)];
    }
    $form['first_number']['#min'] = 1;
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => 'Spara'];

    $rows = [];
    foreach ($this->invoices->all() as $invoice) {
      $status = $invoice->revoked ? 'Hävd' : ($invoice->sent ? 'Mejlad' : 'Väntar på utskick');
      $rows[] = [
        ['data' => ['#type' => 'link', '#title' => $invoice->number, '#url' => Url::fromRoute('gob_attendance.invoice_pdf', ['number' => $invoice->number])]],
        $invoice->name,
        $status,
      ];
    }
    $form['list'] = ['#type' => 'table', '#caption' => 'Skapade fakturor', '#header' => ['Nummer', 'Medlem', 'Status'], '#rows' => $rows, '#empty' => 'Inga fakturor ännu.'];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $values = [];
    foreach (array_keys($this->invoices->settings()) as $key) {
      $values[$key] = trim((string) $form_state->getValue($key));
    }
    \Drupal::state()->set(InvoiceManager::STATE_KEY, $values);
    $this->messenger()->addStatus('Uppgifterna är sparade. Väntande fakturor skickas vid nästa schemalagda körning.');
  }

}
