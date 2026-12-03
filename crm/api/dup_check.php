<?php
/**
 * crm/api/dup_check.php — czy wpisywany kontakt już jest w CRM.
 *
 * POST (CSRF) albo GET: imie_nazwisko | imie+nazwisko, email, telefon, nip, krs, pesel, exclude
 * Odpowiedź: {ok:true, items:[{id,name,type,email,telefon,organizacja,reasons[],reason_labels[],url,restricted?}]}
 * PESEL przyjmujemy tylko POST-em, żeby nie trafiał do logów serwera z adresem.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_dupes.php';

header('Content-Type: application/json; charset=utf-8');
if (!current_user()) { http_response_code(401); echo json_encode(['ok' => false]); exit; }
crm_require_json('contacts', 'read');

$src = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
if ($_SERVER['REQUEST_METHOD'] === 'POST') csrf_check();

$in = [];
foreach (['imie_nazwisko', 'imie', 'nazwisko', 'email', 'telefon', 'nip', 'krs'] as $k) {
    $in[$k] = mb_substr(trim((string)($src[$k] ?? '')), 0, 200);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') $in['pesel'] = (string)($_POST['pesel'] ?? '');

crm_migrate();
$labels = crm_dupe_rule_labels();
$items  = crm_find_duplicates($in, (int)($src['exclude'] ?? 0));
foreach ($items as &$it) {
    $it['reason_labels'] = array_map(fn($r) => $labels[$r] ?? $r, $it['reasons']);
    $it['url'] = empty($it['restricted']) ? APP_URL . '/crm/contact/view.php?id=' . $it['id'] : null;
}
unset($it);

echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_UNICODE);
