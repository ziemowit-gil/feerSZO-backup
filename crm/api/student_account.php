<?php
/**
 * crm/api/student_account.php — kursanci i konta panelu kursanta prosto z karty kontaktu CRM (zakładka 360°).
 *
 * Część czynności z Ewidencji Uczestników (karty30/ti/dydaktyk/konta.php) bez przechodzenia do TI.
 * Wszystkie operacje dotyczą kontaktu `contact_id` i tylko kursantów powiązanych z nim
 * (crm_beneficiary_links / PESEL — crm_contact_beneficiaries), poza wyszukiwaniem i powiązaniem.
 *
 * POST (_csrf, contact_id, op):
 *   search {q}                → kartoteki k30_clients z loginami (do powiązania)
 *   link {client_id}          → powiąż kursanta z kontaktem (potwierdzone)
 *   unlink {client_id}        → odłącz (odrzucone — także powiązanie po PESEL-u)
 *   create {client_id}        → załóż konto panelu (login imie.nazwisko, hasło jednorazowe)
 *   reset_pass {account_id, sms}   → nowe hasło (pokazane raz; opcjonalnie SMS)
 *   reset_first_login {account_id} → następne logowanie kodem SMS
 *   toggle {account_id}       → włącz / wyłącz konto
 *   set_simple {account_id, mode}  → tryb panelu (pełny / uproszczony)
 *   impersonate {account_id}  → jednorazowy adres „zaloguj jako kursant”
 * Uprawnienia: dostęp do kartotek beneficjentów i zapis w module Karty 30 (albo administrator).
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/config.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/crm.php';
require_once $root . '/includes/crm_beneficiary.php';
require_once $root . '/includes/karty30.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function sa_out(array $d, int $code = 200): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

$me = current_user();
if (!$me) sa_out(['ok' => false, 'error' => 'Zaloguj się.'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') sa_out(['ok' => false, 'error' => 'Użyj POST.'], 405);
csrf_check();
$can_manage = is_admin() || (function_exists('can_write') && can_write('karty30'));
if (!crm_beneficiary_can_view() || !$can_manage) sa_out(['ok' => false, 'error' => 'Brak uprawnień do kont kursantów (moduł Karty 30 — zapis).'], 403);

$uid  = (int)$me['id'];
$name = (string)($me['name'] ?? $me['email'] ?? 'CRM');
$op   = (string)($_POST['op'] ?? '');
$cid  = (int)($_POST['contact_id'] ?? 0);
$contact = $cid ? crm_one("SELECT * FROM crm_contacts WHERE id=?", [$cid]) : null;
if (!$contact || !crm_can_access_contact($cid)) sa_out(['ok' => false, 'error' => 'Nie znaleziono kontaktu.'], 404);
karty30_migrate();

/** Kursanci powiązani z kontaktem (id k30_clients). */
$linked = fn(): array => array_map(fn($b) => (int)$b['id'], crm_contact_beneficiaries($contact)['linked'] ?? []);
$log = function (int $aid, string $action, string $detail) use ($uid, $name): void {
    if (!function_exists('ti_account_log')) @include_once dirname(__DIR__, 2) . '/includes/ti_messages.php';
    try { if (function_exists('ti_account_log')) ti_account_log($aid, $action, $detail . ' (z CRM)', $uid, $name); } catch (\Throwable $e) {}
};
/** Konto należące do kursanta powiązanego z kontaktem. */
$account = function () use ($linked): array {
    $aid = (int)($_POST['account_id'] ?? 0);
    $a = $aid ? db_one("SELECT * FROM k30_ti_student_accounts WHERE id=?", [$aid]) : null;
    if (!$a || !in_array((int)$a['client_id'], $linked(), true)) sa_out(['ok' => false, 'error' => 'To konto nie należy do kursanta powiązanego z tym kontaktem.'], 403);
    return $a;
};
$genPass = function (): string {
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $p = '';
    for ($i = 0; $i < 8; $i++) $p .= $chars[random_int(0, strlen($chars) - 1)];
    return $p;
};
$sendSms = function (string $phone, string $login, string $pass): string {
    require_once dirname(__DIR__, 2) . '/includes/sms.php';
    $phone = trim($phone);
    if ($phone === '') return 'Brak numeru telefonu — przekaż hasło ręcznie.';
    if (!sms_channel_ready()) return 'SMS wyłączony — przekaż hasło ręcznie.';
    $org = defined('ORG_NAME') ? ORG_NAME : 'Panel';
    try { sms_send($phone, "{$org} - panel kursanta. Login: {$login}, haslo: {$pass}", 'access_data'); return 'Hasło wysłano SMS-em.'; }
    catch (\Throwable $e) { return 'Błąd wysyłki SMS: ' . $e->getMessage(); }
};

switch ($op) {
    case 'search':
        $q = trim((string)($_POST['q'] ?? ''));
        if (mb_strlen($q) < 2) sa_out(['ok' => true, 'items' => []]);
        $like = '%' . $q . '%';
        $rows = db_all("SELECT c.id, c.name, c.email, c.phone, c.status,
                               (SELECT GROUP_CONCAT(a.login, ', ') FROM k30_ti_student_accounts a WHERE a.client_id=c.id) AS logins
                          FROM k30_clients c
                         WHERE c.name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?
                            OR c.id IN (SELECT client_id FROM k30_ti_student_accounts WHERE login LIKE ? OR login_alias LIKE ? OR student_no LIKE ?)
                         ORDER BY c.name LIMIT 15", [$like, $like, $like, $like, $like, $like]);
        $have = $linked();
        sa_out(['ok' => true, 'items' => array_map(fn($r) => [
            'id' => (int)$r['id'], 'name' => (string)$r['name'], 'email' => (string)($r['email'] ?? ''),
            'logins' => (string)($r['logins'] ?? ''), 'linked' => in_array((int)$r['id'], $have, true),
        ], $rows)]);

    case 'link':
    case 'unlink':
        $client = (int)($_POST['client_id'] ?? 0);
        if (!$client || !db_one("SELECT id FROM k30_clients WHERE id=?", [$client])) sa_out(['ok' => false, 'error' => 'Nie ma takiej kartoteki kursanta.'], 404);
        crm_beneficiary_decide($cid, $client, $op === 'link' ? 'confirmed' : 'rejected', $uid);
        sa_out(['ok' => true, 'message' => $op === 'link' ? 'Kursant powiązany z kontaktem.' : 'Kursant odłączony od kontaktu.']);

    case 'create':
        $client = (int)($_POST['client_id'] ?? 0);
        if (!in_array($client, $linked(), true)) sa_out(['ok' => false, 'error' => 'Najpierw powiąż kursanta z kontaktem.'], 403);
        $c = db_one("SELECT * FROM k30_clients WHERE id=?", [$client]);
        if (db_one("SELECT id FROM k30_ti_student_accounts WHERE client_id=?", [$client])) sa_out(['ok' => false, 'error' => 'Ten kursant ma już konto w panelu.']);
        require_once dirname(__DIR__, 2) . '/modules/ti_login/logic/TiLoginFormat.php';
        $login = TiLoginFormat::nameLogin((string)$c['name']);
        $pass  = $genPass();
        do { $no = ''; for ($i = 0; $i < 12; $i++) $no .= random_int(0, 9); } while (db_one("SELECT id FROM k30_ti_student_accounts WHERE student_no=?", [$no]));
        $aid = db_insert('k30_ti_student_accounts', [
            'client_id' => $client, 'login' => $login, 'password_hash' => password_hash($pass, PASSWORD_BCRYPT),
            'student_no' => $no, 'is_active' => 1, 'must_change_password' => 1,
            'created_by' => $uid, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        try {
            require_once dirname(__DIR__, 2) . '/modules/payment_portal/logic/paymentPortal.php';
            pp_ti_sync_nrb($client, 'konta TI (CRM)', null);
        } catch (\Throwable $e) {}
        $log((int)$aid, 'created', 'Konto założone');
        $sms = !empty($_POST['sms']) ? $sendSms((string)($c['phone'] ?? ''), $login, $pass) : '';
        sa_out(['ok' => true, 'login' => $login, 'password' => $pass, 'message' => trim('Konto założone. ' . $sms)]);

    case 'reset_pass':
        $a = $account();
        $pass = $genPass();
        db()->prepare("UPDATE k30_ti_student_accounts SET password_hash=?, must_change_password=1, updated_at=datetime('now') WHERE id=?")
           ->execute([password_hash($pass, PASSWORD_BCRYPT), (int)$a['id']]);
        $log((int)$a['id'], 'reset_pass', 'Nowe hasło');
        $c = db_one("SELECT phone FROM k30_clients WHERE id=?", [(int)$a['client_id']]);
        $sms = !empty($_POST['sms']) ? $sendSms((string)($c['phone'] ?? ''), (string)$a['login'], $pass) : '';
        sa_out(['ok' => true, 'login' => (string)$a['login'], 'password' => $pass, 'message' => trim('Hasło zmienione — kursant ustawi własne przy logowaniu. ' . $sms)]);

    case 'reset_first_login':
        $a = $account();
        db()->prepare("UPDATE k30_ti_student_accounts SET last_login=NULL, must_change_password=1, updated_at=datetime('now') WHERE id=?")->execute([(int)$a['id']]);
        $log((int)$a['id'], 'reset_first_login', 'Powrót do 1. logowania');
        sa_out(['ok' => true, 'message' => 'Następne logowanie kursanta pójdzie kodem SMS (jak przy nowym koncie).']);

    case 'toggle':
        $a = $account();
        $v = (int)$a['is_active'] ? 0 : 1;
        db()->prepare("UPDATE k30_ti_student_accounts SET is_active=?, updated_at=datetime('now') WHERE id=?")->execute([$v, (int)$a['id']]);
        $log((int)$a['id'], $v ? 'enabled' : 'disabled', $v ? 'Konto włączone' : 'Konto wyłączone');
        sa_out(['ok' => true, 'message' => $v ? 'Konto włączone.' : 'Konto wyłączone — kursant nie zaloguje się do panelu.']);

    case 'set_simple':
        $a = $account();
        $mode = (int)($_POST['mode'] ?? 0);
        if ($mode < 0 || $mode > 4) sa_out(['ok' => false, 'error' => 'Nieznany tryb.']);
        db()->prepare("UPDATE k30_ti_student_accounts SET simple_mode=?, updated_at=datetime('now') WHERE id=?")->execute([$mode, (int)$a['id']]);
        $log((int)$a['id'], 'simple_mode', 'Tryb panelu: ' . (CRM_STUDENT_MODES[$mode] ?? $mode));
        sa_out(['ok' => true, 'message' => 'Tryb panelu: ' . (CRM_STUDENT_MODES[$mode] ?? $mode) . '.']);

    case 'impersonate':
        $a = $account();
        if (empty($a['is_active'])) sa_out(['ok' => false, 'error' => 'Konto jest wyłączone — najpierw je włącz.']);
        require_once dirname(__DIR__, 2) . '/modules/ti_panel_urls/lib/tiPanelUrl.php';
        $token = k30_imp_token_create('stu', (int)$a['id'], $uid);
        $log((int)$a['id'], 'impersonate', 'Podgląd panelu jako kursant: ' . $name);
        sa_out(['ok' => true, 'url' => tiPanelUrl('kursant', 'imp.php?t=' . $token)]);
}
sa_out(['ok' => false, 'error' => 'Nieznana operacja.'], 400);
