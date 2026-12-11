<?php
/**
 * Odsłonięcie zamaskowanej wartości (PESEL, dane z art. 9) — POST t=<token>, _csrf. Odpowiedź JSON.
 * Każde odsłonięcie trafia do niezmiennego dziennika rodo_audit.sqlite (AuditLogger), także odmowa.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once __DIR__ . '/lib/rodoReveal.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = function (int $code, array $j) { http_response_code($code); echo json_encode($j, JSON_UNESCAPED_UNICODE); exit; };

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(405, ['ok' => false, 'error' => 'tylko POST']);
if (!current_user()) $out(401, ['ok' => false, 'error' => 'sesja wygasła — zaloguj się ponownie']);
if (($_POST['_csrf'] ?? '') === '' || !hash_equals((string)($_SESSION['csrf'] ?? ''), (string)$_POST['_csrf'])) $out(403, ['ok' => false, 'error' => 'odśwież stronę']);

$t = rodo_reveal_check((string)($_POST['t'] ?? ''));
if (!$t) { AuditLogger::log('reveal_denied', '', null, '', null, ['powod' => 'token']); $out(403, ['ok' => false, 'error' => 'link wygasł — odśwież stronę']); }

try {
    $row = db_one("SELECT \"{$t['col']}\" AS v FROM \"{$t['table']}\" WHERE id = ?", [$t['id']]);
} catch (\Throwable $e) { $row = null; }
if (!$row) $out(404, ['ok' => false, 'error' => 'nie znaleziono']);

try { AuditLogger::log('reveal', $t['table'], $t['id'], $t['col'], $t['person'], [], true); }
catch (\Throwable $e) { $out(500, ['ok' => false, 'error' => 'nie można zapisać dziennika — wartość nie zostanie pokazana']); }
$out(200, ['ok' => true, 'value' => (string)$row['v']]);
