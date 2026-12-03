<?php
/**
 * includes/donors.php — darczyńca jako całość: historia wpłat, segment, podziękowania.
 *
 * Rejestr darowizn (donations.php) patrzy na pojedyncze wpłaty i rok podatkowy.
 * Tu patrzymy na osobę/podmiot: ile dał łącznie, od kiedy, czy daje regularnie,
 * czy w tym roku już wpłacił i czy mu podziękowaliśmy.
 *
 * Segmenty (rok bieżący = R):
 *   nowy        — pierwsza wpłata w roku R,
 *   staly       — wpłacał w R i w R-1,
 *   powracajacy — wpłacił w R, nie w R-1, ale wcześniej tak,
 *   lybunt      — „last year but unfortunately not this”: wpłacił w R-1, w R jeszcze nie,
 *   sybunt      — „some year but unfortunately not this”: wpłacał przed R-1, w R-1 i R nie.
 *
 * Liczymy w PHP, nie w SQL: rejestr organizacji to setki–tysiące wierszy,
 * a strftime/YEAR różnią się między SQLite i MySQL.
 */

declare(strict_types=1);

require_once __DIR__ . '/donations.php';

const DONOR_SEGMENTS = [
    'nowy'        => ['label' => 'Nowy',         'hint' => 'pierwsza wpłata w tym roku',                         'color' => '#16A34A'],
    'staly'       => ['label' => 'Stały',        'hint' => 'wpłacał w tym i w poprzednim roku',                  'color' => '#0176D3'],
    'powracajacy' => ['label' => 'Powracający',  'hint' => 'wrócił w tym roku po przerwie',                      'color' => '#7C3AED'],
    'lybunt'      => ['label' => 'LYBUNT',       'hint' => 'wpłacił w poprzednim roku, w tym jeszcze nie',      'color' => '#B45309'],
    'sybunt'      => ['label' => 'SYBUNT',       'hint' => 'wpłacał wcześniej, od ponad roku nie wpłaca',       'color' => '#B91C1C'],
];

function donors_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    donations_migrate();
    foreach ([
        "ALTER TABLE donations ADD COLUMN thanked_at DATETIME",
        "ALTER TABLE donations ADD COLUMN thanked_by INTEGER",
        "ALTER TABLE donations ADD COLUMN thanked_how TEXT",
    ] as $sql) {
        try { crm_db()->exec($sql); } catch (\Throwable $e) { /* kolumna już jest */ }
    }
}

/** Klucz darczyńcy: kartoteka CRM albo (bez kartoteki) nazwa z darowizny. */
function donor_key(array $d): string
{
    return !empty($d['contact_id'])
        ? 'c' . (int)$d['contact_id']
        : 'n' . mb_strtolower(trim((string)$d['donor_name']), 'UTF-8');
}

/**
 * Wpłaty cykliczne: co najmniej 3 wpłaty pieniężne w ostatnich 13 miesiącach,
 * w odstępach 20–40 dni (stałe zlecenie, subskrypcja w bramce).
 */
function donor_is_recurring(array $dates): bool
{
    $since = strtotime('-13 months');
    $ts = array_values(array_filter(array_map('strtotime', $dates), fn($t) => $t && $t >= $since));
    sort($ts);
    if (count($ts) < 3) return false;
    $monthly = 0;
    for ($i = 1; $i < count($ts); $i++) {
        $gap = ($ts[$i] - $ts[$i - 1]) / 86400;
        if ($gap >= 20 && $gap <= 40) $monthly++;
    }
    return $monthly >= 2;
}

function donor_segment(array $years, int $year): ?string
{
    if (!$years) return null;
    $has   = fn(int $y) => in_array($y, $years, true);
    $first = min($years);
    if ($has($year)) {
        if ($first === $year)   return 'nowy';
        if ($has($year - 1))    return 'staly';
        return 'powracajacy';
    }
    if ($has($year - 1))        return 'lybunt';
    if ($first < $year - 1)     return 'sybunt';
    return null;   // same wpłaty „z przyszłości” — nie klasyfikujemy
}

/**
 * Wszyscy darczyńcy z podsumowaniem.
 *
 * @return array<string, array> klucz donor_key => [name, contact_id, total, cash_total, count,
 *         first, last, largest, avg, years[], year_total, prev_total, segment, recurring, unthanked, unthanked_ids[]]
 */
function donors_all(?int $year = null, bool $by_household = false): array
{
    donors_migrate();
    // Gospodarstwa domowe: wpłaty małżonków liczymy jako jednego darczyńcę,
    // żeby segment i podziękowanie dotyczyły domu, a nie każdej osoby osobno.
    $hh = [];
    if ($by_household) {
        require_once __DIR__ . '/crm_households.php';
        crm_households_migrate();
        foreach (crm_all("SELECT c.id, h.id AS hid, h.name FROM crm_contacts c JOIN crm_households h ON h.id=c.household_id") as $r) {
            $hh[(int)$r['id']] = [(int)$r['hid'], (string)$r['name']];
        }
    }
    $year = $year ?: (int)date('Y');
    $rows = crm_all(
        "SELECT d.id, d.contact_id, d.donor_name, d.kind, d.amount, d.donation_date, d.is_anonymous,
                d.thanked_at, c.imie_nazwisko AS contact_name
           FROM donations d
      LEFT JOIN crm_contacts c ON c.id = d.contact_id
          WHERE d.deleted_at IS NULL
       ORDER BY d.donation_date, d.id"
    );

    $out = [];
    $thank_since = date('Y-m-d', strtotime('-12 months'));
    foreach ($rows as $d) {
        $k = donor_key($d);
        $hinfo = $d['contact_id'] ? ($hh[(int)$d['contact_id']] ?? null) : null;
        if ($hinfo) $k = 'h' . $hinfo[0];
        if (!isset($out[$k])) {
            $out[$k] = [
                'key' => $k, 'contact_id' => $d['contact_id'] ? (int)$d['contact_id'] : null,
                'household_id' => $hinfo[0] ?? null,
                'name' => $hinfo ? $hinfo[1] : (string)($d['contact_name'] ?: $d['donor_name']),
                'total' => 0.0, 'cash_total' => 0.0, 'count' => 0, 'first' => null, 'last' => null,
                'largest' => 0.0, 'years' => [], 'year_total' => 0.0, 'prev_total' => 0.0,
                'cash_dates' => [], 'unthanked' => 0, 'unthanked_ids' => [], 'anonymous' => true,
            ];
        }
        $o   = &$out[$k];
        $amt = (float)$d['amount'];
        $dt  = substr((string)$d['donation_date'], 0, 10);
        $y   = (int)substr($dt, 0, 4);
        $o['total'] += $amt;
        $o['count']++;
        $o['first'] = $o['first'] === null || $dt < $o['first'] ? $dt : $o['first'];
        $o['last']  = $o['last']  === null || $dt > $o['last']  ? $dt : $o['last'];
        $o['largest'] = max($o['largest'], $amt);
        if (!in_array($y, $o['years'], true)) $o['years'][] = $y;
        if ($y === $year)     $o['year_total'] += $amt;
        if ($y === $year - 1) $o['prev_total'] += $amt;
        if ($d['kind'] === 'pieniezna') { $o['cash_total'] += $amt; $o['cash_dates'][] = $dt; }
        // Podziękowania liczymy za ostatnie 12 miesięcy — starsze wpłaty sprzed tej
        // funkcji nie mają zapisu, a „brak podziękowania za 2019” nikomu nie pomoże.
        if (empty($d['thanked_at']) && $dt >= $thank_since) { $o['unthanked']++; $o['unthanked_ids'][] = (int)$d['id']; }
        if (empty($d['is_anonymous'])) $o['anonymous'] = false;
        unset($o);
    }

    foreach ($out as &$o) {
        sort($o['years']);
        $o['avg']       = $o['count'] ? $o['total'] / $o['count'] : 0.0;
        $o['segment']   = donor_segment($o['years'], $year);
        $o['recurring'] = donor_is_recurring($o['cash_dates']);
        unset($o['cash_dates']);
    }
    unset($o);
    return $out;
}

/** Podsumowanie jednego kontaktu (karta kontaktu). Null, gdy nigdy nie wpłacał. */
function donor_summary_for_contact(int $contact_id, ?int $year = null): ?array
{
    return donors_all($year)['c' . $contact_id] ?? null;
}

/** Oznacz darowizny jako podziękowane (wszystkie niepodziękowane danego darczyńcy albo wskazane). */
function donors_mark_thanked(array $donation_ids, string $how = ''): int
{
    donors_migrate();
    $ids = array_values(array_unique(array_filter(array_map('intval', $donation_ids))));
    if (!$ids) return 0;
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $uid = function_exists('current_user') ? (int)(current_user()['id'] ?? 0) : 0;
    $st  = crm_db()->prepare(
        "UPDATE donations SET thanked_at = ?, thanked_by = ?, thanked_how = ?
          WHERE thanked_at IS NULL AND deleted_at IS NULL AND id IN ($in)"
    );
    $st->execute([date('Y-m-d H:i:s'), $uid ?: null, mb_substr($how, 0, 60) ?: null, ...$ids]);
    return $st->rowCount();
}

const DONOR_THANK_METHODS = ['e-mail' => 'E-mail', 'telefon' => 'Telefon', 'list' => 'List', 'osobiście' => 'Osobiście'];
