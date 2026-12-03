<?php
/**
 * crm/api/list_layout.php — zapis układu listy kontaktów bieżącego użytkownika.
 * POST: _csrf, cols[] (ukryte kolumny), hide[] (ukryte elementy) → JSON {ok, css}
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_list_layout.php';

header('Content-Type: application/json; charset=utf-8');
if (!current_user()) { http_response_code(401); echo json_encode(['ok' => false]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok' => false]); exit; }
csrf_check();

$cols = array_map('strval', (array)($_POST['cols'] ?? []));
$hide = array_map('strval', (array)($_POST['hide'] ?? []));
crm_list_layout_save($cols, $hide);
echo json_encode(['ok' => true, 'css' => crm_list_layout_css(['cols' => $cols, 'hide' => $hide])], JSON_UNESCAPED_UNICODE);
