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
