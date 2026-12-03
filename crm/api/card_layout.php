<?php
/**
 * crm/api/card_layout.php — zapis układu karty kontaktu dla całej organizacji (assets/js/crm-card-layout.js).
 * POST: _csrf, variant (person|org), layout (JSON) albo reset=1 → JSON {ok}
 * Uprawnienie: administrator albo CRM → Ustawienia (zapis).
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_card_layout.php';

header('Content-Type: application/json; charset=utf-8');
if (!current_user()) { http_response_code(401); echo '{"ok":false,"error":"Brak sesji"}'; exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo '{"ok":false}'; exit; }
csrf_check();
if (!crm_card_layout_can_edit()) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Brak uprawnień do zmiany układu karty.'], JSON_UNESCAPED_UNICODE); exit; }

$variant = (string)($_POST['variant'] ?? '');
if (!isset(CRM_CARD_VARIANTS[$variant])) { http_response_code(400); echo '{"ok":false,"error":"Nieznany wariant"}'; exit; }

if (!empty($_POST['reset'])) {
    crm_card_layout_save($variant, null);
} else {
    $in = json_decode((string)($_POST['layout'] ?? ''), true);
    if (!is_array($in)) { http_response_code(400); echo '{"ok":false,"error":"Błędny układ"}'; exit; }
    crm_card_layout_save($variant, $in);
}
echo json_encode(['ok' => true]);
