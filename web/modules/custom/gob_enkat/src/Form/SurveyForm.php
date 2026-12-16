<?php

namespace Drupal\gob_enkat\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Site\Settings;
use Drupal\gob_enkat\AttendanceSummary;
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
    protected AttendanceSummary $attendanceSummary,
    protected LockBackendInterface $lock,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('user.data'),
      $container->get('current_user'),
      $container->get('gob_enkat.storage'),
      $container->get('gob_enkat.attendance_summary'),
      $container->get('lock'),
    );
  }

  public function getFormId(): string {
    return 'gob_enkat_survey';
  }

  /**
   * Alla frågor, i den ordning de visas och sparas.
   *
   * Nycklar: slug (CSV-kolumn), theme, title, type (scale|choice|multi|text),
   * options (för choice/multi), compact (tätare layout för långa listor),
   * labels (ändpunkter för scale), other
   * (TRUE ger en extra kolumn <slug>_annat och ett textfält) och comment
   * (TRUE på choice ger en kolumn <slug>_kommentar och ett frivilligt
   * kommentarsfält som visas när man har gjort sitt val) och description
   * (på choice: en hjälptext mellan frågan och alternativen, får innehålla
   * <strong>).
   */
  public static function getQuestions(): array {
    $scale = fn (string $slug, string $theme, string $title, string $low, string $high) => [
      'slug' => $slug, 'theme' => $theme, 'title' => $title, 'type' => 'scale',
      'labels' => [1 => $low, 5 => $high],
    ];
    $choice = fn (string $slug, string $theme, string $title, array $options, bool $comment = FALSE, ?string $description = NULL) => [
      'slug' => $slug, 'theme' => $theme, 'title' => $title, 'type' => 'choice',
      'options' => $options, 'comment' => $comment, 'description' => $description,
    ];
    $multi = fn (string $slug, string $theme, string $title, array $options, bool $other = FALSE, bool $compact = FALSE) => [
      'slug' => $slug, 'theme' => $theme, 'title' => $title, 'type' => 'multi',
      'options' => $options, 'other' => $other, 'compact' => $compact,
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

      $choice('ambition', $t2, 'Hur ambitiös tycker du att kören ska vara?', [
        'Mycket ambitiös. Vi ska ställa höga krav och bli riktigt bra.',
        'Ganska ambitiös, med en blandning av svårare och enklare arrangemang.',
        'Inte så ambitiös, det är viktigare att ha kul med blandad repertoar.',
        'Mindre ambitiös. Gemenskapen är det viktigaste för mig.',
      ]),
      $choice('prioritet', $t2, 'Kören blir bäst när alla är på plats. Hur ser du på ditt eget deltagande?', [
        'Övningarna går före det mesta. Jag är med om det inte är helt omöjligt.',
        'Jag prioriterar övningarna, men kan behöva missa någon gång per termin.',
        'Jag kommer när det passar. Ibland går annat före.',
        'Jag har svårt att prioritera övningarna just nu.',
      ]),
      $choice('ovning_hemma', $t2, 'Hur mycket övar du hemma mellan övningarna?', [
        'Flera gånger i veckan', 'Varje vecka', 'Någon gång', 'Inte alls',
      ]),
      $choice('storre_projekt', $t2, 'Skulle du kunna tänka dig att lägga extra tid, till exempel en helg eller några extra övningar, på ett större projekt?', [
        'Ja, gärna', 'Ja, om det passar', 'Nej',
      ]),

      $choice('svarighetsgrad', $t3, 'Hur upplever du svårighetsgraden på höstens sånger?', [
        'För lätt', 'Lagom', 'För svår',
      ], TRUE),
      $multi('sanger_mest', $t3, 'Vi har sjungit dessa sånger under höstterminen. Vilka sånger tyckte du mest om?', static::getSongs(), FALSE, TRUE),
      $multi('sanger_minst', $t3, 'Vilka sånger tyckte du minst om?', static::getSongs(), FALSE, TRUE),
      $choice('stamdelning', $t3, 'Hur mycket stämdelning vill du ha?', [
        '5-stämmigt eller mer', '4-stämmigt', '3-stämmigt',
      ]),
      $choice('konsert_april', $t3, 'Lördag 10 april har vi nästa konsert. Vad vill du att den ska innehålla?', [
        'Enbart musikallåtar, 12 stycken (krävande)',
        'Musikallåtar blandat med redan känd repertoar (medel)',
        'Enbart redan känd repertoar (lättare)',
      ]),

      $choice('framtraden_termin', $t4, 'Hur många framträdanden per termin är lagom för dig?', [
        '> 4', '4', '3', '2', '1',
      ]),
      $choice('onsdagar', $t4, 'Är onsdagar fortfarande en bra dag för dig?', [
        'Ja', 'Nej',
      ]),
      $choice('tiden', $t4, 'Är tiden 18.20–20.35, med fika först och sång från 18.50, bra för dig?', [
        'Ja', 'Nej, för tidigt', 'Nej, för sent',
      ]),
      $multi('missar_skal', $t4, 'Vad är det vanligaste skälet till att du missar en övning?', [
        'Arbete', 'Familj', 'Hälsa', 'Jag är för trött efter dagen', self::OTHER,
      ], TRUE),

      $choice('tid_stamma', $t5, 'Får du tillräckligt med tid att lära dig din stämma under övningarna?', [
        'Ja', 'Nej',
      ]),
      $choice('feedback', $t5, 'Får du den feedback du behöver?', [
        'Ja', 'Delvis', 'Nej',
      ]),
      $scale('folja_dirigent', $t5, 'Hur lätt är det att följa dirigenten?', 'Svårt', 'Mycket lätt'),

      $choice('lyssning', $t6, 'Hur ofta använder du lyssningsexemplen på hemsidan?', [
        'Inför varje övning', 'Ofta', 'Ibland', 'Aldrig',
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
        'Ja', 'Kanske', 'Nej',
      ]),

      $choice('fortsatta', $t8, 'Tänker du fortsätta i kören till våren?', [
        'Ja', 'Tveksam', 'Nej',
      ]),
      $choice('aland_maj', $t8, 'Vill du åka med till Åland 22–23 maj?', [
        'Ja', 'Nej',
      ], description: 'Prisuppgift saknas i dagsläget. Utgå från att vi reser till självkostnadspris. <strong>Observera att detta INTE är en anmälan utan en undersökning av intresse.</strong>'),
      $text('synpunkter', $t8, 'Har du andra synpunkter eller idéer?'),
    ];
  }

  /**
   * Alla sånger som övats och sjungits hösten 2026, i bokstavsordning.
   *
   * Används av båda sångfrågorna. Ändra här om listan ska justeras.
   */
  public static function getSongs(): array {
    return [
      'Adventsljus',
      'Afrikansk bön',
      "Ain't No Mountain High Enough",
      'Bring Him Home',
      'Christmas Lullaby',
      'Dotter Sion',
      'Esmeraldas bön',
      'Gabriellas sång',
      'Helige Fader',
      "I'll Come To Get My People",
      "I'm dreaming of a white Christmas",
      'Jingle Bells',
      'Jul, jul, strålande jul',
      'Julnattens drama',
      'Kom till mig',
      'Kyrie (Orlandi di Lasso)',
      'Let it rain',
      'Låt gatans stenar ropa',
      'När juldagsmorgon glimmar',
      'Portar, öppna er vida',
      'Rum Tum Tugger',
      'Se på din värld',
      'Stilla natt - gospel',
      'Stilla natt - trad',
      'The Night That Christ Was Born',
      'Våga sätta fulla segel',
      'We wish you a merry Christmas',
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
      if (!empty($question['comment'])) {
        $columns[] = $question['slug'] . '_kommentar';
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

  /**
   * Förhandsvisning: administratörer ser formuläret före öppningen.
   * Ingenting sparas och ingen flagga sätts.
   */
  protected function isPreview(): bool {
    return $this->getPeriod() === 'before'
      && $this->account->hasPermission('administer site configuration');
  }

  protected function hasAnswered(): bool {
    return (bool) $this->userData->get(self::MODULE, $this->account->id(), self::FLAG);
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    // Innehållet beror på tid och användare, så sidan får inte cachas.
    $form['#cache']['max-age'] = 0;

    $message = NULL;
    if ($form_state->get('previewed')) {
      $message = 'Förhandsvisning: inget sparades.';
    }
    elseif ($form_state->get('submitted')) {
      $message = 'Tack för dina svar! Enkäten är nu inskickad.';
    }
    else {
      $period = $this->getPeriod();
      if ($period === 'before' && !$this->isPreview()) {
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
    // Huvudet: eyebrow med de tre snabbfakta, den fastställda introtexten
    // och de fem prickarna ur logotypen som signatur.
    $form['intro'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gob-enkat-head']],
      'eyebrow' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => 'Anonym · cirka 6–8 minuter · svara senast söndag 20 december',
        '#attributes' => ['class' => ['gob-enkat-eyebrow']],
      ],
      'text' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => 'Tack för att du tar dig tid! Enkäten tar cirka 6–8 minuter. Ingen fråga är obligatorisk – hoppa över det du inte vill svara på. Det är bra att läsa igenom frågorna först och svara sedan. Svaren sparas utan namn och kan inte kopplas till dig. Sista svarsdag är söndag 20 december.',
        '#attributes' => ['class' => ['gob-enkat-lede']],
      ],
      'dots' => [
        '#markup' => '<div class="gob-enkat-dots" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></div>',
      ],
    ];

    if ($this->isPreview()) {
      $form['intro']['preview'] = [
        '#markup' => '<p class="gob-enkat-notice">Förhandsvisning för administratör. Enkäten har inte öppnat, så inget sparas.</p>',
        '#weight' => -10,
      ];
    }

    foreach (static::getQuestions() as $question) {
      $theme_key = 'theme_' . md5($question['theme']);
      if (!isset($form[$theme_key])) {
        $form[$theme_key] = [
          '#type' => 'fieldset',
          '#title' => $question['theme'],
          '#attributes' => ['class' => ['gob-enkat-card']],
        ];
      }
      // Före frågan om deltagande visas hur hösten faktiskt har sett ut.
      if ($question['slug'] === 'prioritet' && ($summary = $this->buildAttendanceSummary())) {
        $form[$theme_key]['attendance_summary'] = $summary;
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
          ];
          break;

        case 'choice':
          $element += ['#type' => 'radios', '#options' => array_combine($question['options'], $question['options'])];
          if (!empty($question['description'])) {
            // Före alternativen, så att den läses innan man väljer.
            $element['#description'] = ['#markup' => $question['description']];
            $element['#description_display'] = 'before';          }
          break;

        case 'multi':
          $element += ['#type' => 'checkboxes', '#options' => array_combine($question['options'], $question['options'])];
          if (!empty($question['compact'])) {
            // Långa listor (sånger) läggs tätare, i två kolumner på bred skärm.
            $element['#attributes']['class'][] = 'gob-enkat-compact';
          }
          break;

        case 'text':
          $element += ['#type' => 'textarea', '#rows' => 3];
          break;
      }
      $form[$theme_key][$name] = $element;

      if (!empty($question['comment'])) {
        // Kommentarsfältet visas så fort något alternativ är valt.
        $conditions = [];
        foreach ($question['options'] as $option) {
          if ($conditions) {
            $conditions[] = 'or';
          }
          $conditions[] = [':input[name="' . $name . '"][value="' . $option . '"]' => ['checked' => TRUE]];
        }
        $form[$theme_key][$name . '_kommentar'] = [
          '#type' => 'textarea',
          '#title' => 'Vill du kommentera? (frivilligt)',
          '#rows' => 2,
          '#maxlength' => 1000,
          '#wrapper_attributes' => ['class' => ['gob-enkat-comment']],
          '#states' => ['visible' => $conditions],
        ];
      }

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
   * Staplar över hur många som anmält sig, avanmält sig eller inte svarat.
   *
   * Bara gruppsiffror. Varje stapel har sina tal som text, och "saknar
   * besked" skiljs från "kommer" med mönster och förklaring, inte bara färg.
   */
  protected function buildAttendanceSummary(): ?array {
    $summary = $this->attendanceSummary->getSummary();
    if (!$summary) {
      return NULL;
    }
    $items = [];
    $low = [];
    foreach ($summary['items'] as $item) {
      $items[] = [
        'label' => $item['date']->format('j/n'),
        'attending' => $item['attending'],
        'declined' => $item['declined'],
        'unanswered' => $item['unanswered'],
        'pct_attending' => $item['pct_attending'],
        'pct_unanswered' => $item['pct_unanswered'],
        'pct_declined' => $item['pct_declined'],
        'performance' => $item['performance'],
      ];
      // Alla tillfällen med lägst antal (det kan vara flera).
      if ($item['attending'] === $summary['min']) {
        $low[] = $item['date']->format('j/n');
      }
    }
    return [
      '#type' => 'inline_template',
      '#template' => '<div class="gob-enkat-attendance form-item">
        <p class="gob-enkat-attendance__title">Så här har hösten sett ut</p>
        <p class="gob-enkat-attendance__sub">Så har vi svarat på varje tillfälle i höst. Vi är {{ members }} medlemmar.</p>
        <ul class="gob-enkat-legend">
          <li><i class="gob-enkat-legend__key gob-enkat-legend__key--yes"></i>Kommer</li>
          <li><i class="gob-enkat-legend__key gob-enkat-legend__key--no"></i>Kommer inte</li>
          <li><i class="gob-enkat-legend__key gob-enkat-legend__key--none"></i>Saknar besked (siffran under)</li>
          <li><i class="gob-enkat-legend__key gob-enkat-legend__key--event"></i>Framträdande</li>
        </ul>
        <ol class="gob-enkat-bars">
          {% for item in items %}
            <li class="gob-enkat-bar{{ item.performance ? " gob-enkat-bar--event" : "" }}" title="{{ item.label }}{{ item.performance ? " (framträdande)" : "" }}: {{ item.attending }} kommer, {{ item.unanswered }} saknar besked, {{ item.declined }} kommer inte">
              <span class="gob-enkat-bar__n">{{ item.attending }}</span>
              <span class="gob-enkat-bar__track">
                <span class="gob-enkat-bar__fill" style="height: {{ item.pct_attending }}%"></span>
                <span class="gob-enkat-bar__no" style="height: {{ item.pct_declined }}%"></span>
                <span class="gob-enkat-bar__none" style="height: {{ item.pct_unanswered }}%"></span>
              </span>
              <span class="gob-enkat-bar__m">{{ item.unanswered }}</span>
              <span class="gob-enkat-bar__d">{{ item.label }}</span>
              <span class="visually-hidden">{{ item.label }}{{ item.performance ? " (framträdande)" : "" }}: {{ item.attending }} kommer, {{ item.unanswered }} saknar besked, {{ item.declined }} kommer inte.</span>
            </li>
          {% endfor %}
        </ol>
        <p class="gob-enkat-attendance__text">I snitt svarade {{ average.attending }} av {{ members }} att de kommer till ett tillfälle, {{ average.declined }} att de inte kommer och {{ average.unanswered }} hade inte svarat. Lägst var vi {{ min }} ({{ low }}), högst {{ max }}.</p>
      </div>',
      '#context' => [
        'members' => $summary['members'],
        'items' => $items,
        'average' => $summary['average'],
        'min' => $summary['min'],
        'max' => $summary['max'],
        'low' => count($low) > 3 ? 'flera tillfällen' : implode(' och ', $low),
      ],
    ];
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
      $comment = '';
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
          // Kommentaren räknas bara om ett alternativ faktiskt är valt.
          if (!empty($question['comment']) && $cell !== '') {
            $comment = $this->cleanText((string) $form_state->getValue($name . '_kommentar'));
          }
      }
      $row[$question['slug']] = $cell;
      if (!empty($question['other'])) {
        $row[$question['slug'] . '_annat'] = $other;
      }
      if (!empty($question['comment'])) {
        $row[$question['slug'] . '_kommentar'] = $comment;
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
    if ($this->getPeriod() !== 'open' && !$this->isPreview()) {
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
    if ($this->isPreview()) {
      $form_state->set('previewed', TRUE);
      $form_state->setRebuild(TRUE);
      return;
    }
    // Ett lås per användare: utan det kan ett dubbelklick hinna spara två
    // svar innan flaggan är satt. Det andra anropet väntar på det första.
    $lock = self::MODULE . ':' . $this->account->id();
    while (!$this->lock->acquire($lock)) {
      if ($this->lock->wait($lock, 10)) {
        $this->messenger()->addError('Det gick inte att spara dina svar. Försök igen om en stund.');
        $form_state->setRebuild(TRUE);
        return;
      }
    }
    try {
      // Kontrolleras igen nu när låset är taget.
      if (!$this->hasAnswered()) {
        if (!$this->storage->append(static::getColumns(), array_values($this->collectRow($form_state)))) {
          $this->messenger()->addError('Det gick inte att spara dina svar. Försök igen om en stund.');
          $form_state->setRebuild(TRUE);
          return;
        }
        // Flaggan sätts först när CSV-skrivningen har lyckats.
        $this->userData->set(self::MODULE, $this->account->id(), self::FLAG, 1);
      }
      $form_state->set('submitted', TRUE);
      $form_state->setRebuild(TRUE);
    }
    finally {
      $this->lock->release($lock);
    }
  }

}
