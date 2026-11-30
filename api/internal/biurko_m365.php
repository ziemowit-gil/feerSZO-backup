<?php
/**
 * api/internal/biurko_m365.php — konto Microsoft 365 (Office) osoby zalogowanej na biurko.feer.org.pl: stan konta i ustawienie
 * (aktywacja / reset) hasła. Logika i zabezpieczenia: modules/nowe_haslo/lib/NoweHasloBiurko.php.
 *
 * POST action=status|change [mode=own|random, password, password2]
 * Nagłówki: X-Internal-Key (ustawienie biurko_m365_key), Authorization: Bearer <token dostępu Logto osoby>.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/modules/nowe_haslo/lib/NoweHasloBiurko.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method']);
    exit;
}
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$bearer = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : '';
[$code, $out] = NoweHasloBiurko::handle((string)($_SERVER['HTTP_X_INTERNAL_KEY'] ?? ''), $bearer, (string)($_POST['action'] ?? ''), $_POST);
http_response_code($code);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
