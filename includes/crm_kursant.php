<?php
/**
 * includes/crm_kursant.php — dane kursanta TI na karcie kontaktu CRM (2026-12-05).
 * Odczyt bez zmian w danych: oceny i ostatnie lekcje (zakładka „Instytucja szkoleniowa”), oceny końcowe z zatwierdzonych
 * protokołów i zaświadczenia ze szkoleń (mautic_certificates po e-mailu), alerty nad zakładkami (nieobecności z rzędu,
 * niedopłata, niezaakceptowane regulaminy) i szybkie akcje. Każda funkcja jest odporna na brak tabel (try/catch → []).
 */

/** Oceny kursanta pogrupowane po kursie: [course_id => ['name'=>…, 'avg'=>?float, 'grades'=>[…]]]. */
function crm_kursant_grades(int $clientId): array {
    $out = [];
    try {
        foreach (db_all("SELECT g.course_id, c.name AS course_name, g.value_text, g.value_num, g.weight, g.category, g.description, g.created_at
                           FROM k30_ti_grades g JOIN k30_ti_courses c ON c.id=g.course_id
                          WHERE g.client_id=? ORDER BY c.name COLLATE NOCASE, g.created_at, g.id", [$clientId]) as $g) {
            $cid = (int)$g['course_id'];
            $out[$cid] ??= ['name' => (string)$g['course_name'], 'grades' => [], 's' => 0.0, 'w' => 0.0];
            $out[$cid]['grades'][] = $g;
            if ($g['value_num'] !== null && $g['value_num'] !== '') { $out[$cid]['s'] += (float)$g['value_num'] * (float)$g['weight']; $out[$cid]['w'] += (float)$g['weight']; }
        }
    } catch (\Throwable $e) { return []; }
    foreach ($out as &$c) { $c['avg'] = $c['w'] > 0 ? round($c['s'] / $c['w'], 2) : null; unset($c['s'], $c['w']); }
    return $out;
}

/** Ostatnie lekcje kursanta (do dziś) z obecnością. */
function crm_kursant_recent_lessons(int $clientId, int $limit = 6): array {
    try {
        return db_all("SELECT s.lesson_date, s.time_from, s.topic, c.name AS course_name, a.attended, a.cancelled, a.no_show
                         FROM k30_ti_attendance a JOIN k30_ti_sessions s ON s.id=a.session_id JOIN k30_ti_courses c ON c.id=s.course_id
                        WHERE a.client_id=? AND s.lesson_date<=date('now','localtime') AND s.status NOT LIKE 'cancel%'
                        ORDER BY s.lesson_date DESC, s.time_from DESC LIMIT ?", [$clientId, $limit]);
    } catch (\Throwable $e) { return []; }
}

/** Oceny końcowe z zatwierdzonych protokołów. */
function crm_kursant_final_grades(int $clientId): array {
    try {
        require_once __DIR__ . '/ti_protocols.php';
        return ti_protocol_final_grades_for_client($clientId);
    } catch (\Throwable $e) { return []; }
}

/** Zaświadczenia ze szkoleń wystawione na adres e-mail kontaktu (moduł Mautic). */
function crm_kursant_certificates(string $email): array {
    $email = trim($email);
    if ($email === '') return [];
    try {
        require_once __DIR__ . '/mautic_api.php';
        mautic_api_migrate();
        return array_map(fn($r) => $r + ['url' => mautic_certificate_download_url((string)$r['download_token'])],
            db_all("SELECT training_title, cert_number, download_token, created_at FROM mautic_certificates WHERE lower(email)=lower(?) ORDER BY created_at DESC LIMIT 30", [$email]));
    } catch (\Throwable $e) { return []; }
}

/**
 * Alerty dla kursantów kontaktu: [['level'=>'danger'|'warning', 'icon'=>…, 'text'=>…, 'href'=>?string]].
 * @param list<array{id:int,name:string}> $clients
 */
function crm_kursant_alerts(array $clients, int $absentInRow = 3): array {
    $out = [];
    $multi = count($clients) > 1;
    foreach ($clients as $cl) {
        $cid = (int)$cl['id']; $who = $multi ? (string)$cl['name'] . ': ' : '';
        try {
            $rows = db_all("SELECT a.attended, a.cancelled FROM k30_ti_attendance a JOIN k30_ti_sessions s ON s.id=a.session_id
                             WHERE a.client_id=? AND s.lesson_date<=date('now','localtime') AND s.status IN ('held','individual_change')
                             ORDER BY s.lesson_date DESC, s.time_from DESC LIMIT 10", [$cid]);
            $n = 0;
            foreach ($rows as $r) { if ((int)$r['cancelled']) continue; if ((int)$r['attended']) break; $n++; }
            if ($n >= $absentInRow) $out[] = ['level' => 'danger', 'icon' => 'person-x', 'text' => $who . 'nieobecny na ostatnich ' . $n . ' zajęciach z rzędu', 'href' => '#cv-tab-ti'];
        } catch (\Throwable $e) {}
        try {
            require_once __DIR__ . '/ti_payments.php';
            $b = ti_client_balance($cid);
            if ((float)$b['debt'] > 0.009) $out[] = ['level' => 'warning', 'icon' => 'cash-coin', 'text' => $who . 'niedopłata ' . number_format((float)$b['debt'], 2, ',', ' ') . ' zł', 'href' => null];
        } catch (\Throwable $e) {}
        try {
            require_once __DIR__ . '/ti_terms.php';
            ti_terms_migrate();
            $p = ti_terms_pending($cid);
            if ($p) $out[] = ['level' => 'warning', 'icon' => 'file-earmark-text', 'text' => $who . 'niezaakceptowane regulaminy: ' . implode(', ', array_map(fn($t) => (string)($t['title'] ?? ''), $p)), 'href' => null];
        } catch (\Throwable $e) {}
    }
    return $out;
}
