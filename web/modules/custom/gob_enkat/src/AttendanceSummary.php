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
  const MEMBER_ROLE = 'aktiv_kormedlem';

  public function __construct(
    protected Connection $database,
  ) {}

  /**
   * Returnerar sammanställningen, eller NULL om det inte finns något att visa.
   *
   * @return array|null
   *   Nycklar: members, items (date, count, pct), average, min, max.
   */
  public function getSummary(): ?array {
    // Höstens tillfällen med anmälan, äldst först. Datumen lagras i UTC.
    $query = $this->database->select('node_field_data', 'n');
    $query->join('node__field_datum', 'd', 'd.entity_id = n.nid AND d.deleted = 0');
    $query->join('node__field_anmalan_mojlig', 'a', 'a.entity_id = n.nid AND a.deleted = 0 AND a.field_anmalan_mojlig_value = 1');
    $query->addField('n', 'nid');
    $query->addField('d', 'field_datum_value', 'date');
    $query->condition('n.type', 'kalendarium')
      ->condition('n.status', 1)
      ->condition('n.default_langcode', 1)
      ->condition('d.field_datum_value', [self::SEASON_START, self::SEASON_END], 'BETWEEN')
      ->orderBy('d.field_datum_value');
    $events = $query->execute()->fetchAllKeyed();
    if (!$events) {
      return NULL;
    }

    $members = $this->countMembers();
    if ($members === 0) {
      return NULL;
    }

    // Anmälda per tillfälle, bara aktiva körmedlemmar.
    $counts = [];
    $query = $this->database->select('gob_attendance', 'g');
    $query->join('users_field_data', 'u', 'u.uid = g.uid AND u.status = 1');
    $query->join('user__roles', 'r', 'r.entity_id = g.uid AND r.roles_target_id = :role', [':role' => self::MEMBER_ROLE]);
    $query->addField('g', 'nid');
    $query->addExpression('COUNT(*)', 'total');
    $query->condition('g.status', 'attending')
      ->condition('g.nid', array_keys($events), 'IN')
      ->groupBy('g.nid');
    $counts = $query->execute()->fetchAllKeyed();

    $items = [];
    $zone = new \DateTimeZone('Europe/Stockholm');
    foreach ($events as $nid => $date) {
      $count = (int) ($counts[$nid] ?? 0);
      $items[] = [
        'date' => (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->setTimezone($zone),
        'count' => $count,
        'pct' => (int) min(100, round($count / $members * 100)),
      ];
    }
    $totals = array_column($items, 'count');
    return [
      'members' => $members,
      'items' => $items,
      'average' => (int) round(array_sum($totals) / count($totals)),
      'min' => min($totals),
      'max' => max($totals),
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
