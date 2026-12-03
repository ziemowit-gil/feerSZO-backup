<?php
/**
 * crm/ewidencja.php — obsługa karty uczestnika z Ewidencji TI w CRM (zakładka „Ewidencja IS” kontaktu, 2026-12-04).
 * Formularze i odnośniki karty (konta.php w trybie CRM) trafiają tutaj: ta sama obsługa co w TI, ale z sesją
 * i uprawnieniami użytkownika CRM (kierownik/zastępca TI albo zapis karty30). Przekierowania konta.php?selected=…
 * wracają na kartę kontaktu.
 * GET/POST ?cid=kontakt&acc=konto kursanta (+ parametry konta.php, np. doc_view).
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/includes/crm_perms.php';
require_once dirname(__DIR__) . '/includes/crm_ewidencja.php';

require_login();
crm_require('contacts', 'read');
// Ta sama weryfikacja IKA co karta kontaktu; formularza nie da się przenieść przez bramę, więc POST bez IKA wraca z komunikatem
if ($_SERVER['REQUEST_METHOD'] !== 'POST') ika_require();
elseif (!ika_ok()) { flash_set('danger', 'Potwierdź kod IKA i powtórz zmianę.'); header('Location: ' . rtrim(APP_URL, '/') . '/crm/contact/view.php?id=' . (int)($_GET['cid'] ?? 0) . '#cv-tab-ewidencja'); exit; }
$cid = (int)($_GET['cid'] ?? 0);
$acc = (int)($_GET['acc'] ?? 0);
$back = $cid ? crm_ewidencja_url($cid, $acc) : rtrim(APP_URL, '/') . '/crm/index.php';
if (!$cid || !crm_can_access_contact($cid)) { http_response_code(403); exit('Brak dostępu do tej kartoteki.'); }
$contact = db_one("SELECT * FROM crm_contacts WHERE id=?", [$cid]);
$profile = crm_ewidencja_profile();
if (!$contact || !$profile) { flash_set('danger', 'Ewidencję uczestników zmienia kierownik lub zastępca instytucji szkoleniowej.'); header('Location: ' . $back); exit; }
// Konto musi należeć do kursanta tego kontaktu albo jego dziecka / osoby pod opieką
$accounts = crm_ewidencja_accounts($contact);
if (!isset($accounts[$acc])) { http_response_code(403); exit('To konto nie należy do tej kartoteki.'); }
$_cl = array_column($accounts, 'client_id');
foreach (array_merge([(int)($_POST['client_id'] ?? 0)], array_map('intval', (array)($_POST['client_ids'] ?? []))) as $_c) if ($_c && !in_array($_c, $_cl, true)) { http_response_code(403); exit('Ten kursant nie należy do tej kartoteki.'); }
foreach (['account_id', 'aid'] as $_k) if (isset($_POST[$_k]) && (int)$_POST[$_k] && !isset($accounts[(int)$_POST[$_k]])) { http_response_code(403); exit('To konto nie należy do tej kartoteki.'); }

// Przekierowania konta.php → karta kontaktu (z wybranym kontem i podzakładką)
header_register_callback(function () use ($cid, $acc) {
    foreach (headers_list() as $h) {
        if (stripos($h, 'Location:') !== 0) continue;
        $loc = trim(substr($h, 9));
        if (!preg_match('~^(konta\.php|index\.php|dokumentyKursanta\.php|\?)~', $loc)) continue;
        parse_str((string)parse_url('x' . preg_replace('~^(konta\.php|index\.php|dokumentyKursanta\.php)~', '', $loc), PHP_URL_QUERY), $q);
        $u = crm_ewidencja_url_from_query($q + (isset($q['selected']) || isset($q['guardian']) || isset($q['authp']) ? [] : ['selected' => $acc]), $cid);
        if ($u) header('Location: ' . $u, true);
    }
});
// Komunikat po akcji: zostaje na karcie w zakładce (role=status/alert, fokus), zamiast znikającego dymka.
// Funkcja zamykająca działa przed zapisem sesji (callback nagłówków bywa za późno).
register_shutdown_function(function () {
    $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || $f) $_SESSION['crm_ewid_msg'] = $f ?: ['type' => 'success', 'msg' => 'Zapisano zmiany.'];
});

// Pliki: tylko z kont tej kartoteki
if (isset($_GET['file'])) {
    require_once dirname(__DIR__) . '/modules/ti_student_folder/logic/studentFolder.php';
    $_f = TiStudentFolder::file((int)$_GET['file']);
    if (!$_f || !isset($accounts[(int)$_f['account_id']])) { http_response_code(404); exit('Nie znaleziono dokumentu.'); }
}
if (isset($_GET['doc_view'])) {
    if (!isset($accounts[(int)$_GET['doc_view']])) { http_response_code(404); exit('Brak pliku.'); }   // doc_view = id konta
}
$_target = ($_GET['_f'] ?? '') === 'teczka' ? 'dokumentyKursanta.php' : 'konta.php';
if ($_target === 'dokumentyKursanta.php' && $_SERVER['REQUEST_METHOD'] === 'POST') $_POST['back'] = 'konta';

if (!isset($_GET['selected']) && !isset($_GET['guardian']) && !isset($_GET['authp'])) $_GET['selected'] = $acc;
try { audit_log('crm.ewidencja', ['contact_id' => $cid, 'account_id' => $acc, 'op' => (string)($_POST['_op'] ?? ($_GET['doc_view'] ?? 'view'))], (int)$profile['user_id']); } catch (\Throwable $e) {}
ob_start();
(function () use ($profile, $_target) { $KK_CRM_ME = $profile; include dirname(__DIR__) . '/karty30/ti/dydaktyk/' . $_target; })();
ob_end_clean();
// Karta się tylko wyrenderowała (zwykły odnośnik) — wróć na kartę kontaktu
header('Location: ' . crm_ewidencja_url_from_query($_GET, $cid));
