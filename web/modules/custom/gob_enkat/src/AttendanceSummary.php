<?php

namespace Drupal\gob_enkat;

use Drupal\Core\Database\Connection;

/**
 * Sammanställer hur många som anmält sig till höstens tillfällen.
 *
 * Bara gruppsiffror: ingen enskild medlem kan utläsas. Siffrorna gäller
 * anmälan (Kommer), inte verklig närvaro, eftersom sajten inte registrerar
 * vem som faktiskt var på plats.
 */
class AttendanceSummary {

  // Hela höstterminen, även datum som ännu inte har passerat (siffrorna för
  // dem är då ofullständiga tills de närmar sig). Alla tillfällen med
  // anmälan räknas: övningar, framträdanden och konserter.
  const SEASON_START = '2026-08-01T00:00:00';
  const SEASON_END = '2026-12-31T23:59:59';

  // Titeln på vanliga övningar i kalendariet. Allt annat med anmälan
  // (körfest, gudstjänst, adventskör, konsert) räknas som framträdande,
  // eftersom det inte finns något eget fält för typ av tillfälle.
  const REHEARSAL_TITLE = 'Övning';

  // Fram till enkätens öppning visas de siffror som kontrollerades mot
  // närvarosidan den 5 december 2026 (36 medlemmar), så att förhandsgranskning
  // blir rätt även i en lokal databas med gamla data. De två sista raderna
  // (9/12 och 16/12) är uppdaterade mot produktionsdatabasen den 15 december.
  // Från öppningen tar live-uträkningen över, då alla datum har passerat och
  // siffrorna är slutgiltiga. Inget behöver bytas för hand.
  const SNAPSHOT_MEMBERS = 36;
  const SNAPSHOT_UNTIL = '2026-12-17 00:00:00';

  // Datum, kommer, kommer inte, saknar besked, framträdande (TRUE) eller
  // övning (FALSE).
  const SNAPSHOT = [
    ['2026-08-26', 31, 3, 2, FALSE],
    ['2026-09-02', 24, 11, 1, FALSE],
    ['2026-09-09', 24, 11, 1, FALSE],
    ['2026-09-16', 27, 8, 1, FALSE],
    ['2026-09-23', 22, 14, 0, FALSE],
    ['2026-09-30', 21, 14, 1, FALSE],
    ['2026-10-07', 26, 10, 0, FALSE],
    ['2026-10-14', 23, 12, 1, FALSE],
    ['2026-10-21', 23, 12, 1, FALSE],
    ['2026-10-24', 22, 13, 1, TRUE],
    ['2026-10-28', 26, 10, 0, FALSE],
    ['2026-11-04', 24, 12, 0, FALSE],
    ['2026-11-11', 30, 5, 1, FALSE],
    ['2026-11-15', 19, 17, 0, TRUE],
    ['2026-11-18', 26, 9, 1, FALSE],
    ['2026-11-25', 19, 16, 1, FALSE],
    ['2026-11-29', 21, 14, 1, TRUE],
    ['2026-12-02', 24, 11, 1, FALSE],
    ['2026-12-09', 27, 8, 1, FALSE],
    ['2026-12-16', 30, 6, 0, TRUE],
  ];
  const MEMBER_ROLE = 'aktiv_kormedlem';

  public function __construct(
    protected Connection $database,
  ) {}

  /**
   * Returnerar sammanställningen, eller NULL om det inte finns något att visa.
   *
   * @return array|null
   *   Nycklar: members, items (date, attending, declined, unanswered och
   *   procent för anmälda och saknar besked), average (anmälda, avanmälda,
   *   saknar besked), min och max (anmälda).
   */
  public function getSummary(): ?array {
    $zone = new \DateTimeZone('Europe/Stockholm');
    if (new \DateTimeImmutable('now', $zone) < new \DateTimeImmutable(self::SNAPSHOT_UNTIL, $zone)) {
      $items = [];
      foreach (self::SNAPSHOT as [$date, $attending, $declined, $unanswered, $performance]) {
        $items[] = $this->buildItem(new \DateTimeImmutable($date, $zone), $attending, $declined, $unanswered, self::SNAPSHOT_MEMBERS, $performance);
      }
      return $this->summarize($items, self::SNAPSHOT_MEMBERS);
    }

    // Höstens tillfällen med anmälan, äldst först. Datumen lagras i UTC.
    $query = $this->database->select('node_field_data', 'n');
    $query->join('node__field_datum', 'd', 'd.entity_id = n.nid AND d.deleted = 0');
    $query->join('node__field_anmalan_mojlig', 'a', 'a.entity_id = n.nid AND a.deleted = 0 AND a.field_anmalan_mojlig_value = 1');
    $query->addField('n', 'nid');
    $query->addField('d', 'field_datum_value', 'date');
    $query->addField('n', 'title');
    $query->condition('n.type', 'kalendarium')
      ->condition('n.status', 1)
      ->condition('n.default_langcode', 1)
      ->condition('d.field_datum_value', [self::SEASON_START, self::SEASON_END], 'BETWEEN')
      ->orderBy('d.field_datum_value');
    $events = $query->execute()->fetchAllAssoc('nid');
    if (!$events) {
      return NULL;
    }

    $members = $this->countMembers();
    if ($members === 0) {
      return NULL;
    }

    // Svar per tillfälle och status, bara aktiva körmedlemmar.
    $query = $this->database->select('gob_attendance', 'g');
    $query->join('users_field_data', 'u', 'u.uid = g.uid AND u.status = 1');
    $query->join('user__roles', 'r', 'r.entity_id = g.uid AND r.roles_target_id = :role', [':role' => self::MEMBER_ROLE]);
    $query->addField('g', 'nid');
    $query->addField('g', 'status');
    $query->addExpression('COUNT(*)', 'total');
    $query->condition('g.nid', array_keys($events), 'IN')
      ->groupBy('g.nid')
      ->groupBy('g.status');
    $counts = [];
    foreach ($query->execute() as $row) {
      $counts[$row->nid][$row->status] = (int) $row->total;
    }

    $items = [];
    foreach ($events as $nid => $event) {
      $attending = $counts[$nid]['attending'] ?? 0;
      $declined = $counts[$nid]['declined'] ?? 0;
      // Ingen rad i tabellen betyder "ej svarat".
      $unanswered = max(0, $members - $attending - $declined);
      $items[] = $this->buildItem(
        (new \DateTimeImmutable($event->date, new \DateTimeZone('UTC')))->setTimezone($zone),
        $attending,
        $declined,
        $unanswered,
        $members,
        $event->title !== self::REHEARSAL_TITLE,
      );
    }
    return $this->summarize($items, $members);
  }

  /**
   * Ett tillfälle med tal och procent för staplarna.
   */
  protected function buildItem(\DateTimeImmutable $date, int $attending, int $declined, int $unanswered, int $members, bool $performance): array {
    $pctAttending = (int) min(100, round($attending / $members * 100));
    $pctUnanswered = (int) min(100, round($unanswered / $members * 100));
    return [
      'date' => $date,
      'attending' => $attending,
      'declined' => $declined,
      'unanswered' => $unanswered,
      'performance' => $performance,
      'pct_attending' => $pctAttending,
      'pct_unanswered' => $pctUnanswered,
      // Resten, så att de tre delarna alltid fyller stapeln utan glapp.
      'pct_declined' => max(0, 100 - $pctAttending - $pctUnanswered),
    ];
  }

  /**
   * Snitt, lägsta och högsta över tillfällena.
   */
  protected function summarize(array $items, int $members): array {
    $attendingAll = array_column($items, 'attending');
    $number = count($items);
    return [
      'members' => $members,
      'items' => $items,
      'average' => [
        'attending' => (int) round(array_sum($attendingAll) / $number),
        'declined' => (int) round(array_sum(array_column($items, 'declined')) / $number),
        'unanswered' => (int) round(array_sum(array_column($items, 'unanswered')) / $number),
      ],
      'min' => min($attendingAll),
      'max' => max($attendingAll),
    ];
  }

  /**
   * Antal aktiva körmedlemmar just nu.
   */
  protected function countMembers(): int {
    $query = $this->database->select('users_field_data', 'u');
    $query->join('user__roles', 'r', 'r.entity_id = u.uid AND r.roles_target_id = :role', [':role' => self::MEMBER_ROLE]);
    $query->condition('u.status', 1);
    return (int) $query->countQuery()->execute()->fetchField();
  }

}
