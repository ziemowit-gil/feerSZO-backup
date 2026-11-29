<?php
/**
 * api/internal/claude_licences.php — uczestnicy TI z licencją Claude, dla aplikacji „Zarządzaj subskrypcją Claude”
 * (stud-cloude.feer.org.pl), która pobiera listę raz dziennie i sama przenosi te osoby do siebie (automigracja).
 *
 * Źródła (jak LicenceCrm::candidates / ClaudeBilling::assignment):
 *  - moduł Licencje: aktywne, niewygasłe przypisanie k30_ti_client_licenses licencji, której nazwa albo dostawca
 *    zawiera „claude” / „anthropic” / „antropic”,
 *  - Panel Licencji: abonament claude_subscriptions (product = claude, bez testów) w stanie requested / active / suspended.
 * GET → {"licences":[{client_id, student_no, first_name, last_name, email, phone, is_minor, guardian_email, guardian_name, sources[], login, status, since, expires_at}], "generated":"…"}
 * Osoba niepełnoletnia: guardian_email = e-mail opiekuna (kontakt w sprawach, np. postępowaniach wyjaśniających).
 *
 * Zabezpieczenie: nagłówek X-Internal-Key = ustawienie claude_stud_api_key (co najmniej 32 znaki; nowy klucz:
 * php cli/claudeStudApiKey.php). Puste ustawienie = endpoint wyłączony (403).
 */

require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$key      = org_setting('claude_stud_api_key');
$incoming = (string)($_SERVER['HTTP_X_INTERNAL_KEY'] ?? '');
if (strlen($key) < 32 || $incoming === '' || !hash_equals($key, $incoming)) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

const CLAUDE_LICENCE_MATCH = ['claude', 'anthropic', 'antropic'];

/** @var array<int, array> $people client_id → wpis */
$people = [];
$add = function (int $cid, string $source, array $extra) use (&$people): void {
    $people[$cid] ??= ['client_id' => $cid, 'sources' => [], 'login' => '', 'status' => '', 'since' => null, 'expires_at' => null];
    if (!in_array($source, $people[$cid]['sources'], true)) $people[$cid]['sources'][] = $source;
    foreach ($extra as $k => $v) {
        if ($v === null || $v === '') continue;
        if ($k === 'since' && $people[$cid]['since'] !== null && $people[$cid]['since'] <= $v) continue;
        if ($people[$cid][$k] === null || $people[$cid][$k] === '' || $k === 'since') $people[$cid][$k] = $v;
    }
};

try {
    foreach (db_all("SELECT cl.client_id, cl.login, cl.expires_at, cl.assigned_at, l.name, l.vendor
                       FROM k30_ti_client_licenses cl JOIN k30_ti_licenses l ON l.id = cl.license_id
                      WHERE cl.status = 'active' AND (cl.expires_at IS NULL OR cl.expires_at = '' OR cl.expires_at >= date('now'))") as $r) {
        $hay = mb_strtolower($r['name'] . ' ' . $r['vendor']);
        $hit = false;
        foreach (CLAUDE_LICENCE_MATCH as $m) if (str_contains($hay, $m)) { $hit = true; break; }
        if (!$hit) continue;
        $add((int)$r['client_id'], 'licencja', ['login' => trim((string)$r['login']), 'status' => 'active',
            'since' => $r['assigned_at'] ? substr((string)$r['assigned_at'], 0, 10) : null, 'expires_at' => $r['expires_at'] ?: null]);
    }
} catch (\Throwable $e) { /* brak modułu Licencje */ }

try {
    foreach (db_all("SELECT client_id, status, activated_on FROM claude_subscriptions
                      WHERE product = 'claude' AND is_test = 0 AND status IN ('requested','active','suspended')") as $r) {
        $add((int)$r['client_id'], 'abonament', ['status' => (string)$r['status'], 'since' => $r['activated_on'] ?: null]);
    }
} catch (\Throwable $e) { /* brak tabel płatnych licencji */ }

$out = [];
foreach ($people as $cid => $p) {
    $c = db_one("SELECT id, name, email, phone FROM k30_clients WHERE id = ?", [$cid]);
    if (!$c) continue;
    $no = '';
    $minor = false; $gEmail = ''; $gName = '';
    try {
        $sa = db_one("SELECT student_no, COALESCE(is_minor,0) AS is_minor, guardian_email, guardian_name FROM k30_ti_student_accounts WHERE client_id = ? ORDER BY (COALESCE(student_no,'') = ''), id LIMIT 1", [$cid]);
        if ($sa) {
            $no = (string)$sa['student_no'];
            $minor = (int)$sa['is_minor'] === 1;
            $gEmail = strtolower(trim((string)$sa['guardian_email']));
            $gName = trim((string)$sa['guardian_name']);
        }
    } catch (\Throwable $e) {}
    $name = preg_split('/\s+/u', trim((string)$c['name'])) ?: [];
    $last = count($name) > 1 ? (string)array_pop($name) : '';
    $email = strtolower(trim((string)$c['email']));
    $out[] = [
        'client_id'  => $cid,
        'student_no' => $no,
        'first_name' => trim(implode(' ', $name)),
        'last_name'  => $last,
        'email'      => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
        'phone'      => trim((string)$c['phone']),
        'is_minor'   => $minor,
        'guardian_email' => filter_var($gEmail, FILTER_VALIDATE_EMAIL) ? $gEmail : '',
        'guardian_name'  => $gName,
        'sources'    => $p['sources'],
        'login'      => $p['login'],
        'status'     => $p['status'],
        'since'      => $p['since'],
        'expires_at' => $p['expires_at'],
    ];
}
usort($out, fn($a, $b) => [$a['last_name'], $a['first_name']] <=> [$b['last_name'], $b['first_name']]);

echo json_encode(['licences' => $out, 'count' => count($out), 'generated' => date('c')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
