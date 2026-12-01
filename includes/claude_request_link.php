<?php
/**
 * includes/claude_request_link.php — wnioski o konto @stud i licencję Claude w aplikacji stud-claude (stud-cloude.feer.org.pl).
 *
 * 1. Podpisany link z Panelu Licencji (Claude → „Złóż wniosek”): /wniosek/?ti=<base64url(JSON)>.<HMAC-SHA256>, ważny 10 minut.
 *    W JSON: ti_student_id (k30_clients.id), szo_person_id (to samo id, osoba w SZO), imię, nazwisko, prywatny e-mail,
 *    adres @stud (Poczta kursanta), nr kursanta, niepełnoletność + e-mail opiekuna, aktywne kursy (id, nazwa, koniec), active.
 *    Klucz HMAC wyprowadzony z claude_stud_api_key (ten sam klucz zna stud-claude jako SZO_API_KEY).
 * 2. API api/internal/claude_requests.php (X-Internal-Key): osoba po id, wyszukanie po e-mailu + PESEL (ścieżka z kodem OTP
 *    w stud-claude), należność za licencję w portalu płatności (rachunek wirtualny NRB uczestnika) i jej stan,
 *    stan „Weryfikacji ulg i uprawnień” (umowy WU, resource=relief). Ulg nie ma w payloadzie linku (ważny 10 minut).
 */

require_once __DIR__ . '/karty30.php';

const CRQ_LINK_TTL = 600;
const CRQ_INACTIVE_CLIENT = ['archived', 'inactive', 'resigned', 'rezygnacja', 'closed', 'deleted', 'zakonczony'];

function crq_key(): string {
    return (string)org_setting('claude_stud_api_key');
}

function crq_b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** Podpis linku: HMAC-SHA256 z kluczem wyprowadzonym z claude_stud_api_key (osobny cel niż nagłówek API). */
function crq_sign(array $payload): ?string {
    $key = crq_key();
    if (strlen($key) < 32) return null;
    $body = crq_b64u(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $body . '.' . crq_b64u(hash_hmac('sha256', $body, 'ti-link|' . $key, true));
}

/** Dane osoby do wniosku; null = brak uczestnika. */
function crq_person(int $cid): ?array {
    $c = db_one("SELECT id, name, email, phone, status FROM k30_clients WHERE id = ?", [$cid]);
    if (!$c) return null;
    $parts = preg_split('/\s+/u', trim((string)$c['name'])) ?: [];
    $last = count($parts) > 1 ? (string)array_pop($parts) : '';
    $email = strtolower(trim((string)$c['email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || str_ends_with($email, '@stud.feer.org.pl')) $email = '';
    $stud = '';
    try { $stud = strtolower(trim((string)(db_one("SELECT login FROM stud_mail_accounts WHERE client_id = ?", [$cid])['login'] ?? ''))); } catch (\Throwable $e) {}
    $no = ''; $minor = false; $guardian = '';
    try {
        $sa = db_one("SELECT student_no, COALESCE(is_minor,0) AS is_minor, guardian_email FROM k30_ti_student_accounts WHERE client_id = ? ORDER BY (COALESCE(student_no,'') = ''), id LIMIT 1", [$cid]);
        if ($sa) { $no = (string)$sa['student_no']; $minor = (int)$sa['is_minor'] === 1; $guardian = strtolower(trim((string)$sa['guardian_email'])); }
    } catch (\Throwable $e) {}
    $courses = [];
    foreach (db_all("SELECT c.id, COALESCE(NULLIF(c.display_name,''), c.name) AS name, e.end_date
                       FROM k30_ti_enrollments e JOIN k30_ti_courses c ON c.id = e.course_id
                      WHERE e.client_id = ? AND e.status = 'active' AND c.status = 'active' AND COALESCE(c.is_active,1) = 1 AND c.closed_at IS NULL
                        AND (e.end_date IS NULL OR e.end_date = '' OR e.end_date >= date('now'))
                      ORDER BY e.end_date IS NULL, e.end_date DESC, c.id", [$cid]) as $r) {
        $courses[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'end_date' => $r['end_date'] ?: null];
    }
    return [
        'ti_student_id' => $cid, 'szo_person_id' => $cid, 'student_no' => $no,
        'first_name' => trim(implode(' ', $parts)), 'last_name' => $last,
        'private_email' => $email, 'stud_email' => filter_var($stud, FILTER_VALIDATE_EMAIL) ? $stud : '', 'phone' => trim((string)$c['phone']),
        'is_minor' => $minor, 'guardian_email' => filter_var($guardian, FILTER_VALIDATE_EMAIL) ? $guardian : '',
        'courses' => $courses, 'active' => !in_array(strtolower((string)$c['status']), CRQ_INACTIVE_CLIENT, true) && $courses !== [],
    ];
}

/** Podpisany link do formularza wniosku w stud-claude (10 minut). */
function crq_link(int $cid, string $base): ?string {
    $p = crq_person($cid);
    if (!$p) return null;
    $tok = crq_sign($p + ['exp' => time() + CRQ_LINK_TTL, 'iat' => time()]);
    return $tok ? rtrim($base, '/') . '/wniosek/?ti=' . $tok : null;
}

/** Uczestnik po adresie (@stud albo prywatnym) i PESEL-u; null = brak dokładnie jednego trafienia. */
function crq_lookup(string $email, string $pesel): ?int {
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
    [$w, $wp] = fcMatchPesel('k30_clients', 'pesel', $pesel, 'c');
    $ids = [];
    foreach (db_all("SELECT c.id FROM k30_clients c WHERE LOWER(TRIM(c.email)) = ? AND {$w}", array_merge([$email], $wp)) as $r) $ids[(int)$r['id']] = true;
    try {
        foreach (db_all("SELECT c.id FROM k30_clients c JOIN stud_mail_accounts s ON s.client_id = c.id WHERE LOWER(TRIM(s.login)) = ? AND {$w}", array_merge([$email], $wp)) as $r) $ids[(int)$r['id']] = true;
    } catch (\Throwable $e) {}
    return count($ids) === 1 ? (int)array_key_first($ids) : null;
}
