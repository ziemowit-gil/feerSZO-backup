<?php
/**
 * crm/api/portal.php — akcje pracownika na karcie kontaktu: zaproszenie do Portalu beneficjenta (e-mail z linkiem na 7 dni)
 * i podgląd portalu oczami beneficjenta (token 2 min, tylko do odczytu). POST: _csrf, id, op=invite|preview.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_portal.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
csrf_check();
$id = (int)($_POST['id'] ?? 0);
$op = (string)($_POST['op'] ?? '');
$back = APP_URL . '/crm/contact/view.php?id=' . $id;
if (!crm_portal_enabled()) { flash_set('danger', 'Portal beneficjenta jest wyłączony (CRM → Ustawienia → Portal beneficjenta).'); header('Location: ' . $back); exit; }
$c = db_one("SELECT * FROM crm_contacts WHERE id=?", [$id]);
if (!$c || !(is_admin() || crm_can('contacts', $op === 'invite' ? 'write' : 'read'))) { http_response_code(403); exit('Brak uprawnień.'); }
$uid = (int)(current_user()['id'] ?? 0);
if ($op === 'invite') {
    if (!filter_var(trim((string)$c['email']), FILTER_VALIDATE_EMAIL)) { flash_set('danger', 'Kontakt nie ma poprawnego adresu e-mail.'); header('Location: ' . $back); exit; }
    $ok = crm_portal_send_link($c, 'invite', $uid);
    if ($ok) db_insert('crm_notes', ['contact_id' => $id, 'body' => 'Wysłano zaproszenie do portalu beneficjenta na ' . $c['email'] . '.', 'created_by' => $uid, 'created_at' => date('Y-m-d H:i:s')]);
    flash_set($ok ? 'success' : 'danger', $ok ? 'Wysłano zaproszenie do portalu na ' . $c['email'] . '.' : 'Nie udało się wysłać zaproszenia.');
    header('Location: ' . $back); exit;
}
if ($op === 'preview') {
    $t = crm_portal_token_create($id, 'preview', $uid);
    header('Location: ' . crm_portal_url('wejdz.php?t=' . $t['token'])); exit;
}
http_response_code(400);
