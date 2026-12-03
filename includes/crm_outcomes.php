<?php
/**
 * includes/crm_outcomes.php — mierzenie efektów: wskaźniki rezultatu i pomiary uczestników.
 *
 * Wskaźnik (crm_outcome_indicators) opisuje zmianę, którą chcemy osiągnąć, np. „Samodzielność w korzystaniu
 * z komputera (1–5)”: wartość bazowa, cel, kierunek (więcej/mniej = lepiej) i sposób liczenia postępu:
 *   avg   — średnia wyników „po” (np. średnio 4,0 pkt),
 *   share — odsetek uczestników z wynikiem „po” co najmniej (najwyżej) progu (np. 70% osiąga ≥ 4),
 *   count — liczba uczestników, którzy osiągnęli próg (np. 25 osób).
 * Uczestnicy: kontakty powiązane z działaniem (crm_action_links) albo z grupą CRM, plus każdy, kto ma pomiar.
 * Pomiary (crm_outcome_measures) per kontakt i etap: przed / w trakcie / po; liczy się ostatni pomiar etapu.
 */

const CRM_OUTCOME_PHASES = ['przed' => 'Przed', 'w_trakcie' => 'W trakcie', 'po' => 'Po'];
const CRM_OUTCOME_TARGET_TYPES = [
    'avg'   => 'Średni wynik „po”',
    'share' => 'Odsetek uczestników z progiem',
    'count' => 'Liczba uczestników z progiem',
];

function crm_outcomes_migrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_outcome_indicators (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        name        TEXT    NOT NULL,
        description TEXT    NOT NULL DEFAULT '',
        unit        TEXT    NOT NULL DEFAULT '',
        direction   TEXT    NOT NULL DEFAULT 'up',
        scale_min   REAL,
        scale_max   REAL,
        baseline    REAL,
        target      REAL,
        target_type TEXT    NOT NULL DEFAULT 'avg',
        threshold   REAL,
        action_id   INTEGER,
        group_id    INTEGER,
        is_active   INTEGER NOT NULL DEFAULT 1,
        created_by  INTEGER,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_outcome_measures (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        indicator_id INTEGER NOT NULL REFERENCES crm_outcome_indicators(id) ON DELETE CASCADE,
        contact_id   INTEGER NOT NULL REFERENCES crm_contacts(id) ON DELETE CASCADE,
        phase        TEXT    NOT NULL DEFAULT 'po',
        value        REAL    NOT NULL,
        measured_at  DATE    NOT NULL,
        note         TEXT    NOT NULL DEFAULT '',
        created_by   INTEGER,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_crm_outcome_m ON crm_outcome_measures(indicator_id, contact_id, phase, measured_at)");
}

function crm_outcome_get(int $id): ?array {
    crm_outcomes_migrate();
    return db_one("SELECT * FROM crm_outcome_indicators WHERE id=?", [$id]) ?: null;
}

/** Uczestnicy wskaźnika: [contact_id => imie_nazwisko]. */
function crm_outcome_participants(array $ind): array {
    $ids = [];
    if ((int)$ind['action_id']) foreach (db_all("SELECT contact_id FROM crm_action_links WHERE action_id=?", [(int)$ind['action_id']]) as $r) $ids[(int)$r['contact_id']] = true;
    if ((int)$ind['group_id']) foreach (db_all("SELECT contact_id FROM crm_group_members WHERE group_id=?", [(int)$ind['group_id']]) as $r) $ids[(int)$r['contact_id']] = true;
    foreach (db_all("SELECT DISTINCT contact_id FROM crm_outcome_measures WHERE indicator_id=?", [(int)$ind['id']]) as $r) $ids[(int)$r['contact_id']] = true;
    if (!$ids) return [];
    $rows = db_all("SELECT id, imie_nazwisko FROM crm_contacts WHERE id IN (" . implode(',', array_map('intval', array_keys($ids))) . ") AND crm_active=1 ORDER BY imie_nazwisko");
    return array_column($rows, 'imie_nazwisko', 'id');
}

/** Ostatnie pomiary per kontakt i etap: [contact_id => [phase => ['value','measured_at','note']]]. */
function crm_outcome_latest(int $indicator_id): array {
    $out = [];
    foreach (db_all("SELECT * FROM crm_outcome_measures WHERE indicator_id=? ORDER BY measured_at, id", [$indicator_id]) as $m)
        $out[(int)$m['contact_id']][$m['phase']] = ['value' => (float)$m['value'], 'measured_at' => $m['measured_at'], 'note' => $m['note']];
    return $out;
}

/** Czy wynik spełnia próg (z uwzględnieniem kierunku). */
function crm_outcome_meets(array $ind, float $v): bool {
    if ($ind['threshold'] === null || $ind['threshold'] === '') return false;
    return ($ind['direction'] ?? 'up') === 'down' ? $v <= (float)$ind['threshold'] : $v >= (float)$ind['threshold'];
}

/** Statystyki wskaźnika: liczebności, średnie, zmiana, poprawa, bieżąca wartość i postęp do celu. */
function crm_outcome_stats(array $ind): array {
    $parts = crm_outcome_participants($ind);
    $lat = crm_outcome_latest((int)$ind['id']);
    $before = $after = $deltas = []; $improved = $meets = 0;
    foreach ($lat as $cid => $ph) {
        if (isset($ph['przed'])) $before[] = $ph['przed']['value'];
        if (isset($ph['po'])) {
            $after[] = $ph['po']['value'];
            if (crm_outcome_meets($ind, $ph['po']['value'])) $meets++;
        }
        if (isset($ph['przed'], $ph['po'])) {
            $d = $ph['po']['value'] - $ph['przed']['value'];
            $deltas[] = $d;
            if (($ind['direction'] ?? 'up') === 'down' ? $d < 0 : $d > 0) $improved++;
        }
    }
    $avg = fn(array $a) => $a ? array_sum($a) / count($a) : null;
    $current = match ($ind['target_type'] ?? 'avg') {
        'share' => $after ? $meets / count($after) * 100 : null,
        'count' => (float)$meets,
        default => $avg($after),
    };
    $progress = null;
    if ($current !== null && $ind['target'] !== null && $ind['target'] !== '') {
        $base = ($ind['baseline'] === null || $ind['baseline'] === '') ? 0.0 : (float)$ind['baseline'];
        $span = (float)$ind['target'] - $base;
        $progress = $span == 0.0 ? 100.0 : max(0.0, min(150.0, ($current - $base) / $span * 100));
    }
    return [
        'participants' => count($parts), 'n_before' => count($before), 'n_after' => count($after), 'n_paired' => count($deltas),
        'avg_before' => $avg($before), 'avg_after' => $avg($after), 'avg_change' => $avg($deltas),
        'improved' => $improved, 'meets' => $meets, 'current' => $current, 'progress' => $progress,
    ];
}

/** Liczba do pokazania (polski zapis, bez zbędnych zer). */
function crm_outcome_num(?float $v, int $dec = 1): string {
    if ($v === null) return '—';
    $s = number_format($v, $dec, ',', ' ');
    return $dec ? rtrim(rtrim($s, '0'), ',') : $s;
}

/** Bieżąca wartość wskaźnika z jednostką (odsetek w %). */
function crm_outcome_current_label(array $ind, array $st): string {
    if ($st['current'] === null) return '—';
    return match ($ind['target_type'] ?? 'avg') {
        'share' => crm_outcome_num($st['current']) . '%',
        'count' => crm_outcome_num($st['current'], 0) . ' os.',
        default => crm_outcome_num($st['current']) . ($ind['unit'] !== '' ? ' ' . $ind['unit'] : ''),
    };
}

function crm_outcome_target_label(array $ind): string {
    if ($ind['target'] === null || $ind['target'] === '') return 'bez celu';
    return match ($ind['target_type'] ?? 'avg') {
        'share' => crm_outcome_num((float)$ind['target']) . '% uczestników ' . (($ind['direction'] ?? 'up') === 'down' ? '≤ ' : '≥ ') . crm_outcome_num((float)$ind['threshold']) . ($ind['unit'] !== '' ? ' ' . $ind['unit'] : ''),
        'count' => crm_outcome_num((float)$ind['target'], 0) . ' os. z wynikiem ' . (($ind['direction'] ?? 'up') === 'down' ? '≤ ' : '≥ ') . crm_outcome_num((float)$ind['threshold']),
        default => crm_outcome_num((float)$ind['target']) . ($ind['unit'] !== '' ? ' ' . $ind['unit'] : '') . ' średnio',
    };
}

/** Zapis pomiaru (jeden kontakt, jeden etap, jedna data — nadpisuje wpis z tej samej daty). */
function crm_outcome_save_measure(int $indicator_id, int $contact_id, string $phase, float $value, string $date, string $note, int $uid): void {
    crm_outcomes_migrate();
    if (!isset(CRM_OUTCOME_PHASES[$phase])) $phase = 'po';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
    $ex = db_one("SELECT id FROM crm_outcome_measures WHERE indicator_id=? AND contact_id=? AND phase=? AND measured_at=?", [$indicator_id, $contact_id, $phase, $date]);
    if ($ex) db()->prepare("UPDATE crm_outcome_measures SET value=?, note=? WHERE id=?")->execute([$value, $note, (int)$ex['id']]);
    else db_insert('crm_outcome_measures', ['indicator_id' => $indicator_id, 'contact_id' => $contact_id, 'phase' => $phase, 'value' => $value,
        'measured_at' => $date, 'note' => mb_substr($note, 0, 500), 'created_by' => $uid ?: null, 'created_at' => date('Y-m-d H:i:s')]);
}
