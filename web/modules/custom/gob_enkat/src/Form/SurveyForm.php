<?php

namespace Drupal\gob_enkat\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Site\Settings;
use Drupal\gob_enkat\SurveyStorage;
use Drupal\user\UserDataInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Utvärderingsenkäten. Frågorna ligger i getQuestions().
 */
class SurveyForm extends FormBase {

  // Öppettider i tidszonen Europe/Stockholm.
  const OPENS = '2026-12-17 00:00:00';
  const CLOSES = '2026-12-20 23:59:59';
  const TIMEZONE = 'Europe/Stockholm';

  // Nyckel i user.data, i modulen gob_enkat.
  const MODULE = 'gob_enkat';
  const FLAG = 'answered';

  // Nyckeln för alternativet "Annat" i flervalsfrågor med eget textfält.
  const OTHER = 'Annat';

  public function __construct(
    protected UserDataInterface $userData,
    protected AccountProxyInterface $account,
    protected SurveyStorage $storage,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('user.data'),
      $container->get('current_user'),
      $container->get('gob_enkat.storage'),
    );
  }

  public function getFormId(): string {
    return 'gob_enkat_survey';
  }

  /**
   * Alla frågor, i den ordning de visas och sparas.
   *
   * Nycklar: slug (CSV-kolumn), theme, title, type (scale|choice|multi|text),
   * options (för choice/multi), labels (ändpunkter för scale) och other
   * (TRUE ger en extra kolumn <slug>_annat och ett textfält).
   */
  public static function getQuestions(): array {
    $scale = fn (string $slug, string $theme, string $title, string $low, string $high) => [
      'slug' => $slug, 'theme' => $theme, 'title' => $title, 'type' => 'scale',
      'labels' => [1 => $low, 5 => $high],
    ];
    $choice = fn (string $slug, string $theme, string $title, array $options) => [
      'slug' => $slug, 'theme' => $theme, 'title' => $title, 'type' => 'choice',
      'options' => $options,
    ];
    $multi = fn (string $slug, string $theme, string $title, array $options, bool $other = FALSE) => [
      'slug' => $slug, 'theme' => $theme, 'title' => $title, 'type' => 'multi',
      'options' => $options, 'other' => $other,
    ];
    $text = fn (string $slug, string $theme, string $title) => [
      'slug' => $slug, 'theme' => $theme, 'title' => $title, 'type' => 'text',
    ];

    $t1 = 'Helhet';
    $t2 = 'Ambitionsnivå';
    $t3 = 'Svårighetsgrad och repertoar';
    $t4 = 'Sångtillfällen och schema';
    $t5 = 'Övningarna och ledningen';
    $t6 = 'Noter, hemsida och administration';
    $t7 = 'Gemenskap';
    $t8 = 'Framåt';

    return [
      $scale('nojd_helhet', $t1, 'Hur nöjd är du med hösten som helhet?', 'Inte alls nöjd', 'Mycket nöjd'),
      $text('basta_stund', $t1, 'Vad var höstens bästa stund?'),
      $text('andra_en_sak', $t1, 'Om du fick ändra en sak, vad skulle det vara?'),

      $choice('ambition', $t2, 'Vilket påstående stämmer bäst för dig?', [
        'Jag sjunger främst för gemenskapen och glädjen',
        'Jag vill både ha trevligt och utvecklas',
        'Jag vill att kören satsar mer på kvalitet och utmaningar',
      ]),
      $choice('ovning_hemma', $t2, 'Hur mycket övar du hemma mellan övningarna?', [
        'Inte alls', 'Någon gång', 'Varje vecka', 'Flera gånger i veckan',
      ]),
      $choice('antal_framtraden', $t2, 'Skulle du vilja ha fler, färre eller lika många framträdanden?', [
        'Fler', 'Lika många', 'Färre',
      ]),
      $multi('storre_projekt', $t2, 'Vore du intresserad av ett större projekt?', [
        'Egen konsert', 'Körresa', 'Samarbete med andra körer', 'Nej, inte just nu',
      ]),

      $choice('svarighetsgrad', $t3, 'Hur upplever du svårighetsgraden på höstens sånger?', [
        'För lätt', 'Lagom', 'För svår',
      ]),
      $text('sanger_mest', $t3, 'Vilka sånger tyckte du mest om?'),
      $text('sanger_minst', $t3, 'Vilka sånger tyckte du minst om?'),
      $multi('musik_mer', $t3, 'Vilken sorts musik skulle du vilja sjunga mer av?', [
        'Psalmer och lovsång', 'Gospel', 'Pop och visor', 'Klassiskt', 'Julmusik', self::OTHER,
      ], TRUE),
      $choice('stamdelning', $t3, 'Hur mycket stämdelning vill du ha?', [
        '3-stämmigt', '4-stämmigt', '5-stämmigt eller mer',
      ]),

      $choice('framtraden_termin', $t4, 'Hur många framträdanden per termin är lagom för dig?', [
        '1–2', '3–4', 'Fler',
      ]),
      $choice('onsdagar', $t4, 'Är onsdagar fortfarande en bra dag för dig?', [
        'Ja', 'Nej', 'Ibland',
      ]),
      $choice('tiden', $t4, 'Är tiden 18.20–20.35, med fika först och sång från 18.50, bra för dig?', [
        'Ja', 'Nej, för tidigt', 'Nej, för sent',
      ]),
      $multi('missar_skal', $t4, 'Vad är det vanligaste skälet till att du missar en övning?', [
        'Arbete', 'Familj', 'Hälsa', 'För tröttsamt', self::OTHER,
      ], TRUE),

      $choice('tid_stamma', $t5, 'Får du tillräckligt med tid att lära dig din stämma under övningarna?', [
        'Ja', 'Nej',
      ]),
      $choice('feedback', $t5, 'Får du den feedback du behöver?', [
        'Ja', 'Delvis', 'Nej',
      ]),
      $scale('folja_dirigent', $t5, 'Hur lätt är det att följa dirigenten?', 'Svårt', 'Mycket lätt'),

      $choice('lyssning', $t6, 'Hur ofta använder du lyssningsexemplen på hemsidan?', [
        'Aldrig', 'Ibland', 'Ofta', 'Inför varje övning',
      ]),
      $scale('hitta_noter', $t6, 'Hur lätt är det att hitta noter och information på hemsidan?', 'Svårt', 'Mycket lätt'),
      $choice('anmalan_system', $t6, 'Fungerar systemet med anmälan och avanmälan bra för dig?', [
        'Ja', 'Delvis', 'Nej',
      ]),
      $choice('avgift', $t6, 'Hur upplever du avgiften på 600 kr per termin?', [
        'Låg', 'Rimlig', 'Hög',
      ]),

      $scale('valkommen', $t7, 'Känner du dig välkommen och sedd i kören?', 'Inte alls', 'Helt och hållet'),
      $choice('sociala', $t7, 'Skulle du vilja ha fler sociala aktiviteter utöver övningarna?', [
        'Ja', 'Nej', 'Kanske',
      ]),

      $choice('fortsatta', $t8, 'Tänker du fortsätta i kören till våren?', [
        'Ja', 'Tveksam', 'Nej',
      ]),
      $text('synpunkter', $t8, 'Har du andra synpunkter eller idéer?'),
    ];
  }

  /**
   * CSV-kolumner: en per fråga, "annat" direkt efter sin fråga.
   */
  public static function getColumns(): array {
    $columns = [];
    foreach (static::getQuestions() as $question) {
      $columns[] = $question['slug'];
      if (!empty($question['other'])) {
        $columns[] = $question['slug'] . '_annat';
      }
    }
    return $columns;
  }

  /**
   * Läget just nu: before, open eller closed.
   */
  protected function getPeriod(): string {
    // Lokal testväxel: $settings['gob_enkat_test_open'] = TRUE; i settings.php.
    if (Settings::get('gob_enkat_test_open', FALSE)) {
      return 'open';
    }
    $zone = new \DateTimeZone(self::TIMEZONE);
    $now = new \DateTimeImmutable('now', $zone);
    if ($now < new \DateTimeImmutable(self::OPENS, $zone)) {
      return 'before';
    }
    if ($now > new \DateTimeImmutable(self::CLOSES, $zone)) {
      return 'closed';
    }
    return 'open';
  }

  protected function hasAnswered(): bool {
    return (bool) $this->userData->get(self::MODULE, $this->account->id(), self::FLAG);
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    // Innehållet beror på tid och användare, så sidan får inte cachas.
    $form['#cache']['max-age'] = 0;

    $message = NULL;
    if ($form_state->get('submitted')) {
      $message = 'Tack för dina svar! Enkäten är nu inskickad.';
    }
    else {
      $period = $this->getPeriod();
      if ($period === 'before') {
        $message = 'Enkäten öppnar den 17 december.';
      }
      elseif ($period === 'closed') {
        $message = 'Enkäten är stängd. Tack till alla som svarade!';
      }
      elseif ($this->hasAnswered()) {
        $message = 'Tack, du har redan svarat på enkäten.';
      }
    }
    if ($message !== NULL) {
      $form['notice'] = ['#markup' => '<p class="gob-enkat-notice">' . $message . '</p>'];
      return $form;
    }

    $form['#attributes']['class'][] = 'gob-enkat-form';
    $form['#attached']['library'][] = 'gob_enkat/survey';
    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => 'Tack för att du tar dig tid! Enkäten tar cirka 6–8 minuter. Ingen fråga är obligatorisk – hoppa över det du inte vill svara på. Svaren sparas utan namn, användarkonto, IP-adress eller tidpunkt, så de kan inte kopplas till dig. Sista svarsdag är söndag 20 december.',
      '#attributes' => ['class' => ['gob-enkat-intro']],
    ];

    foreach (static::getQuestions() as $question) {
      $theme_key = 'theme_' . md5($question['theme']);
      if (!isset($form[$theme_key])) {
        $form[$theme_key] = ['#type' => 'fieldset', '#title' => $question['theme']];
      }
      $name = 'q_' . $question['slug'];
      $element = ['#title' => $question['title'], '#required' => FALSE];
      switch ($question['type']) {
        case 'scale':
          $element += [
            '#type' => 'radios',
            '#options' => array_combine(range(1, 5), range(1, 5)),
            '#description' => '1 = ' . $question['labels'][1] . ', 5 = ' . $question['labels'][5],
            '#attributes' => ['class' => ['gob-enkat-scale']],
            '#wrapper_attributes' => ['class' => ['gob-enkat-scale']],
          ];
          break;

        case 'choice':
          $element += ['#type' => 'radios', '#options' => array_combine($question['options'], $question['options'])];
          break;

        case 'multi':
          $element += ['#type' => 'checkboxes', '#options' => array_combine($question['options'], $question['options'])];
          break;

        case 'text':
          $element += ['#type' => 'textarea', '#rows' => 3];
          break;
      }
      $form[$theme_key][$name] = $element;

      if (!empty($question['other'])) {
        // Textfältet visas bara när "Annat" är ikryssat.
        $form[$theme_key][$name . '_annat'] = [
          '#type' => 'textfield',
          '#title' => 'Annat, vad?',
          '#maxlength' => 255,
          '#states' => ['visible' => [':input[name="' . $name . '[' . self::OTHER . ']"]' => ['checked' => TRUE]]],
        ];
      }
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => 'Skicka in'];
    return $form;
  }

  /**
   * Plockar ut svaren som en rad i kolumnordning. Tom rad = inget besvarat.
   */
  protected function collectRow(FormStateInterface $form_state): array {
    $row = [];
    foreach (static::getQuestions() as $question) {
      $name = 'q_' . $question['slug'];
      $value = $form_state->getValue($name);
      $other = '';
      switch ($question['type']) {
        case 'multi':
          $chosen = array_values(array_filter((array) $value));
          $cell = implode(' | ', $chosen);
          // Texten räknas bara om "Annat" faktiskt är ikryssat.
          if (!empty($question['other']) && in_array(self::OTHER, $chosen, TRUE)) {
            $other = $this->cleanText((string) $form_state->getValue($name . '_annat'));
          }
          break;

        case 'text':
          $cell = $this->cleanText((string) $value);
          break;

        default:
          $cell = (string) ($value ?? '');
      }
      $row[$question['slug']] = $cell;
      if (!empty($question['other'])) {
        $row[$question['slug'] . '_annat'] = $other;
      }
    }
    return $row;
  }

  /**
   * Gör fritext säker för kalkylprogram.
   */
  protected function cleanText(string $text): string {
    // Radbrytningar blir mellanslag så att en rad alltid är en post.
    $text = preg_replace('/[\r\n]+/', ' ', $text);
    $text = trim($text, " \r\n");
    // Skydd mot formelinjektion: apostrof först om cellen kan tolkas som formel.
    if ($text !== '' && strpbrk($text[0], "=+-@\t") !== FALSE) {
      $text = "'" . $text;
    }
    return $text;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    // Kontrolleras igen här: tiden kan ha gått ut eller ett svar kan ha
    // skickats från en annan flik sedan formuläret öppnades.
    if ($this->getPeriod() !== 'open') {
      $form_state->setErrorByName('', 'Enkäten är inte öppen just nu.');
      return;
    }
    if ($this->hasAnswered()) {
      $form_state->setErrorByName('', 'Du har redan svarat på enkäten.');
      return;
    }
    if (!array_filter($this->collectRow($form_state), fn ($cell) => $cell !== '')) {
      $form_state->setErrorByName('', 'Formuläret var tomt. Svara på minst en fråga och skicka in igen.');
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $row = $this->collectRow($form_state);
    if (!$this->storage->append(static::getColumns(), array_values($row))) {
      $this->messenger()->addError('Det gick inte att spara dina svar. Försök igen om en stund.');
      $form_state->setRebuild(TRUE);
      return;
    }
    // Flaggan sätts först när CSV-skrivningen har lyckats.
    $this->userData->set(self::MODULE, $this->account->id(), self::FLAG, 1);
    $form_state->set('submitted', TRUE);
    $form_state->setRebuild(TRUE);
  }

}
