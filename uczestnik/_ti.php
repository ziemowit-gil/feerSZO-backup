<?php
/**
 * uczestnik/_ti.php — zakładka „Zajęcia” w Portalu beneficjenta (strona kursanta instytucji szkoleniowej).
 * Te same dane i funkcje co panel kursanta (karty30/ti/kursant/index.php): lekcje, prośby o odwołanie
 * i przesunięcie (czekają na prowadzącego), zadania z oddawaniem. Tylko konta kursanta powiązane z kontaktem
 * (crm_portal_student_accounts — aktywne, bez blokady dostępu dziecka).
 */
$_root = dirname(__DIR__);
require_once $_root . '/includes/karty30.php';
require_once $_root . '/includes/owncloud.php';
require_once $_root . '/includes/ti_messages.php';
require_once $_root . '/includes/ti_reschedule.php';
require_once $_root . '/includes/ti_notifications.php';

/** Kursanci (client_id => imię i nazwisko) dostępni dla kontaktu. */
function portal_ti_clients(array $contact): array {
    $out = [];
    foreach (crm_portal_student_accounts((int)$contact['id']) as $a) $out[(int)$a['client_id']] = (string)$a['client_name'];
    return $out;
}

/**
 * Czy kontakt widzi rozliczenia kursanta $client_id: 'hidden' — kierownik ukrył rozliczenia w Ewidencji (billing_hidden),
 * 'minor' — konto osoby niepełnoletniej oglądane przez nią samą (płatności prowadzi rodzic/opiekun), 'ok' — widoczne.
 * Rodzic/opiekun (relacja w CRM albo e-mail opiekuna na koncie) widzi rozliczenia dziecka.
 */
function portal_ti_billing_state(array $contact, int $client_id): string {
    $a = db_one("SELECT MAX(COALESCE(billing_hidden,0)) bh, MAX(COALESCE(is_minor,0)) mn, GROUP_CONCAT(LOWER(TRIM(COALESCE(guardian_email,''))), ' ') ge
                 FROM k30_ti_student_accounts WHERE client_id=? AND is_active=1", [$client_id]);
    if (!$a) return 'ok';
    if ((int)$a['bh']) return 'hidden';
    if (!(int)$a['mn']) return 'ok';
    $mail = mb_strtolower(trim((string)($contact['email'] ?? '')));
    if ($mail !== '' && in_array($mail, explode(' ', (string)$a['ge']), true)) return 'ok';
    try {
        require_once dirname(__DIR__) . '/includes/crm_beneficiary.php';
        foreach (crm_portal_ward_contacts((int)$contact['id']) as $w)
            foreach (crm_contact_beneficiaries($w)['linked'] as $cl) if ((int)$cl['id'] === $client_id) return 'ok';
    } catch (\Throwable $e) {}
    return 'minor';
}

/**
 * Czy panel kursanta otworzy zakładkę $tab dla konta $accountId. Konto w trybie uproszczonym (student_simple_mode > 0,
 * domyślny) ma tylko część zakładek, pozostałe panel zamienia na Lekcje — portal takich pozycji nie pokazuje.
 */
function portal_ti_panel_tab_ok(int $accountId, string $tab): bool {
    require_once dirname(__DIR__) . '/karty30/ti/kursant/auth.php';
    if (student_simple_mode($accountId) === 0) return true;
    return in_array($tab, student_simple_allowed($accountId, 'tabs'), true);
}

/** Czy choć jedno konto kursanta z listy otworzy zakładkę panelu. */
function portal_ti_panel_tab_any(array $accounts, string $tab): bool {
    foreach ($accounts as $a) if (portal_ti_panel_tab_ok((int)$a['id'], $tab)) return true;
    return false;
}

/** Lekcja kursu, na który kursant jest aktywnie zapisany (albo null). */
function portal_ti_own_session(int $client_id, int $session_id): ?array {
    return db_one("SELECT s.id, s.status, s.lesson_date, s.time_from, c.name AS course_name FROM k30_ti_sessions s
                   JOIN k30_ti_enrollments e ON e.course_id=s.course_id AND e.client_id=? AND e.status='active'
                   JOIN k30_ti_courses c ON c.id=s.course_id WHERE s.id=?", [$client_id, $session_id]) ?: null;
}

/** Lekcje kursanta od $from do $to (Y-m-d) z jego udziałem, prośbami i linkiem do zajęć online. */
function portal_ti_lessons(int $client_id, string $from, string $to): array {
    $q = fn(string $loc) => "SELECT s.*, c.name AS course_name, c.default_meeting_url AS course_meeting_url, $loc
                COALESCE(a.cancelled,0) AS att_cancelled, COALESCE(a.cancel_pending,0) AS att_pending,
                COALESCE(a.attended,0) AS attended
           FROM k30_ti_sessions s
           JOIN k30_ti_courses c ON c.id=s.course_id
           JOIN k30_ti_enrollments e ON e.course_id=s.course_id AND e.client_id=? AND e.status='active'
           LEFT JOIN k30_ti_attendance a ON a.session_id=s.id AND a.client_id=?
          WHERE s.lesson_date BETWEEN ? AND ?
            AND (s.status IS NULL OR s.status NOT IN ('removed','reserved','remote_material'))
          ORDER BY s.lesson_date, s.time_from";
    $p = [$client_id, $client_id, $from, $to];
    try { $rows = db_all($q('c.location AS course_location,'), $p); }
    catch (\Throwable $e) { $rows = db_all($q("'' AS course_location,"), $p); }   // baza przed migracją kolumny location
    $resch = [];
    try {
        foreach (db_all("SELECT session_id, proposed_date, proposed_from, proposed_to FROM k30_ti_reschedule_requests WHERE client_id=? AND status='pending'", [$client_id]) as $r)
            $resch[(int)$r['session_id']] = $r;
    } catch (\Throwable $e) {}
    foreach ($rows as &$l) {
        $l['resch'] = $resch[(int)$l['id']] ?? null;
        $l['link'] = ($l['lesson_method'] ?? '') === 'stacjonarna' ? ''
            : (trim((string)($l['meeting_url'] ?? '')) !== '' ? (string)$l['meeting_url'] : (string)($l['course_meeting_url'] ?? ''));
    }
    unset($l);
    return $rows;
}

/** Dzień po polsku: dziś / jutro / „wtorek 09.12”. */
function portal_ti_day(string $d): string {
    $diff = (int)round((strtotime($d) - strtotime(date('Y-m-d'))) / 86400);
    if ($diff === 0) return 'dziś';
    if ($diff === 1) return 'jutro';
    if ($diff === -1) return 'wczoraj';
    $dn = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];
    return $dn[(int)date('w', strtotime($d))] . ' ' . date('d.m', strtotime($d));
}

function portal_ti_hours(array $l): string {
    $f = substr((string)$l['time_from'], 0, 5); $t = substr((string)$l['time_to'], 0, 5);
    return $f !== '' ? $f . ($t !== '' ? '–' . $t : '') : '';
}

/** Stan lekcji dla kursanta: [tekst, klasa]. */
function portal_ti_state(array $l): array {
    if ((string)$l['status'] === 'cancelled') return ['Zajęcia odwołane', 'pu-st-off'];
    if ((int)$l['att_cancelled'] === 1) return ['Twój udział odwołany', 'pu-st-off'];
    if ((int)$l['att_pending'] === 1) return ['Prośba o odwołanie czeka na prowadzącego', 'pu-st-wait'];
    if ($l['resch']) return ['Propozycja terminu ' . date('d.m', strtotime((string)$l['resch']['proposed_date']))
        . (trim((string)$l['resch']['proposed_from']) !== '' ? ', ' . substr((string)$l['resch']['proposed_from'], 0, 5) : '') . ' czeka na prowadzącego', 'pu-st-wait'];
    if (in_array((string)$l['status'], ['held', 'individual_change'], true)) return [(int)$l['attended'] ? 'Byłeś(-aś) obecny(-a)' : 'Odbyte', 'pu-st-done'];
    return ['Zaplanowane', 'pu-st-plan'];
}

/** Zadania kursanta: [do oddania, oddane]. */
function portal_ti_homework(int $client_id): array {
    try { $all = k30_ti_homework_for_client($client_id); } catch (\Throwable $e) { $all = []; }
    $todo = []; $done = [];
    foreach ($all as $h) { if (!empty($h['sub_id'])) $done[] = $h; else $todo[] = $h; }
    return [$todo, $done];
}

/**
 * Zmienne, których potrzebują widoki panelu kursanta włączane 1:1 w portalu
 * (karty30/ti/kursant/_tab_lekcje.php, _alt_zadania.php) — liczone tak samo jak w karty30/ti/kursant/index.php.
 */
function portal_ti_env(int $client_id, array $account, string $tab): array {
    $root = dirname(__DIR__);
    @require_once $root . '/includes/ext_access.php';
    $client = db_one("SELECT * FROM k30_clients WHERE id=?", [$client_id]) ?: [];
    $student = ['id' => (int)$account['id'], 'client_id' => $client_id, 'login' => (string)($account['login'] ?? '')];
    try { $lessons = k30_ti_client_lessons($client_id, 40); } catch (\Throwable $e) { $lessons = []; }
    try { $homeworks = k30_ti_homework_for_client($client_id); } catch (\Throwable $e) { $homeworks = []; }
    try { $materials = k30_ti_materials_for_client($client_id); } catch (\Throwable $e) { $materials = []; }
    try { $courses = k30_ti_client_courses($client_id); } catch (\Throwable $e) { $courses = []; }
    $fr = fn($l) => ($l['status'] ?? '') !== 'remote_material' && (int)($l['course_track_attendance'] ?? 1) === 1;
    $att = count(array_filter($lessons, fn($l) => $l['attended'] && $fr($l)));
    $frn = count(array_filter($lessons, $fr));
    $groups = [];
    $add = function (array $item, bool $isHw) use (&$groups) {
        $sid = (int)($item['session_id'] ?? 0);
        if (!isset($groups[$sid])) $groups[$sid] = ['session_id' => $sid, 'course_name' => $item['course_name'] ?? '', 'date' => $item['session_date'] ?? '',
            'topic' => $item['session_topic'] ?? '', 'materials' => [], 'homeworks' => []];
        $groups[$sid][$isHw ? 'homeworks' : 'materials'][] = $item;
    };
    foreach ($materials as $m) $add($m, false);
    foreach ($homeworks as $h) $add($h, true);
    uasort($groups, function ($a, $b) {
        if ($a['session_id'] === 0) return 1;
        if ($b['session_id'] === 0) return -1;
        return strcmp((string)$b['date'], (string)$a['date']);
    });
    $pins = [];
    try { if (function_exists('ext_enabled') && ext_enabled()) { ext_migrate(); $pins = ext_pins_for_sessions(array_map(fn($g) => (int)$g['session_id'], $groups)); } } catch (\Throwable $e) {}
    $calTok = k30_ti_calendar_token((int)$account['id']);
    $calHttps = rtrim(APP_URL, '/') . '/karty30/ti/kursant/ical.php?id=' . (int)$account['id'] . '&t=' . $calTok;
    $calWebcal = preg_replace('#^https?://#i', 'webcal://', $calHttps);
    try { $enr = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_enrollments WHERE client_id=? AND status='active'", [$client_id])['n'] ?? 0); } catch (\Throwable $e) { $enr = 0; }
    return [
        'KP_PORTAL' => true, 'KUR_UI' => 'alt', 'KUR_SIMPLE' => 0, 'tab' => $tab, 'vlab_token' => crm_portal_csrf(),
        'student' => $student, 'account' => $account, 'client' => $client, 'is_minor' => !empty($account['is_minor']),
        'lessons' => $lessons, 'homeworks_student' => $homeworks, 'materials_student' => $materials, 'courses' => $courses,
        'fr_counts' => $fr, 'total_lessons' => count($lessons), 'attended_count' => $att, 'fr_lessons' => $frn, 'pct' => $frn ? round($att / $frn * 100) : 0,
        'active_enroll_count' => $enr, 'dyd_groups' => $groups, 'ext_pins_by_session' => $pins, 'ti_ctx_switch_html' => '',
        'cal_https' => $calHttps, 'cal_webcal' => $calWebcal, 'cal_gcal' => 'https://calendar.google.com/calendar/r?cid=' . rawurlencode($calWebcal),
        'months_pl' => [1 => 'Sty', 2 => 'Lut', 3 => 'Mar', 4 => 'Kwi', 5 => 'Maj', 6 => 'Cze', 7 => 'Lip', 8 => 'Sie', 9 => 'Wrz', 10 => 'Paź', 11 => 'Lis', 12 => 'Gru'],
    ];
}
