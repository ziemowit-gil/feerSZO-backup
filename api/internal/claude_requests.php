<?php
/**
 * api/internal/claude_requests.php — API dla wniosków o konto @stud i licencję Claude w stud-claude (stud-cloude.feer.org.pl).
 *
 * Nagłówek X-Internal-Key = ustawienie claude_stud_api_key (jak api/internal/claude_licences.php).
 *  GET  ?resource=person&id=N                      → dane osoby (includes/claude_request_link.php crq_person), 404 gdy brak
 *  POST ?resource=lookup   {email, pesel}           → {person} po adresie (@stud albo prywatnym) i PESEL-u; 404 bez ujawniania powodu
 *  POST ?resource=receivable {client_id, amount, title, ref, due_date?}
 *                                                   → należność w portalu płatności (pozycja „Inna opłata” z created_by = stud-claude, bo payable_items ma CHECK typów) na rachunku
 *                                                     wirtualnym uczestnika: {id, nrb, nrb_kind, title, status}
 *  GET  ?resource=receivable&id=N                   → {id, status, amount, paid}
 *  GET  ?resource=relief&client_id=N                → stan „Weryfikacji ulg i uprawnień” (umowy WU) osoby: {state, state_label, contracts[], new_url}
 *                                                     (modules/umowyWeryfikacja/lib/WeryfikacjaStatus.php, tylko pola z białej listy); 404 gdy brak osoby.
 *                                                     Tylko po client_id — bez wyszukiwania po e-mailu z zewnątrz.
 * PESEL nie jest logowany ani zwracany.
 */

require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/claude_request_link.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$out = function (int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
$key = crq_key();
$incoming = (string)($_SERVER['HTTP_X_INTERNAL_KEY'] ?? '');
if (strlen($key) < 32 || $incoming === '' || !hash_equals($key, $incoming)) $out(403, ['error' => 'forbidden']);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$res = (string)($_GET['resource'] ?? '');
$in = $method === 'POST' ? (json_decode((string)file_get_contents('php://input'), true) ?: $_POST) : [];

if ($res === 'person' && $method === 'GET') {
    $p = crq_person((int)($_GET['id'] ?? 0));
    $p ? $out(200, ['person' => $p]) : $out(404, ['error' => 'not_found']);
}

if ($res === 'lookup' && $method === 'POST') {
    // Ograniczenie prób: najwyżej 20 zapytań na 10 minut (wspólnie dla klucza) — PESEL to dana wrażliwa
    try {
        db_exec("CREATE TABLE IF NOT EXISTS claude_request_lookups (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL, hit INTEGER NOT NULL DEFAULT 0)");
        if ((int)(db_one("SELECT COUNT(*) AS n FROM claude_request_lookups WHERE created_at >= datetime('now', '-10 minutes')")['n'] ?? 0) >= 20) $out(429, ['error' => 'too_many']);
    } catch (\Throwable $e) {}
    $cid = crq_lookup((string)($in['email'] ?? ''), (string)($in['pesel'] ?? ''));
    try { db_insert('claude_request_lookups', ['created_at' => date('Y-m-d H:i:s'), 'hit' => $cid ? 1 : 0]); } catch (\Throwable $e) {}
    $p = $cid ? crq_person($cid) : null;
    $p ? $out(200, ['person' => $p]) : $out(404, ['error' => 'not_found']);
}

if ($res === 'receivable') {
    require_once dirname(__DIR__, 2) . '/modules/payment_portal/logic/paymentPortal.php';
    if ($method === 'GET') {
        pp_migrate();
        $it = db_one("SELECT id, status, amount FROM payable_items WHERE id = ? AND created_by = 'stud-claude'", [(int)($_GET['id'] ?? 0)]);
        $it ? $out(200, ['id' => (int)$it['id'], 'status' => $it['status'], 'amount' => (float)$it['amount'], 'paid' => $it['status'] === 'paid']) : $out(404, ['error' => 'not_found']);
    }
    if ($method === 'POST') {
        $cid = (int)($in['client_id'] ?? 0);
        $amount = (float)($in['amount'] ?? 0);
        $title = mb_substr(trim((string)($in['title'] ?? '')), 0, 200);
        $ref = (int)($in['ref'] ?? 0);
        $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['due_date'] ?? '')) ? (string)$in['due_date'] : date('Y-m-d', strtotime('+14 days'));
        $u = pp_user_ensure($cid, 'stud-claude', null);
        if (is_string($u)) $out(422, ['error' => $u]);
        $id = pp_add_item($cid, $title !== '' ? $title : 'Licencja Claude', $amount, 'manual', $ref ?: null, $due, 'stud-claude', null);
        if (is_string($id)) $out(422, ['error' => $id]);
        $acc = pp_payment_account(pp_user($cid));
        $out(201, ['id' => (int)$id, 'status' => 'pending', 'nrb' => $acc ? pp_nrb_format($acc['nrb']) : null, 'nrb_kind' => $acc['kind'] ?? null,
                   'title' => $title !== '' ? $title : 'Licencja Claude', 'due_date' => $due]);
    }
}

if ($res === 'relief' && $method === 'GET') {
    require_once dirname(__DIR__, 2) . '/modules/umowyWeryfikacja/lib/WeryfikacjaStatus.php';
    $cid = (int)($_GET['client_id'] ?? 0);
    if ($cid <= 0 || !db_one("SELECT id FROM k30_clients WHERE id = ?", [$cid])) $out(404, ['error' => 'not_found']);
    try { $out(200, ['relief' => WeryfikacjaStatus::forClient($cid)]); }
    catch (\Throwable $e) { error_log('claude_requests relief: ' . $e->getMessage()); $out(503, ['error' => 'unavailable']); }
}

$out(400, ['error' => 'bad_request']);
