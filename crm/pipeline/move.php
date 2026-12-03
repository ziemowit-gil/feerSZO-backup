<?php
/**
 * crm/pipeline/move.php — przeniesienie szansy na inny etap (przeciąganie na tablicy).
 * POST: _csrf, id, stage, position (opcjonalnie) → JSON
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_pipeline.php';

header('Content-Type: application/json; charset=utf-8');
if (!current_user()) { http_response_code(401); echo json_encode(['ok' => false]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok' => false]); exit; }
crm_require_json('offers', 'write');
csrf_check();

$id = (int)($_POST['id'] ?? 0);
$o  = crm_opportunity_get($id);
if (!$o || ($o['contact_id'] && !crm_can_access_contact((int)$o['contact_id']))) {
    http_response_code(404); echo json_encode(['ok' => false, 'error' => 'Nie ma takiej szansy.']); exit;
}
$pos = isset($_POST['position']) && $_POST['position'] !== '' ? (int)$_POST['position'] : null;
$ok  = crm_opportunity_move($id, (string)($_POST['stage'] ?? ''), $pos);
$o   = crm_opportunity_get($id);
echo json_encode(['ok' => $ok, 'probability' => (int)($o['probability'] ?? 0), 'stage' => $o['stage'] ?? null], JSON_UNESCAPED_UNICODE);
