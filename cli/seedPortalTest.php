<?php
/**
 * cli/seedPortalTest.php — dwa konta testowe Portalu beneficjenta (2026-12-04):
 *   1. „Ola Kursantka (TEST)” — uczestniczka działania w ramach Instytucji Szkoleniowej: kartoteka CRM + beneficjent TI
 *      z kontem panelu kursanta (login i hasło), szkolenie krótkie „TEST — portal IS” z dwoma terminami,
 *      działanie „TEST — działanie w ramach IS”. Loguje się w portalu loginem i hasłem (pierwsze logowanie: kod SMS
 *      na telefon testowy z ustawienia ti_test_phone, jak inne konta testowe TI).
 *   2. „Adam Uczestnik (TEST)” — uczestnik zwykłego działania „TEST — działanie zwykłe” (bez panelu kursanta).
 *      Loguje się adresem e-mail: link i kod przychodzą na podany adres (--email-dz).
 * W obu działaniach jest po jednym komunikacie (tylko portal), żeby było widać zakładkę Komunikaty.
 * Osoby TI mają k30_clients.notes = TI_TEST_MARKER (poza raportami), kontakty CRM — źródło „test-portal”.
 *
 * Użycie:
 *   php cli/seedPortalTest.php status
 *   php cli/seedPortalTest.php create [--email-is=…] [--email-dz=…]   # idempotentne; nowe hasło kursantki przy każdym create
 *   php cli/seedPortalTest.php delete                                 # wyłącza konta testowe (dane zostają)
 */
require_once dirname(__DIR__) . '/includes/cli_inproc.php';
if (PHP_SAPI !== 'cli' && !defined('SZO_CLI_INPROC')) { http_response_code(403); exit("Ten skrypt można uruchomić tylko z CLI.\n"); }
$base = dirname(__DIR__);
defined('BOOTSTRAP_CHECKED') || define('BOOTSTRAP_CHECKED', true);
defined('APP_INSTALLED') || define('APP_INSTALLED', true);
require_once $base . '/config.php';
require_once $base . '/includes/db.php';
require_once $base . '/includes/functions.php';
require_once $base . '/includes/crm.php';
require_once $base . '/includes/crm_portal.php';
require_once $base . '/includes/crm_beneficiary.php';
require_once $base . '/includes/grants.php';
require_once $base . '/includes/karty30.php';
require_once $base . '/modules/ti_test_accounts/logic/testAccounts.php';
require_once $base . '/modules/action_comms/logic/actionComms.php';

const PT_SRC = 'test-portal';
const PT_IS_NAME = 'Ola Kursantka (TEST)';
const PT_DZ_NAME = 'Adam Uczestnik (TEST)';
const PT_ACT_IS = 'TEST — działanie w ramach IS';
const PT_ACT_DZ = 'TEST — działanie zwykłe';
const PT_COURSE = 'TEST — portal IS';

$args = array_map('strval', array_slice($GLOBALS['__szoCliArgs'] ?? ($argv ?? []), defined('SZO_CLI_INPROC') ? 0 : 1));
$cmd = ''; $opts = [];
foreach ($args as $a) {
    if (str_starts_with($a, '--')) { [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, ''); $opts[$k] = $v; }
    elseif ($cmd === '') $cmd = $a;
}
$mail = function (string $k, string $def): string {
    global $opts;
    $e = strtolower(trim((string)($opts[$k] ?? '')));
    if ($e === '') return $def;
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) { fwrite(STDOUT, "Niepoprawny adres w --{$k}: {$e}\n"); cli_exit(1); }
    return $e;
};

crm_migrate(); crm_portal_migrate(); crm_beneficiary_migrate(); karty30_migrate(); action_comms_migrate();

$contact = fn(string $name) => db_one("SELECT * FROM crm_contacts WHERE imie_nazwisko=? AND source=?", [$name, PT_SRC]);
$action = fn(string $name) => db_one("SELECT * FROM actions WHERE nazwa=?", [$name]);

if ($cmd === 'status' || $cmd === '') {
    foreach ([[PT_IS_NAME, PT_ACT_IS], [PT_DZ_NAME, PT_ACT_DZ]] as [$n, $a]) {
        $c = $contact($n); $ac = $action($a);
        echo $n, ': ', $c ? 'kontakt #' . $c['id'] . ' (' . $c['email'] . '), portal ' . (crm_portal_is_active((int)$c['id']) ? 'włączony' : 'wyłączony') : 'brak', "\n";
        echo '   działanie „', $a, '”: ', $ac ? '#' . $ac['id'] : 'brak', "\n";
    }
    $acc = db_one("SELECT a.login, a.is_active FROM k30_ti_student_accounts a JOIN k30_clients k ON k.id=a.client_id WHERE k.name=? AND k.notes=?", [PT_IS_NAME, TI_TEST_MARKER]);
    echo 'Konto panelu kursanta: ', $acc ? $acc['login'] . ($acc['is_active'] ? '' : ' (wyłączone)') : 'brak', "\n";
    cli_exit(0);
}

if ($cmd === 'delete') {
    foreach ([PT_IS_NAME, PT_DZ_NAME] as $n) if ($c = $contact($n)) crm_portal_set_active((int)$c['id'], false);
    db_exec("UPDATE k30_ti_student_accounts SET is_active=0 WHERE client_id IN (SELECT id FROM k30_clients WHERE name=? AND notes=?)", [PT_IS_NAME, TI_TEST_MARKER]);
    echo "Wyłączono portal i konto panelu kursanta kont testowych (dane zostały).\n";
    cli_exit(0);
}

if ($cmd !== 'create') { echo "Polecenie: status | create | delete\n"; cli_exit(1); }

$uid = (int)(db_one("SELECT id FROM users WHERE role='admin' AND COALESCE(is_active,1)=1 ORDER BY id LIMIT 1")['id'] ?? 0);
$now = date('Y-m-d H:i:s');
$ensureContact = function (string $name, string $email) use ($contact, $now): int {
    if ($c = $contact($name)) { db_exec("UPDATE crm_contacts SET email=?, crm_active=1 WHERE id=?", [$email, (int)$c['id']]); return (int)$c['id']; }
    return (int)db_insert('crm_contacts', ['type' => 'osoba', 'status' => 'active', 'imie_nazwisko' => $name, 'email' => $email,
        'telefon' => TiTestAccounts::phone(), 'source' => PT_SRC, 'crm_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
};
$ensureAction = function (string $name, string $opis) use ($action, $uid, $now): int {
    if ($a = $action($name)) return (int)$a['id'];
    return (int)db_insert('actions', ['nazwa' => $name, 'typ' => 'inne', 'opis' => $opis, 'status' => 'w_trakcie',
        'data_od' => date('Y-m-d', strtotime('-7 days')), 'data_do' => date('Y-m-d', strtotime('+60 days')), 'created_by' => $uid ?: null, 'created_at' => $now, 'updated_at' => $now]);
};
$link = function (int $aid, int $cid) {
    if (!db_one("SELECT 1 FROM crm_action_links WHERE action_id=? AND contact_id=?", [$aid, $cid]))
        db_insert('crm_action_links', ['action_id' => $aid, 'contact_id' => $cid, 'rola' => 'uczestnik', 'added_at' => date('Y-m-d H:i:s')]);
};
$notice = function (int $aid, string $title, string $body) use ($uid) {
    if (!db_one("SELECT 1 FROM action_messages WHERE action_id=? AND title=?", [$aid, $title]))
        action_comms_send(['action_id' => $aid, 'title' => $title, 'body' => $body], ['id' => $uid, 'name' => 'Konta testowe']);
};

// ── 1. Uczestniczka działania w ramach Instytucji Szkoleniowej ──
$emailIs = $mail('email-is', 'test.kursantka@example.org');
$cIs = $ensureContact(PT_IS_NAME, $emailIs);
$client = db_one("SELECT id FROM k30_clients WHERE name=? AND notes=?", [PT_IS_NAME, TI_TEST_MARKER]);
$clientId = $client ? (int)$client['id'] : (int)db_insert('k30_clients', ['name' => PT_IS_NAME, 'phone' => TiTestAccounts::phone(), 'email' => $emailIs, 'status' => 'enrolled', 'notes' => TI_TEST_MARKER]);
db_exec("UPDATE k30_clients SET email=?, phone=? WHERE id=?", [$emailIs, TiTestAccounts::phone(), $clientId]);
if (!db_one("SELECT 1 FROM k30_ti_courses WHERE internal_desc=? AND closed_at IS NULL", [PT_COURSE])) {
    $r = TiSimpleGroups::create(['letters' => 'TPI', 'mode' => 1, 'class_type' => 'individual', 'instructor_id' => $uid, 'desc' => PT_COURSE,
        'location' => 'Sala testowa', 'meeting_url' => 'https://zoom.us/j/0000000000', 'clients' => [$clientId], 'accounts' => true, 'send_logins' => false,
        'lessons' => [['date' => date('Y-m-d', strtotime('+2 days')), 'from' => '10:00', 'to' => '11:30', 'method' => 'stacjonarna'],
                      ['date' => date('Y-m-d', strtotime('+9 days')), 'from' => '10:00', 'to' => '11:30', 'method' => 'zdalna_zoom']]], $uid, 'konta testowe portalu');
    if (empty($r['ok'])) echo 'Uwaga: szkolenie testowe nie powstało: ', implode('; ', (array)($r['errors'] ?? $r['error'] ?? [])), "\n";
}
$acc = db_one("SELECT id, login FROM k30_ti_student_accounts WHERE client_id=?", [$clientId]);
if (!$acc) { TiSimpleGroups::createAccount($clientId, $uid, false); $acc = db_one("SELECT id, login FROM k30_ti_student_accounts WHERE client_id=?", [$clientId]); }
$pass = '';
if ($acc) {
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    for ($i = 0; $i < 10; $i++) $pass .= $chars[random_int(0, strlen($chars) - 1)];
    db_exec("UPDATE k30_ti_student_accounts SET password_hash=?, must_change_password=0, is_active=1, simple_mode=0 WHERE id=?", [password_hash($pass, PASSWORD_BCRYPT), (int)$acc['id']]);
}
if (!db_one("SELECT 1 FROM crm_beneficiary_links WHERE contact_id=? AND client_id=?", [$cIs, $clientId]))
    db_insert('crm_beneficiary_links', ['contact_id' => $cIs, 'client_id' => $clientId, 'status' => 'confirmed', 'match_source' => 'manual', 'created_by' => $uid ?: null]);
$aIs = $ensureAction(PT_ACT_IS, 'Działanie testowe w ramach Instytucji Szkoleniowej (szkolenie krótkie „' . PT_COURSE . '”).');
$link($aIs, $cIs);
crm_portal_set_active($cIs, true);
$notice($aIs, 'Witamy na szkoleniu testowym', "To komunikat testowy dla uczestników działania w ramach Instytucji Szkoleniowej.\nZajęcia są w zakładce „Mój kurs”.");

// ── 2. Uczestnik zwykłego działania ──
$emailDz = $mail('email-dz', 'test.uczestnik@example.org');
$cDz = $ensureContact(PT_DZ_NAME, $emailDz);
$aDz = $ensureAction(PT_ACT_DZ, 'Działanie testowe Fundacji bez Instytucji Szkoleniowej.');
$link($aDz, $cDz);
crm_portal_set_active($cDz, true);
$notice($aDz, 'Spotkanie testowe w przyszłym tygodniu', "To komunikat testowy dla uczestników zwykłego działania.\nSzczegóły spotkania dopiszemy wkrótce.");

$portal = crm_portal_url('login.php');
echo "Konta testowe Portalu beneficjenta gotowe. Logowanie: {$portal}\n\n";
echo "1. " . PT_IS_NAME . " (działanie w ramach IS, kontakt #{$cIs}, działanie #{$aIs})\n";
echo "   login: " . ($acc['login'] ?? '—') . "   hasło: " . ($pass ?: '—') . "\n";
echo "   pierwsze logowanie: kod SMS na telefon testowy " . TiTestAccounts::phone() . " (ustawienie ti_test_phone)\n";
echo "   e-mail w kartotece: {$emailIs}\n\n";
echo "2. " . PT_DZ_NAME . " (zwykłe działanie, kontakt #{$cDz}, działanie #{$aDz})\n";
echo "   logowanie adresem e-mail: {$emailDz} (link i kod przychodzą na ten adres)\n";
if (str_ends_with($emailDz, '@example.org')) echo "   adres przykładowy: podaj własny w --email-dz albo użyj „Podgląd pracownika” na karcie kontaktu w CRM\n";
cli_exit(0);
