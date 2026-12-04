<?php
/**
 * crm/api/portal.php — akcje pracownika na karcie kontaktu: zaproszenie do Portalu beneficjenta (e-mail z linkiem na 7 dni)
 * i podgląd portalu oczami beneficjenta (token 2 min, tylko do odczytu), aktywacja i wyłączenie portalu dla osoby.
 * POST: _csrf, id, op=activate (invite=1 → od razu zaproszenie)|deactivate|invite|preview|act (reason).
 * act: pracownik wchodzi do portalu i działa w imieniu beneficjenta (zmiany włączone, w dzienniku portalu z jego nazwiskiem,
 * notatka na karcie i audit_log). Panel kursanta jest wtedy niedostępny.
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
// Zbiorczo: uczestnicy działania (strategy_actions → „Uczestnicy z CRM”) albo członkowie grupy CRM (crm/group/view.php)
if (in_array($_POST['op'] ?? '', ['activate_action', 'activate_group'], true)) {
    crm_portal_migrate();
    $aid = (int)($_POST['action_id'] ?? 0);
    $back = (string)($_POST['back'] ?? '');
    if (!preg_match('#^/[^/]#', $back)) $back = APP_URL . '/crm/index.php';
    if (!(is_admin() || crm_can('contacts', 'write'))) { http_response_code(403); exit('Brak uprawnień.'); }
    $uid = (int)(current_user()['id'] ?? 0);
    if (!crm_portal_enabled()) {
        if (!(is_admin() || crm_can('settings', 'write'))) { flash_set('danger', 'Portal beneficjenta jest wyłączony w ustawieniach CRM. Poproś administratora o włączenie.'); header('Location: ' . $back); exit; }
        crm_setting_save('crm_portal_enabled', '1');
    }
    $isGroup = $_POST['op'] === 'activate_group';
    $rows = db_all($isGroup
        ? "SELECT DISTINCT c.* FROM crm_group_members l JOIN crm_contacts c ON c.id=l.contact_id
           WHERE l.group_id=? AND c.crm_active=1 AND c.anonymized_at IS NULL AND NOT " . crm_portal_active_sql('c') . ""
        : "SELECT DISTINCT c.* FROM crm_action_links l JOIN crm_contacts c ON c.id=l.contact_id
           WHERE l.action_id=? AND c.crm_active=1 AND c.anonymized_at IS NULL AND NOT " . crm_portal_active_sql('c') . "",
        [$isGroup ? (int)($_POST['group_id'] ?? 0) : $aid]);
    $sent = 0; $noMail = 0;
    foreach ($rows as $c) {
        crm_portal_set_active((int)$c['id'], true);
        $ok = filter_var(trim((string)$c['email']), FILTER_VALIDATE_EMAIL) && crm_portal_send_link($c, 'invite', $uid);
        $ok ? $sent++ : $noMail++;
        db_insert('crm_notes', ['contact_id' => (int)$c['id'], 'body' => 'Aktywowano portal beneficjenta (' . ($isGroup ? 'grupa' : 'uczestnik działania') . ')' . ($ok ? ' i wysłano zaproszenie.' : '.'), 'created_by' => $uid, 'created_at' => date('Y-m-d H:i:s')]);
    }
    flash_set('success', $rows ? 'Portal aktywny dla ' . count($rows) . ' os. Zaproszenia: ' . $sent . ($noMail ? ', bez adresu e-mail: ' . $noMail . ' (wejdą tylko loginem panelu kursanta, jeśli go mają)' : '') . '.'
        : ($isGroup ? 'Wszyscy w grupie' : 'Wszyscy uczestnicy') . ' mają już aktywny portal.');
    header('Location: ' . $back); exit;
}
$op = (string)($_POST['op'] ?? '');
$back = APP_URL . '/crm/contact/view.php?id=' . $id;
$c = db_one("SELECT * FROM crm_contacts WHERE id=?", [$id]);
if (!$c || !(is_admin() || crm_can('contacts', $op === 'invite' ? 'write' : 'read'))) { http_response_code(403); exit('Brak uprawnień.'); }
$uid = (int)(current_user()['id'] ?? 0);
crm_portal_migrate();
$note = fn(string $b) => db_insert('crm_notes', ['contact_id' => $id, 'body' => $b, 'created_by' => $uid, 'created_at' => date('Y-m-d H:i:s')]);
if ($op === 'activate' || $op === 'deactivate') {
    if (!(is_admin() || crm_can('contacts', 'write'))) { http_response_code(403); exit('Brak uprawnień.'); }
    if ($op === 'deactivate') {
        crm_portal_set_active($id, false);
        $note('Wyłączono portal beneficjenta.');
        flash_set('success', 'Portal beneficjenta wyłączony dla tej osoby.');
        header('Location: ' . $back); exit;
    }
    $msg = [];
    if (!crm_portal_enabled()) {
        if (!(is_admin() || crm_can('settings', 'write'))) { flash_set('danger', 'Portal beneficjenta jest wyłączony w ustawieniach CRM. Poproś administratora o włączenie.'); header('Location: ' . $back); exit; }
        crm_setting_save('crm_portal_enabled', '1');
        $msg[] = 'Portal beneficjenta został włączony w ustawieniach (wejść mogą tylko osoby z aktywowanym portalem).';
    }
    crm_portal_set_active($id, true);
    $mail = trim((string)$c['email']);
    if (!empty($_POST['invite']) && filter_var($mail, FILTER_VALIDATE_EMAIL) && crm_portal_send_link($c, 'invite', $uid)) {
        $note('Aktywowano portal beneficjenta i wysłano zaproszenie na ' . $mail . '.');
        array_unshift($msg, 'Portal aktywny. Zaproszenie poszło na ' . $mail . '.');
    } else {
        $note('Aktywowano portal beneficjenta.');
        array_unshift($msg, 'Portal aktywny.' . (filter_var($mail, FILTER_VALIDATE_EMAIL) ? '' : ' Kontakt nie ma adresu e-mail: dopisz go, żeby mógł się logować kodem (albo wejdzie loginem panelu kursanta, jeśli go ma).'));
    }
    flash_set('success', implode(' ', $msg));
    header('Location: ' . $back); exit;
}
if (!crm_portal_enabled()) { flash_set('danger', 'Portal beneficjenta jest wyłączony (CRM → Ustawienia → Portal beneficjenta).'); header('Location: ' . $back); exit; }
if ($op === 'invite') {
    if (!filter_var(trim((string)$c['email']), FILTER_VALIDATE_EMAIL)) { flash_set('danger', 'Kontakt nie ma poprawnego adresu e-mail.'); header('Location: ' . $back); exit; }
    $ok = crm_portal_send_link($c, 'invite', $uid);
    if (!crm_portal_is_active($id)) crm_portal_set_active($id, true);
    if ($ok) $note('Wysłano zaproszenie do portalu beneficjenta na ' . $c['email'] . '.');
    flash_set($ok ? 'success' : 'danger', $ok ? 'Wysłano zaproszenie do portalu na ' . $c['email'] . '.' : 'Nie udało się wysłać zaproszenia.');
    header('Location: ' . $back); exit;
}
if ($op === 'act') {
    if (!(is_admin() || crm_can('contacts', 'write'))) { http_response_code(403); exit('Brak uprawnień.'); }
    $reason = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($_POST['reason'] ?? ''))), 0, 200);
    if (mb_strlen($reason) < 3) { flash_set('danger', 'Wpisz powód działania w imieniu beneficjenta (np. „rozmowa telefoniczna, prośba o zmianę zgód”).'); header('Location: ' . $back); exit; }
    $t = crm_portal_token_create($id, 'act', $uid, null, $reason);
    $note('Wejście do portalu beneficjenta w imieniu tej osoby. Powód: ' . $reason . '.');
    if (!function_exists('audit_log')) @include_once dirname(dirname(__DIR__)) . '/modules/audit_logs/logic/audit_logs.php';
    try { if (function_exists('audit_log')) audit_log('crm_portal_act', ['contact_id' => $id, 'reason' => $reason], $uid ?: null); } catch (\Throwable $e) {}
    header('Location: ' . crm_portal_url('wejdz.php?t=' . $t['token'])); exit;
}
if ($op === 'preview') {
    $t = crm_portal_token_create($id, 'preview', $uid);
    header('Location: ' . crm_portal_url('wejdz.php?t=' . $t['token'])); exit;
}
http_response_code(400);
