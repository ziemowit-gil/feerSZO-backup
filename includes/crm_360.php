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
require_once __DIR__ . '/crm_relations.php';   // etykiety relacji w zakładce 360
if (is_file(__DIR__ . '/donors.php')) require_once __DIR__ . '/donors.php';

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
    'mautic'   => ['Mautic',        'bi-envelope-open'],
    'comm'     => ['Wiadomość',     'bi-chat-left-text'],
    'campaign' => ['Kampania',      'bi-megaphone'],
    'contract' => ['Umowa',         'bi-file-earmark-text'],
    'volunteer'=> ['Wolontariat',   'bi-people'],
    'task'     => ['Zadanie',       'bi-check2-square'],
    'note'     => ['Notatka',       'bi-sticky'],
    'payment'  => ['Płatność',      'bi-cash-coin'],
    'homework' => ['Praca domowa',  'bi-journal-check'],
    'consent'  => ['Zgoda',         'bi-shield-check'],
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
        'comms_in' => 0, 'comms_out' => 0, 'last_in' => null, 'last_out' => null,
        'camp_sent' => 0, 'camp_opened' => 0, 'camp_clicked' => 0,
        'contracts' => 0, 'tasks_open' => 0, 'tasks_late' => 0,
        'billed' => 0.0, 'paid' => 0.0, 'homework' => 0, 'volunteer' => 0,
    ];
    $alerts = [];

    $can_view = crm_beneficiary_can_view();
    $clients  = [];
    if ($can_view) {
        try { $clients = crm_contact_beneficiaries($contact)['linked']; } catch (\Throwable $e) { $clients = []; }
    }
    $client_ids = array_values(array_filter(array_map(fn($c) => (int)($c['id'] ?? 0), $clients)));
    $courses = [];
    $account = null;
    $accounts = [];

    if ($client_ids) {
        $in = implode(',', array_fill(0, count($client_ids), '?'));

        // Kursy z frekwencją
        foreach (_c360_all("SELECT e.id, e.client_id, e.course_id, e.status, e.start_date, e.end_date, e.created_at, k.name, k.group_code, k.status AS course_status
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
                'client_id' => (int)($e['client_id'] ?? 0),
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

        // Rozliczenia kursanta: naliczone i wpłacone
        $bill = _c360_one("SELECT SUM(COALESCE(manual_amount, amount) + COALESCE(adjustment,0)) s FROM k30_ti_billing WHERE client_id IN ($in) AND cancelled_at IS NULL", $client_ids);
        $paid = _c360_one("SELECT SUM(amount) s FROM k30_ti_payments WHERE client_id IN ($in)", $client_ids);
        $stats['billed'] = (float)($bill['s'] ?? 0); $stats['paid'] = (float)($paid['s'] ?? 0);
        foreach (_c360_all("SELECT amount, paid_at, method FROM k30_ti_payments WHERE client_id IN ($in) ORDER BY paid_at DESC LIMIT 10", $client_ids) as $pm) {
            $add((string)$pm['paid_at'], 'payment', 'Wpłata za zajęcia ' . number_format((float)$pm['amount'], 2, ',', ' ') . ' zł', (string)($pm['method'] ?? ''));
        }
        foreach (_c360_all("SELECT h.submitted_at, h.status, h.grade, hw.title FROM k30_ti_homework_submissions h LEFT JOIN k30_ti_homework hw ON hw.id=h.homework_id
                             WHERE h.client_id IN ($in) ORDER BY h.submitted_at DESC LIMIT 10", $client_ids) as $hw) {
            $stats['homework']++;
            $add((string)$hw['submitted_at'], 'homework', 'Praca domowa' . (!empty($hw['title']) ? ': ' . $hw['title'] : ''), trim(($hw['grade'] ? 'ocena ' . $hw['grade'] : '') . ' ' . ($hw['status'] ?? '')));
        }
        foreach (_c360_all("SELECT created_at, status, reason FROM k30_ti_unenroll_requests WHERE client_id IN ($in) ORDER BY created_at DESC LIMIT 5", $client_ids) as $u) {
            $add((string)$u['created_at'], 'course', 'Wniosek o wypisanie z kursu', (string)$u['status']);
        }
        foreach (_c360_all("SELECT expires_at, status FROM k30_ti_client_licenses WHERE client_id IN ($in) AND expires_at IS NOT NULL AND status='active'", $client_ids) as $lc) {
            if ($lc['expires_at'] >= date('Y-m-d') && $lc['expires_at'] <= date('Y-m-d', strtotime('+30 days'))) {
                $alerts[] = ['warn', 'Licencja programu wygasa ' . date('d.m.Y', strtotime((string)$lc['expires_at'])) . '.'];
            }
        }

        // Konta w panelu kursanta (każdy powiązany kursant może mieć własny login)
        $accounts = _c360_all("SELECT a.id, a.client_id, a.login, a.login_alias, a.is_active, a.last_login, a.created_at, a.simple_mode,
                                      a.student_no, a.must_change_password, a.child_access_blocked, c.name AS client_name
                                 FROM k30_ti_student_accounts a JOIN k30_clients c ON c.id=a.client_id
                                WHERE a.client_id IN ($in) ORDER BY a.is_active DESC, a.last_login DESC", $client_ids);
        $account = $accounts[0] ?? null;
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

    // Korespondencja (wszystkie kanały) i kampanie mailowe
    $since12 = date('Y-m-d', strtotime('-12 months'));
    foreach (_c360_all("SELECT direction, COUNT(*) n, MAX(sent_at) last FROM crm_communications
                         WHERE contact_id=? AND COALESCE(crm_hidden,0)=0 AND sent_at >= ? GROUP BY direction", [$cid, $since12]) as $r) {
        $out = in_array($r['direction'], ['out', 'outgoing'], true);
        $stats[$out ? 'comms_out' : 'comms_in'] += (int)$r['n'];
        $k = $out ? 'last_out' : 'last_in';
        if ((string)$r['last'] > (string)$stats[$k]) $stats[$k] = $r['last'];
    }
    foreach (_c360_all("SELECT id, channel, direction, subject, sent_at FROM crm_communications
                         WHERE contact_id=? AND COALESCE(crm_hidden,0)=0 ORDER BY sent_at DESC LIMIT 25", [$cid]) as $m) {
        $out = in_array($m['direction'], ['out', 'outgoing'], true);
        $add((string)$m['sent_at'], 'comm', ($out ? '→ ' : '← ') . ($m['subject'] ?: (CRM_CHANNELS[$m['channel']]['label'] ?? $m['channel'])),
             (CRM_CHANNELS[$m['channel']]['label'] ?? (string)$m['channel']) . ($out ? ', wysłana' : ', odebrana'));
    }
    foreach (_c360_all("SELECT r.sent_at, r.opened_at, r.first_clicked_at, r.unsubscribed_at, c.name FROM crm_campaign_recipients r
                          LEFT JOIN crm_campaigns c ON c.id=r.campaign_id WHERE r.contact_id=? AND r.sent_at IS NOT NULL ORDER BY r.sent_at DESC LIMIT 20", [$cid], true) as $r) {
        $stats['camp_sent']++; if ($r['opened_at']) $stats['camp_opened']++; if ($r['first_clicked_at']) $stats['camp_clicked']++;
        $add((string)$r['sent_at'], 'campaign', 'Kampania: ' . ($r['name'] ?? ''),
             $r['unsubscribed_at'] ? 'wypisał(a) się' : ($r['first_clicked_at'] ? 'kliknął(-ęła)' : ($r['opened_at'] ? 'otworzył(a)' : 'nieotwarta')));
    }

    // Umowy
    try {
        foreach (crm_contact_contracts($contact) as $k) {
            $stats['contracts']++;
            $add($k['date'] ?: null, 'contract', $k['label'] . ($k['number'] ? ' ' . $k['number'] : ''), (string)$k['status']);
        }
    } catch (\Throwable $e) {}

    // Wolontariat (zgłoszenia po e-mailu)
    if ($email !== '') {
        foreach (_c360_all("SELECT a.created_at, a.status, o.title FROM volunteer_applications a LEFT JOIN volunteer_offers o ON o.id=a.volunteer_offer_id
                             WHERE LOWER(a.candidate_email)=? ORDER BY a.created_at DESC LIMIT 10", [$email]) as $v) {
            $stats['volunteer']++;
            $add((string)$v['created_at'], 'volunteer', 'Zgłoszenie wolontariackie' . ($v['title'] ? ': ' . $v['title'] : ''), (string)$v['status']);
        }
    }

    // Zadania i notatki CRM
    foreach (_c360_all("SELECT title, due_date, status, done_at, created_at FROM crm_tasks WHERE contact_id=? ORDER BY COALESCE(done_at, due_date, created_at) DESC LIMIT 20", [$cid], true) as $t) {
        $done = !empty($t['done_at']) || in_array($t['status'], ['done', 'zrobione', 'closed'], true);
        if (!$done) { $stats['tasks_open']++; if ($t['due_date'] && $t['due_date'] < date('Y-m-d')) $stats['tasks_late']++; }
        $add($done ? ($t['done_at'] ?: $t['created_at']) : ($t['due_date'] ?: $t['created_at']), 'task', (string)$t['title'], $done ? 'zrobione' : 'do zrobienia');
    }
    foreach (_c360_all("SELECT body, created_at FROM crm_notes WHERE contact_id=? ORDER BY created_at DESC LIMIT 10", [$cid], true) as $n) {
        $add((string)$n['created_at'], 'note', mb_strimwidth(trim(preg_replace('/\s+/u', ' ', strip_tags((string)$n['body']))), 0, 90, '…'));
    }

    // Zgody (ostatnia decyzja dla każdego celu)
    $consents = [];
    foreach (_c360_all("SELECT c.purpose_id, c.granted, c.event_at, p.nazwa, p.valid_months FROM crm_consents c JOIN crm_consent_purposes p ON p.id=c.purpose_id
                         WHERE c.contact_id=? ORDER BY c.event_at", [$cid], true) as $c) {
        $consents[(int)$c['purpose_id']] = $c;
    }
    foreach ($consents as $c) {
        $add((string)$c['event_at'], 'consent', ((int)$c['granted'] ? 'Zgoda: ' : 'Wycofanie zgody: ') . $c['nazwa']);
        if ((int)$c['granted'] && (int)$c['valid_months'] > 0) {
            $exp = date('Y-m-d', strtotime($c['event_at'] . ' +' . (int)$c['valid_months'] . ' months'));
            if ($exp < date('Y-m-d', strtotime('+30 days'))) $alerts[] = ['warn', 'Zgoda „' . $c['nazwa'] . '” ' . ($exp < date('Y-m-d') ? 'wygasła ' : 'wygasa ') . date('d.m.Y', strtotime($exp)) . '.'];
        }
    }

    usort($tl, fn($a, $b) => strcmp($b['date'], $a['date']));
    foreach ($tl as $t) if (!$t['future']) { $stats['last_activity'] = $t['date']; break; }

    // ── Na co zwrócić uwagę ──
    foreach ($courses as $c) {
        if ($c['active'] && $c['lessons'] >= 4 && $c['pct'] !== null && $c['pct'] < 60) {
            $alerts[] = ['danger', 'Niska frekwencja na kursie „' . $c['name'] . '”: ' . $c['pct'] . '%.'];
        }
    }
    $due = $stats['billed'] - $stats['paid'];
    if ($due > 0.5) $alerts[] = ['warn', 'Do zapłaty za zajęcia: ' . number_format($due, 2, ',', ' ') . ' zł.'];
    if ($stats['tasks_late']) $alerts[] = ['danger', 'Zadania po terminie: ' . $stats['tasks_late'] . '.'];
    try {
        if (function_exists('donor_summary_for_contact')) {
            $don = donor_summary_for_contact($cid);
            if ($don && $don['unthanked']) $alerts[] = ['warn', 'Wpłaty bez podziękowania: ' . $don['unthanked'] . '.'];
            if ($don) $stats['donor_segment'] = DONOR_SEGMENTS[$don['segment']] ?? $don['segment'];
        }
    } catch (\Throwable $e) {}
    $lastTouch = max((string)$stats['last_in'], (string)$stats['last_out'], (string)($stats['last_activity'] ?? ''));
    if ($lastTouch !== '' && $lastTouch < date('Y-m-d', strtotime('-90 days'))) {
        $alerts[] = ['info', 'Brak kontaktu od ' . (int)floor((time() - strtotime($lastTouch)) / 86400) . ' dni.'];
    }
    if (trim((string)($contact['email'] ?? '')) === '') $alerts[] = ['info', 'Brak adresu e-mail — nie trafi do wysyłek ani ścieżek.'];
    elseif (!empty($contact['email_opt_out'])) $alerts[] = ['info', 'Wypisany(-a) z wysyłek e-mail.'];
    if ($stats['camp_sent'] >= 3 && !$stats['camp_opened']) $alerts[] = ['info', 'Nie otwiera kampanii mailowych (' . $stats['camp_sent'] . ' bez otwarcia).'];

    // ── Wskaźnik zaangażowania 0–100: aktywność z 12 miesięcy, świeżość i różnorodność kontaktu ──
    $recent = array_filter($tl, fn($t) => !$t['future'] && $t['date'] >= $since12);
    $kinds  = count(array_unique(array_column($recent, 'kind')));
    $days   = $stats['last_activity'] ? (time() - strtotime((string)$stats['last_activity'])) / 86400 : 9999;
    $fresh  = $days <= 30 ? 40 : ($days <= 90 ? 28 : ($days <= 180 ? 15 : ($days <= 365 ? 6 : 0)));
    $score  = (int)min(100, $fresh + min(35, count($recent) * 1.5) + min(25, $kinds * 5));
    $stats['score'] = $score;
    $stats['score_label'] = $score >= 70 ? 'wysokie' : ($score >= 40 ? 'średnie' : ($score > 0 ? 'niskie' : 'brak'));

    // ── Profil ──
    $profile = [
        'age'       => !empty($contact['data_urodzenia']) ? (int)date_diff(date_create((string)$contact['data_urodzenia']), date_create('today'))->y : null,
        'groups'    => array_column(_c360_all("SELECT g.name FROM crm_group_members m JOIN crm_groups g ON g.id=m.group_id WHERE m.contact_id=? ORDER BY g.name", [$cid], true), 'name'),
        'tags'      => array_column(_c360_all("SELECT tag FROM crm_tags WHERE contact_id=? ORDER BY tag", [$cid], true), 'tag'),
        'categories'=> array_column(_c360_all("SELECT c.label FROM crm_contact_categories cc JOIN crm_categories c ON c.id=cc.category_id WHERE cc.contact_id=? ORDER BY c.sort_order", [$cid], true), 'label'),
        'services'  => array_column(_c360_all("SELECT t.nazwa FROM crm_contact_services s JOIN crm_service_types t ON t.id=s.service_type_id WHERE s.contact_id=? ORDER BY t.sort_order", [$cid], true), 'nazwa'),
        'household' => null,
        'relations' => _c360_all("SELECT r.relation_type, CASE WHEN r.contact_a_id=? THEN 'a' ELSE 'b' END AS side, c.id, c.imie_nazwisko FROM crm_relations r JOIN crm_contacts c ON c.id = CASE WHEN r.contact_a_id=? THEN r.contact_b_id ELSE r.contact_a_id END
                                   WHERE (r.contact_a_id=? OR r.contact_b_id=?) AND c.crm_active=1 ORDER BY c.imie_nazwisko LIMIT 12", [$cid, $cid, $cid, $cid], true),
        'consents'  => array_map(fn($c) => ['name' => $c['nazwa'], 'granted' => (bool)(int)$c['granted'], 'at' => $c['event_at']], array_values($consents)),
    ];
    if (!empty($contact['household_id'])) {
        $hh = _c360_one("SELECT id, name FROM crm_households WHERE id=?", [(int)$contact['household_id']], true);
        if ($hh) {
            $hh['members'] = _c360_all("SELECT id, imie_nazwisko FROM crm_contacts WHERE household_id=? AND id<>? AND crm_active=1 ORDER BY imie_nazwisko", [(int)$hh['id'], $cid], true);
            $profile['household'] = $hh;
        }
    }

    return [
        'alerts'      => $alerts,
        'profile'     => $profile,
        'participant' => (bool)$client_ids || $stats['events'] > 0,
        'can_view'    => $can_view,
        'clients'     => $clients,
        'stats'       => $stats,
        'courses'     => $courses,
        'account'     => $account,
        'accounts'    => $accounts,
        'timeline'    => $tl,
    ];
}
