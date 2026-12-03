<?php
/**
 * crm/api/cv_panels.php — zapis zwiniętych i ukrytych paneli karty kontaktu (assets/js/crm-panels.js).
 * POST: _csrf, state = {"c":{klucz:1}, "h":{klucz:1}} → JSON {ok}
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_sender.php';

header('Content-Type: application/json; charset=utf-8');
if (!current_user()) { http_response_code(401); echo '{"ok":false}'; exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo '{"ok":false}'; exit; }
csrf_check();

$in  = json_decode((string)($_POST['state'] ?? ''), true);
$out = ['c' => [], 'h' => []];
foreach (['c', 'h'] as $k) {
    foreach ((array)($in[$k] ?? []) as $key => $v) {
        $key = (string)$key;
        if ($v && preg_match('/^[a-z0-9_-]{1,30}:[a-z0-9-]{1,60}$/', $key) && count($out[$k]) < 200) $out[$k][$key] = 1;
    }
}
user_pref_set('cv_panels', json_encode($out));
echo '{"ok":true}';
