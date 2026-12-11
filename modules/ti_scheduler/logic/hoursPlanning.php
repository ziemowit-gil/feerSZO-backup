<?php
/**
 * modules/ti_scheduler/logic/hoursPlanning.php — rozbudowa puli godzin (kadraGodziny.php, godziny.php):
 *  • prośby o zmianę puli (k30_sc_hours_requests): osoba prosi z „Moich godzin”, kierownik akceptuje (zapis puli) albo odrzuca,
 *  • pula wg rodzajów zajęć (k30_sc_type_hours, roczna) z godzinami zaplanowanymi wg rodzaju grupy,
 *  • plan i wykonanie w miesiącach (pula / zaplanowane / odbyte),
 *  • przypomnienia o kończącej się puli (cron/ti_hours_alerts.php): próg % wolnych godzin w bieżącym miesiącu i kwartale.
 * Ustawienia w tabeli settings, klucze ti_hours_alert_*.
 */
require_once dirname(__DIR__) . '/ui/hoursTable.php';

// ── Prośby o zmianę puli ──────────────────────────────────────────────────────

function sc_hreq_add(int $iid, int $year, string $g, int $period, int $min, string $reason): int {
    ti_sched_migrate();
    $per = sc_gran_periods(sc_gran($g))[$period] ?? null;
    if (!$per) return 0;
    return (int)db_insert('k30_sc_hours_requests', ['instructor_id' => $iid, 'year' => $year, 'period_label' => $per['label'] . ' ' . $year,
        'months' => implode(',', $per['months']), 'hours_min' => max(0, $min), 'reason' => mb_substr(trim($reason), 0, 1000), 'status' => 'pending']);
}

function sc_hreq_list(string $status = 'pending', int $iid = 0, int $limit = 200): array {
    ti_sched_migrate();
    $w = []; $p = [];
    if ($status !== '') { $w[] = 'r.status=?'; $p[] = $status; }
    if ($iid) { $w[] = 'r.instructor_id=?'; $p[] = $iid; }
    return db_all("SELECT r.*, COALESCE(u.name,'') AS uname, COALESCE(d.name,'') AS dname FROM k30_sc_hours_requests r
                     LEFT JOIN users u ON u.id=r.instructor_id LEFT JOIN users d ON d.id=r.decided_by"
        . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY r.id DESC LIMIT " . (int)$limit, $p);
}

function sc_hreq_pending_count(): int {
    try { ti_sched_migrate(); return (int)(db_one("SELECT COUNT(*) c FROM k30_sc_hours_requests WHERE status='pending'")['c'] ?? 0); }
    catch (\Throwable $e) { return 0; }
}

/** Decyzja kierownika: approve zapisuje pulę okresu (rozkład na miesiące), reject tylko zamyka prośbę. */
function sc_hreq_decide(int $id, bool $approve, string $note, int $by): bool {
    $r = db_one("SELECT * FROM k30_sc_hours_requests WHERE id=? AND status='pending'", [$id]);
    if (!$r) return false;
    if ($approve) sc_month_hours_save((int)$r['instructor_id'], (int)$r['year'], array_map('intval', explode(',', (string)$r['months'])), (int)$r['hours_min'], $by);
    db_exec("UPDATE k30_sc_hours_requests SET status=?, decided_by=?, decided_at=datetime('now'), decision_note=? WHERE id=?",
        [$approve ? 'approved' : 'rejected', $by, mb_substr(trim($note), 0, 500), $id]);
    pl_audit('sc_hours_request', $id, $approve ? 'approve' : 'reject', $r, ['note' => $note], $by);
    sc_hreq_notify($id);
    return true;
}

/** E-mail do osoby o decyzji (systemowy, bez szablonu w katalogu — krótka informacja). */
function sc_hreq_notify(int $id): void {
    try {
        require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
        $r = db_one("SELECT r.*, u.name, u.email FROM k30_sc_hours_requests r JOIN users u ON u.id=r.instructor_id WHERE r.id=?", [$id]);
        if (!$r || !filter_var((string)$r['email'], FILTER_VALIDATE_EMAIL)) return;
        $ok = $r['status'] === 'approved';
        $subj = 'Prośba o zmianę puli godzin: ' . ($ok ? 'zaakceptowana' : 'odrzucona');
        $html = '<p>Dzień dobry,</p><p>Twoja prośba o pulę <strong>' . h(sc_hours_fmt((int)$r['hours_min'])) . ' h</strong> na okres <strong>' . h((string)$r['period_label']) . '</strong> została '
              . ($ok ? '<strong>zaakceptowana</strong>. Nowa pula jest już widoczna w „Moich godzinach”.' : '<strong>odrzucona</strong>.') . '</p>'
              . ((string)$r['decision_note'] !== '' ? '<p>Uwaga kierownika: ' . nl2br(h((string)$r['decision_note'])) . '</p>' : '');
        mail_queue_add((string)$r['email'], (string)$r['name'], $subj, $html, '', 'ti_hours_request', $id);
    } catch (\Throwable $e) { error_log('sc_hreq_notify: ' . $e->getMessage()); }
}

// ── Pula wg rodzajów zajęć ────────────────────────────────────────────────────

/** [subject_type_id => ['name','avail','planned','held','free','has']] dla osoby w roku (rodzaj z grupy). */
function sc_type_hours(int $iid, int $year): array {
    ti_sched_migrate();
    $out = [];
    foreach (db_all("SELECT id, name FROM k30_ti_subject_types ORDER BY name") as $t)
        $out[(int)$t['id']] = ['name' => (string)$t['name'], 'avail' => 0, 'planned' => 0, 'held' => 0, 'free' => 0, 'has' => false];
    $out[0] = ['name' => 'Bez rodzaju zajęć', 'avail' => 0, 'planned' => 0, 'held' => 0, 'free' => 0, 'has' => false];
    foreach (db_all("SELECT subject_type_id, avail_min FROM k30_sc_type_hours WHERE instructor_id=? AND year=?", [$iid, $year]) as $r)
        if (isset($out[(int)$r['subject_type_id']])) { $out[(int)$r['subject_type_id']]['avail'] = (int)$r['avail_min']; $out[(int)$r['subject_type_id']]['has'] = true; }
    foreach (db_all(
        "SELECT COALESCE(c.subject_type_id,0) AS st, SUM(" . SC_REP_DUR . ") AS total, SUM(CASE WHEN s.status='held' THEN " . SC_REP_DUR . " ELSE 0 END) AS held
           FROM k30_ti_sessions s JOIN k30_ti_courses c ON c.id=s.course_id
          WHERE COALESCE(s.instructor_id,c.instructor_id)=? AND s.lesson_date BETWEEN ? AND ? AND s.draft_id IS NULL
            AND s.status IN ('planned','reserved','held','individual_change','remote_material') GROUP BY st",
        [$iid, $year . '-01-01', $year . '-12-31']) as $r) {
        $st = isset($out[(int)$r['st']]) ? (int)$r['st'] : 0;
        $out[$st]['planned'] += (int)$r['total']; $out[$st]['held'] += (int)$r['held'];
    }
    foreach ($out as &$x) $x['free'] = $x['avail'] - $x['planned'];
    unset($x);
    return array_filter($out, fn($x) => $x['has'] || $x['planned'] > 0);
}

function sc_type_hours_save(int $iid, int $year, int $type, ?int $min, int $by): void {
    ti_sched_migrate();
    if ($min === null) { db_exec("DELETE FROM k30_sc_type_hours WHERE instructor_id=? AND year=? AND subject_type_id=?", [$iid, $year, $type]); return; }
    db_exec("INSERT INTO k30_sc_type_hours (instructor_id,year,subject_type_id,avail_min,updated_by,updated_at) VALUES (?,?,?,?,?,datetime('now'))
             ON CONFLICT(instructor_id,year,subject_type_id) DO UPDATE SET avail_min=excluded.avail_min, updated_by=excluded.updated_by, updated_at=datetime('now')",
        [$iid, $year, $type, $min, $by]);
}

// ── Plan i wykonanie w miesiącach ─────────────────────────────────────────────

/** Sumy miesięczne: [1..12 => ['avail','planned','held']] — dla osoby albo (iid=0) dla wszystkich. */
function sc_month_series(int $year, int $iid = 0): array {
    $out = array_fill_keys(range(1, 12), ['avail' => 0, 'planned' => 0, 'held' => 0]);
    foreach (sc_report_period_free($year, 'm') as $r) {
        if ($iid && $r['instructor_id'] !== $iid) continue;
        foreach ($r['p'] as $m => $x) { $out[$m]['avail'] += $x['avail']; $out[$m]['planned'] += $x['planned']; $out[$m]['held'] += $x['held']; }
    }
    return $out;
}

/** Wykres słupkowy HTML (bez SVG): pula / zaplanowane / odbyte w miesiącach + tabela dla czytników ekranu. */
function sc_month_chart_html(array $series, int $year): string {
    $max = 1; foreach ($series as $x) $max = max($max, $x['avail'], $x['planned']);
    $MN = [1 => 'Sty', 'Lut', 'Mar', 'Kwi', 'Maj', 'Cze', 'Lip', 'Sie', 'Wrz', 'Paź', 'Lis', 'Gru'];
    $bar = fn(int $v, string $c, string $t) => '<span title="' . h($t) . '" style="display:block;width:30%;height:' . round($v / $max * 100, 1) . '%;background:' . $c . ';min-height:' . ($v ? 2 : 0) . 'px"></span>';
    $h = '<div aria-hidden="true" style="display:flex;gap:.35rem;align-items:flex-end;height:160px;padding:.25rem 0;border-bottom:1px solid #6c757d">';
    foreach ($series as $m => $x) {
        $over = $x['avail'] && $x['planned'] > $x['avail'];
        $h .= '<div style="flex:1;display:flex;gap:2px;align-items:flex-end;justify-content:center;height:100%">'
            . $bar($x['avail'], '#adb5bd', 'Pula ' . sc_hours_fmt($x['avail']) . ' h')
            . $bar($x['planned'], $over ? '#b02a37' : '#1E6DFF', 'Zaplanowane ' . sc_hours_fmt($x['planned']) . ' h')
            . $bar($x['held'], '#146c43', 'Odbyte ' . sc_hours_fmt($x['held']) . ' h') . '</div>';
    }
    $h .= '</div><div aria-hidden="true" style="display:flex;gap:.35rem">';
    foreach ($MN as $n) $h .= '<div class="small text-center" style="flex:1">' . $n . '</div>';
    $h .= '</div><p class="small mb-1 mt-2" aria-hidden="true"><span style="display:inline-block;width:.8rem;height:.8rem;background:#adb5bd"></span> pula · '
        . '<span style="display:inline-block;width:.8rem;height:.8rem;background:#1E6DFF"></span> zaplanowane (czerwone = ponad pulę) · '
        . '<span style="display:inline-block;width:.8rem;height:.8rem;background:#146c43"></span> odbyte</p>';
    $h .= '<details class="small"><summary>Tabela danych wykresu</summary><table class="table table-sm mb-0"><caption class="visually-hidden">Pula, zaplanowane i odbyte godziny w miesiącach ' . $year . ' r.</caption>'
        . '<thead><tr><th scope="col">Miesiąc</th><th scope="col" class="text-end">Pula</th><th scope="col" class="text-end">Zaplanowane</th><th scope="col" class="text-end">Odbyte</th></tr></thead><tbody>';
    foreach ($series as $m => $x) $h .= '<tr><th scope="row" class="fw-normal">' . $MN[$m] . '</th><td class="text-end">' . sc_hours_fmt($x['avail']) . '</td><td class="text-end">' . sc_hours_fmt($x['planned']) . '</td><td class="text-end">' . sc_hours_fmt($x['held']) . '</td></tr>';
    return $h . '</tbody></table></details>';
}

// ── Przypomnienia o kończącej się puli ────────────────────────────────────────

function sc_hours_alert_settings(): array {
    $raw = [];
    try { foreach (db_all("SELECT key_, value FROM settings WHERE key_ LIKE 'ti_hours_alert\\_%' ESCAPE '\\'") as $r) $raw[(string)$r['key_']] = (string)$r['value']; } catch (\Throwable $e) {}
    return [
        'enabled'   => ($raw['ti_hours_alert_enabled'] ?? '0') === '1',
        'threshold' => max(1, min(90, (int)($raw['ti_hours_alert_threshold'] ?? 10))),
        'person'    => ($raw['ti_hours_alert_person'] ?? '1') === '1',
        'manager'   => trim((string)($raw['ti_hours_alert_manager_email'] ?? '')),
    ];
}

function sc_hours_alert_save(array $in, int $by): void {
    $v = ['ti_hours_alert_enabled' => !empty($in['enabled']) ? '1' : '0', 'ti_hours_alert_threshold' => (string)max(1, min(90, (int)($in['threshold'] ?? 10))),
          'ti_hours_alert_person' => !empty($in['person']) ? '1' : '0', 'ti_hours_alert_manager_email' => filter_var(trim((string)($in['manager'] ?? '')), FILTER_VALIDATE_EMAIL) ?: ''];
    $st = db()->prepare("INSERT OR REPLACE INTO settings (key_, value) VALUES (?, ?)");
    foreach ($v as $k => $x) $st->execute([$k, $x]);
    pl_audit('sc_hours_alert', 0, 'settings', [], $v, $by);
}

/**
 * Kto dziś dostałby przypomnienie: osoby z pulą, którym w bieżącym miesiącu lub kwartale zostało ≤ progu % wolnych godzin
 * (poziom 'low') albo zaplanowano ponad pulę ('over'). @return list<array{iid:int,name:string,email:string,period_key:string,period:string,level:string,avail:int,planned:int,free:int}>
 */
function sc_hours_alert_plan(?string $today = null): array {
    $today = $today ?: date('Y-m-d');
    $s = sc_hours_alert_settings();
    $y = (int)substr($today, 0, 4); $m = (int)substr($today, 5, 2); $q = intdiv($m - 1, 3) + 1;
    $users = []; foreach (db_all("SELECT id, name, email FROM users") as $u) $users[(int)$u['id']] = $u;
    $out = [];
    foreach (['m' => $m, 'q' => $q] as $g => $k) {
        foreach (sc_report_period_free($y, $g) as $r) {
            $x = $r['p'][$k] ?? null;
            if (!$x || !$x['has'] || $x['avail'] <= 0) continue;
            $level = $x['free'] < 0 ? 'over' : ($x['free'] * 100 <= $x['avail'] * $s['threshold'] ? 'low' : '');
            if ($level === '') continue;
            $out[] = ['iid' => $r['instructor_id'], 'name' => $r['name'], 'email' => (string)($users[$r['instructor_id']]['email'] ?? ''),
                'period_key' => $y . '-' . $g . $k, 'period' => $x['label'] . ' ' . $y, 'level' => $level, 'avail' => $x['avail'], 'planned' => $x['planned'], 'free' => $x['free']];
        }
    }
    return $out;
}

/** Wysyłka przypomnień (bez dubli: osoba + okres + poziom + kanał). dry_run = tylko plan. */
function sc_hours_alert_run(bool $dry = false, ?string $today = null): array {
    ti_sched_migrate();
    $s = sc_hours_alert_settings();
    $plan = sc_hours_alert_plan($today);
    $res = ['enabled' => $s['enabled'], 'plan' => $plan, 'sent' => 0, 'skipped' => 0];
    if ($dry || !$s['enabled']) return $res;
    require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
    $mgr = [];
    foreach ($plan as $a) {
        $txt = $a['level'] === 'over'
            ? 'W okresie ' . $a['period'] . ' zaplanowano ' . sc_hours_fmt($a['planned']) . ' h przy puli ' . sc_hours_fmt($a['avail']) . ' h (ponad pulę o ' . sc_hours_fmt(-$a['free']) . ' h).'
            : 'W okresie ' . $a['period'] . ' zostało ' . sc_hours_fmt($a['free']) . ' h wolnych z puli ' . sc_hours_fmt($a['avail']) . ' h.';
        if ($s['person'] && filter_var($a['email'], FILTER_VALIDATE_EMAIL)
            && !db_one("SELECT 1 FROM k30_sc_hours_alerts WHERE instructor_id=? AND period_key=? AND level=? AND channel='email'", [$a['iid'], $a['period_key'], $a['level']])) {
            try {
                mail_queue_add($a['email'], $a['name'], 'Kończy się pula godzin: ' . $a['period'], '<p>Dzień dobry,</p><p>' . h($txt) . '</p><p>Szczegóły znajdziesz w panelu dydaktyka, w „Moich godzinach”.</p>', '', 'ti_hours_alert', $a['iid']);
                db_exec("INSERT OR IGNORE INTO k30_sc_hours_alerts (instructor_id,period_key,level,channel,status,detail) VALUES (?,?,?,?,?,?)", [$a['iid'], $a['period_key'], $a['level'], 'email', 'sent', $txt]);
                $res['sent']++;
            } catch (\Throwable $e) { error_log('sc_hours_alert_run: ' . $e->getMessage()); }
        } else $res['skipped']++;
        if (!db_one("SELECT 1 FROM k30_sc_hours_alerts WHERE instructor_id=? AND period_key=? AND level=? AND channel='manager'", [$a['iid'], $a['period_key'], $a['level']])) $mgr[] = $a + ['txt' => $txt];
    }
    if ($mgr && filter_var($s['manager'], FILTER_VALIDATE_EMAIL)) {
        $rows = implode('', array_map(fn($a) => '<li><strong>' . h($a['name']) . '</strong>: ' . h($a['txt']) . '</li>', $mgr));
        mail_queue_add($s['manager'], '', 'Pula godzin: ' . count($mgr) . ' os. blisko lub ponad pulę', '<p>Osoby, którym kończy się pula godzin:</p><ul>' . $rows . '</ul><p>Planowanie › Liczba dostępnych godzin.</p>', '', 'ti_hours_alert', 0);
        foreach ($mgr as $a) db_exec("INSERT OR IGNORE INTO k30_sc_hours_alerts (instructor_id,period_key,level,channel,status,detail) VALUES (?,?,?,?,?,?)", [$a['iid'], $a['period_key'], $a['level'], 'manager', 'sent', $a['txt']]);
        $res['sent']++;
    }
    return $res;
}
