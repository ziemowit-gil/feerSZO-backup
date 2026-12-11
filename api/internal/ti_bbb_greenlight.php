<?php
/**
 * api/internal/ti_bbb_greenlight.php — serwer BBB pyta, które konta czekające na zatwierdzenie w Greenlight należą
 * do prowadzących TI (modules/ti_bbb/lib/TiBbbInstructors.php). Wywołuje go skrypt docker/bbb/greenlight-autoapprove.sh.
 *
 * POST JSON {"emails": ["…", …]}, nagłówek X-Internal-Key (ustawienie ti_bbb_gl_key). Odpowiedź: {"ok":true,"allowed":[…]}.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/modules/ti_bbb/lib/TiBbbInstructors.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$out = function (int $code, array $body) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; };
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') $out(405, ['ok' => false, 'error' => 'method']);
if (!TiBbbInstructors::checkKey((string)($_SERVER['HTTP_X_INTERNAL_KEY'] ?? ''))) $out(403, ['ok' => false, 'error' => 'key']);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 200000), true);
$emails = is_array($in['emails'] ?? null) ? array_slice(array_filter($in['emails'], 'is_string'), 0, 500) : [];
$out(200, ['ok' => true, 'allowed' => TiBbbInstructors::allowed($emails)]);
