<?php
/**
 * includes/crm_360.php — kartoteka 360° uczestnika: cała historia osoby w jednym miejscu.
 *
 * Zbiera to, co SZO wie o osobie, z modułów, które dotąd trzymały to osobno:
 *   • Dydaktyka (kursy, obecności, oceny, egzaminy, zaświadczenia, rezerwacje, wypożyczenia
 *     laptopów, konto w panelu kursanta) i konsultacje z Kart 30 — przez potwierdzone
 *     powiązanie z kartoteką beneficjenta (crm_beneficiary_links / PESEL, crm_contact_beneficiaries),
 *   • wydarzenia (ev_registrations po kontakcie albo e-mailu), wydarzenia w kalendarzu CRM,
 *   • sprawy, działania, wpłaty, szanse w lejku, zdarzenia z Mautica.
 *
 * Dane z Dydaktyki i Kart 30 widzi tylko ktoś z dostępem do modułu (crm_beneficiary_can_view()),
 * i tylko fakty udziału: bez opisu problemu, treści konsultacji i uwag prowadzącego.
 * Każde źródło jest w try/catch — moduł może nie być wdrożony w danej instalacji.
 */

declare(strict_types=1);

require_once __DIR__ . '/crm.php';
require_once __DIR__ . '/crm_beneficiary.php';

const CRM_360_KINDS = [
    'course'   => ['Kurs',          'bi-mortarboard'],
    'lesson'   => ['Zajęcia',       'bi-easel'],
    'consult'  => ['Konsultacja',   'bi-person-video3'],
    'exam'     => ['Egzamin',       'bi-ui-checks-grid'],
    'cert'     => ['Zaświadczenie', 'bi-patch-check'],
    'booking'  => ['Rezerwacja',    'bi-calendar-check'],
    'loan'     => ['Wypożyczenie',  'bi-laptop'],
    'event'    => ['Wydarzenie',    'bi-calendar-event'],
    'case'     => ['Sprawa',        'bi-briefcase'],
    'activity' => ['Działanie',     'bi-telephone'],
    'donation' => ['Wpłata',        'bi-heart'],
    'opp'      => ['Szansa',        'bi-funnel'],
    'mautic'   => ['Komunikacja',   'bi-envelope-open'],
];

const CRM_360_ENROLL_STATUS = [
    'active' => 'w toku', 'completed' => 'ukończony', 'zakonczony' => 'ukończony', 'resigned' => 'rezygnacja',
    'rezygnacja' => 'rezygnacja', 'removed' => 'wypisany', 'cancelled' => 'anulowany', 'pending' => 'oczekuje', 'suspended' => 'zawieszony',
];

/** Wiersze z bazy modułu; brak tabeli = pusta lista. */
function _c360_all(string $sql, array $p = [], bool $crm = false): array
{
    try { return $crm ? crm_all($sql, $p) : db_all($sql, $p); } catch (\Throwable $e) { return []; }
}

function _c360_one(string $sql, array $p = [], bool $crm = false): ?array
{
    try { return $crm ? crm_one($sql, $p) : db_one($sql, $p); } catch (\Throwable $e) { return null; }
}

/**
 * @return array{
 *   participant: bool, can_view: bool, clients: array<int,array>,
 *   stats: array<string,mixed>, courses: array<int,array>, account: ?array,
 *   timeline: array<int,array{date:string,kind:string,title:string,detail:string,url:string,future:bool}>
 * }
 */
function crm_360_for_contact(array $contact): array
{
    $cid   = (int)$contact['id'];
    $email = mb_strtolower(trim((string)($contact['email'] ?? '')), 'UTF-8');
    $now   = date('Y-m-d H:i:s');
    $tl    = [];
    $add   = function (?string $date, string $kind, string $title, string $detail = '', string $url = '') use (&$tl, $now) {
        if (!$date) return;
        $tl[] = ['date' => $date, 'kind' => $kind, 'title' => $title, 'detail' => $detail, 'url' => $url, 'future' => $date > $now];
    };
    $stats = [
        'courses' => 0, 'courses_active' => 0, 'lessons' => 0, 'present' => 0, 'attendance_pct' => null,
        'consultations' => 0, 'events' => 0, 'certs' => 0, 'exams' => 0, 'grade_avg' => null,
        'cases_open' => 0, 'donations_sum' => 0.0, 'last_activity' => null,
    ];

    $can_view = crm_beneficiary_can_view();
    $clients  = [];
    if ($can_view) {
        try { $clients = crm_contact_beneficiaries($contact)['linked']; } catch (\Throwable $e) { $clients = []; }
    }
    $client_ids = array_values(array_filter(array_map(fn($c) => (int)($c['id'] ?? 0), $clients)));
    $courses = [];
    $account = null;

    if ($client_ids) {
        $in = implode(',', array_fill(0, count($client_ids), '?'));

        // Kursy z frekwencją
        foreach (_c360_all("SELECT e.id, e.course_id, e.status, e.start_date, e.end_date, e.created_at, k.name, k.group_code, k.status AS course_status
                              FROM k30_ti_enrollments e LEFT JOIN k30_ti_courses k ON k.id=e.course_id
                             WHERE e.client_id IN ($in) ORDER BY COALESCE(e.start_date, e.created_at) DESC", $client_ids) as $e) {
            $att = _c360_one("SELECT COUNT(*) total, SUM(CASE WHEN a.attended=1 THEN 1 ELSE 0 END) present, MAX(s.lesson_date) last
                                FROM k30_ti_attendance a JOIN k30_ti_sessions s ON s.id=a.session_id
                               WHERE a.client_id IN ($in) AND s.course_id=? AND COALESCE(a.cancelled,0)=0", [...$client_ids, (int)$e['course_id']]) ?? [];
            $next = _c360_one("SELECT MIN(lesson_date || ' ' || COALESCE(time_from,'')) d FROM k30_ti_sessions
                                WHERE course_id=? AND lesson_date >= ? AND COALESCE(status,'') NOT IN ('cancelled','odwolane')", [(int)$e['course_id'], date('Y-m-d')]);
            $total = (int)($att['total'] ?? 0); $present = (int)($att['present'] ?? 0);
            $active = !in_array((string)$e['status'], ['completed', 'zakonczony', 'resigned', 'rezygnacja', 'removed', 'cancelled'], true)
                      && (string)($e['course_status'] ?? '') !== 'closed';
            $courses[] = [
                'name'    => trim((string)($e['name'] ?? 'Kurs') . ($e['group_code'] ? ' (' . $e['group_code'] . ')' : '')),
                'status'  => CRM_360_ENROLL_STATUS[(string)$e['status']] ?? (string)$e['status'], 'active' => $active,
                'lessons' => $total, 'present' => $present, 'pct' => $total ? (int)round($present * 100 / $total) : null,
                'last'    => $att['last'] ?? null, 'next' => trim((string)($next['d'] ?? '')) ?: null,
                'url'     => APP_URL . '/karty30/ti/course.php?id=' . (int)$e['course_id'],
            ];
            $stats['courses']++; if ($active) $stats['courses_active']++;
            $stats['lessons'] += $total; $stats['present'] += $present;
            $add($e['start_date'] ?: $e['created_at'], 'course', 'Zapis na kurs: ' . ($e['name'] ?? ''), CRM_360_ENROLL_STATUS[(string)$e['status']] ?? (string)$e['status']);
            if (!empty($next['d'])) $add(trim((string)$next['d']), 'lesson', 'Najbliższe zajęcia: ' . ($e['name'] ?? ''));
        }
        if ($stats['lessons']) $stats['attendance_pct'] = (int)round($stats['present'] * 100 / $stats['lessons']);

        // Ostatnie zajęcia (obecność / nieobecność)
        foreach (_c360_all("SELECT s.lesson_date, s.time_from, s.topic, k.name, a.attended, a.no_show
                              FROM k30_ti_attendance a JOIN k30_ti_sessions s ON s.id=a.session_id LEFT JOIN k30_ti_courses k ON k.id=s.course_id
                             WHERE a.client_id IN ($in) AND COALESCE(a.cancelled,0)=0 AND s.lesson_date <= ?
                             ORDER BY s.lesson_date DESC LIMIT 15", [...$client_ids, date('Y-m-d')]) as $s) {
            $add(trim($s['lesson_date'] . ' ' . ($s['time_from'] ?? '')), 'lesson', (string)($s['name'] ?? 'Zajęcia') . ($s['topic'] ? ': ' . $s['topic'] : ''),
                 (int)$s['attended'] === 1 ? 'obecność' : ((int)($s['no_show'] ?? 0) ? 'nieobecność bez uprzedzenia' : 'nieobecność'));
        }

        // Konsultacje (bez treści) i zaplanowane spotkania
        foreach (_c360_all("SELECT c.consultation_datetime d, c.duration_minutes m, c.status, u.name consultant
                              FROM k30_consultations c LEFT JOIN users u ON u.id=c.consultant_id
                             WHERE c.client_id IN ($in) ORDER BY c.consultation_datetime DESC LIMIT 30", $client_ids) as $c) {
            $stats['consultations']++;
            $add((string)$c['d'], 'consult', 'Konsultacja' . ($c['consultant'] ? ' — ' . $c['consultant'] : ''), trim(($c['m'] ? $c['m'] . ' min' : '') . ' ' . ($c['status'] ?? '')));
        }
        foreach (_c360_all("SELECT start_time, duration_minutes m FROM k30_schedules
                             WHERE client_id IN ($in) AND start_time >= ? AND COALESCE(status,'') NOT IN ('cancelled','odwolane') ORDER BY start_time LIMIT 5", [...$client_ids, $now]) as $s) {
            $add((string)$s['start_time'], 'consult', 'Zaplanowane spotkanie', $s['m'] ? $s['m'] . ' min' : '');
        }

        // Egzaminy, oceny, zaświadczenia
        foreach (_c360_all("SELECT submitted_at, started_at, score, max_score, status FROM k30_ti_exam_attempts WHERE client_id IN ($in) ORDER BY id DESC LIMIT 10", $client_ids) as $x) {
            $stats['exams']++;
            $add($x['submitted_at'] ?: $x['started_at'], 'exam', 'Egzamin',
                 $x['max_score'] ? rtrim(rtrim(number_format((float)$x['score'], 1, ',', ''), '0'), ',') . ' / ' . (float)$x['max_score'] . ' pkt' : (string)$x['status']);
        }
        $g = _c360_one("SELECT AVG(value_num) a FROM k30_ti_grades WHERE client_id IN ($in) AND value_num IS NOT NULL", $client_ids);
        if (!empty($g['a'])) $stats['grade_avg'] = round((float)$g['a'], 2);
        foreach (_c360_all("SELECT c.issued_at, c.valid_to, c.revoked_at, k.name FROM k30_ti_certs c LEFT JOIN k30_ti_courses k ON k.id=c.course_id
                             WHERE c.client_id IN ($in) ORDER BY c.issued_at DESC", $client_ids) as $c) {
            $stats['certs']++;
            $add((string)$c['issued_at'], 'cert', 'Zaświadczenie / certyfikat: ' . ($c['name'] ?? ''), $c['revoked_at'] ? 'unieważnione' : '');
        }

        // Rezerwacje terminów i wypożyczenia laptopów
        foreach (_c360_all("SELECT b.status, s.starts_at, s.subject_label FROM k30_rk_bookings b JOIN k30_rk_slots s ON s.id=b.slot_id
                             WHERE b.client_id IN ($in) ORDER BY s.starts_at DESC LIMIT 10", $client_ids) as $b) {
            $add((string)$b['starts_at'], 'booking', 'Rezerwacja: ' . ($b['subject_label'] ?: 'termin'), (string)$b['status']);
        }
        foreach (_c360_all("SELECT loaned_at, returned_at FROM k30_pl_laptop_loans WHERE client_id IN ($in) ORDER BY loaned_at DESC LIMIT 10", $client_ids) as $l) {
            $add((string)$l['loaned_at'], 'loan', 'Wypożyczenie laptopa', $l['returned_at'] ? 'zwrócony ' . date('d.m.Y', strtotime((string)$l['returned_at'])) : 'niezwrócony');
        }

        // Konto w panelu kursanta
        $account = _c360_one("SELECT client_id, login, is_active, last_login, created_at FROM k30_ti_student_accounts
                               WHERE client_id IN ($in) ORDER BY is_active DESC, last_login DESC LIMIT 1", $client_ids);
    }

    // Wydarzenia (rejestracje po kontakcie, a bez powiązania — po e-mailu)
    foreach (_c360_all("SELECT r.status, r.checked_in_at, r.created_at, e.title, e.start_at, e.id eid
                          FROM ev_registrations r JOIN ev_events e ON e.id=r.event_id
                         WHERE r.crm_contact_id=? OR (r.crm_contact_id IS NULL AND ? <> '' AND LOWER(r.email)=?)
                         ORDER BY e.start_at DESC LIMIT 30", [$cid, $email, $email]) as $r) {
        $stats['events']++;
        $add((string)($r['start_at'] ?: $r['created_at']), 'event', (string)$r['title'],
             $r['checked_in_at'] ? 'obecność potwierdzona' : ($r['status'] === 'cancelled' ? 'rezygnacja' : 'zapisany(-a)'),
             APP_URL . '/events/manage.php?id=' . (int)$r['eid']);
    }
    foreach (_c360_all("SELECT title, event_date, event_time, status FROM crm_events WHERE contact_id=? ORDER BY event_date DESC LIMIT 20", [$cid], true) as $e) {
        $add(trim($e['event_date'] . ' ' . ($e['event_time'] ?? '')), 'event', (string)$e['title'], (string)($e['status'] ?? ''));
    }

    // CRM: sprawy, działania, wpłaty, szanse
    foreach (_c360_all("SELECT id, title, status, created_at, closed_at, case_number FROM crm_cases WHERE contact_id=? ORDER BY created_at DESC LIMIT 20", [$cid], true) as $c) {
        if (empty($c['closed_at'])) $stats['cases_open']++;
        $add((string)$c['created_at'], 'case', ($c['case_number'] ? $c['case_number'] . ' ' : '') . $c['title'], (string)$c['status'],
             APP_URL . '/crm/cases/view.php?id=' . (int)$c['id']);
    }
    foreach (_c360_all("SELECT type, title, status, COALESCE(completed_at, scheduled_at, created_at) d FROM crm_activities WHERE contact_id=? ORDER BY d DESC LIMIT 20", [$cid], true) as $a) {
        $add((string)$a['d'], 'activity', (string)($a['title'] ?: $a['type']), (string)$a['status']);
    }
    foreach (_c360_all("SELECT amount, currency, donation_date, purpose, kind FROM donations WHERE contact_id=? AND deleted_at IS NULL ORDER BY donation_date DESC LIMIT 20", [$cid], true) as $d) {
        $stats['donations_sum'] += (float)$d['amount'];
        $add((string)$d['donation_date'], 'donation', 'Wpłata ' . number_format((float)$d['amount'], 2, ',', ' ') . ' ' . ($d['currency'] ?: 'zł'), (string)($d['purpose'] ?? ''));
    }
    foreach (_c360_all("SELECT id, title, stage, amount, created_at FROM crm_opportunities WHERE contact_id=? AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 10", [$cid], true) as $o) {
        $add((string)$o['created_at'], 'opp', (string)$o['title'], (string)$o['stage'], APP_URL . '/crm/pipeline/form.php?id=' . (int)$o['id']);
    }
    foreach (_c360_all("SELECT kind, title, occurred_at FROM mautic_events WHERE contact_id=? ORDER BY occurred_at DESC LIMIT 15", [$cid], true) as $m) {
        $add((string)$m['occurred_at'], 'mautic', (string)$m['title']);
    }

    usort($tl, fn($a, $b) => strcmp($b['date'], $a['date']));
    foreach ($tl as $t) if (!$t['future']) { $stats['last_activity'] = $t['date']; break; }

    return [
        'participant' => (bool)$client_ids || $stats['events'] > 0,
        'can_view'    => $can_view,
        'clients'     => $clients,
        'stats'       => $stats,
        'courses'     => $courses,
        'account'     => $account,
        'timeline'    => $tl,
    ];
}
