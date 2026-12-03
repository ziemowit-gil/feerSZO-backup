<?php
/**
 * uczestnik/login.php — wspólne logowanie: Portal beneficjenta (CRM) + panel kursanta (TI).
 *
 * Jeden formularz „login albo e-mail” + „hasło”:
 *  - login i hasło panelu kursanta → sprawdzane przez TiLogin (te same zabezpieczenia, pierwsze logowanie kodem SMS
 *    przez stronę logowania TI). Konto powiązane z kartoteką CRM → portal; bez kartoteki w CRM, a także rodzic
 *    i osoba upoważniona → od razu ich panel w TI.
 *  - sam adres e-mail (bez hasła) → link i 6-cyfrowy kod na e-mail z kartoteki CRM.
 * Ten sam komunikat niezależnie od tego, czy adres jest w bazie. Limit: 5 próśb o link na adres lub IP w 15 minut.
 */
require __DIR__ . '/_boot.php';
$root = dirname(__DIR__);
require_once $root . '/includes/karty30.php';
require_once $root . '/includes/ti_messages.php';
require_once $root . '/includes/ti_student_otp.php';
require_once $root . '/includes/ti_sec_image.php';
require_once $root . '/includes/ti_student_reauth.php';
require_once $root . '/karty30/ti/kursant/auth.php';
require_once $root . '/modules/ti_login/logic/TiLogin.php';

crm_portal_session();
if (crm_portal_contact()) { header('Location: ' . crm_portal_url('index.php')); exit; }
if (empty($_SESSION['portal_login_csrf'])) $_SESSION['portal_login_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['portal_login_csrf'];
$err = ''; $step = !empty($_SESSION['portal_pending']) ? 'code' : 'email';
$go = static function (string $url): void { header('Location: ' . $url, true, 303); exit; };
// Przekazanie ze wspólnej strony logowania (TI): kod już wysłany, pokaż pole na kod
if (!empty($_GET['h'])) {
    $row = crm_portal_token_consume((string)$_GET['h']);
    if ($row && $row['purpose'] === 'handoff') {
        $em = (string)(db_one("SELECT email FROM crm_contacts WHERE id=?", [(int)$row['contact_id']])['email'] ?? '');
        $_SESSION['portal_pending'] = ['email' => mb_strtolower(trim($em)), 'ids' => array_map(fn($c) => (int)$c['id'], crm_portal_contacts_by_email($em)), 'ts' => time()];
    }
    $go(crm_portal_url('login.php?email=1'));
}
// Jedna wspólna strona logowania (2026-12-03): login i hasło/SMS — strona TI; tu tylko logowanie kodem z e-maila.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $step === 'email' && empty($_GET['email'])) $go(TiLogin::url(['tab' => 'kursant']));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $op = (string)($_POST['op'] ?? '');
    if (!hash_equals($csrf, (string)($_POST['_csrf'] ?? ''))) { $err = 'Sesja wygasła. Spróbuj jeszcze raz.'; }
    elseif ($op === 'login') {
        $login = trim((string)($_POST['login'] ?? ''));
        $pass  = (string)($_POST['password'] ?? '');
        if ($login === '' || mb_strlen($login) > 190) {
            $err = 'Wpisz login do panelu kursanta albo adres e-mail.';
        } elseif ($pass !== '') {
            // ── Login i hasło panelu kursanta (TI) ──
            if (TiLogin::throttled($login)) { $err = TiLogin::ERROR_THROTTLE; }
            else {
                $r = TiLogin::resolvePanelAccounts($login, $pass);
                $usable = array_values(array_filter($r['matches'], fn($m) => empty($m['blocked'])));
                $stu = array_values(array_filter($usable, fn($m) => $m['type'] === TiLogin::STUDENT));
                if ($stu) {
                    TiLogin::clearAttempts($login);
                    $acc = db_one("SELECT * FROM k30_ti_student_accounts WHERE id=? AND is_active=1", [(int)$stu[0]['id']]);
                    $cid = $acc ? crm_portal_contact_for_account($acc) : null;
                    if ($cid) {
                        unset($_SESSION['portal_pending'], $_SESSION['portal_login_csrf']);
                        crm_portal_login($cid, 'login panelu kursanta: ' . $login);
                        $_SESSION['portal_student'] = (int)$acc['id'];   // konto, którym się zalogował — przycisk „Panel kursanta”
                        $go(crm_portal_url('index.php'));
                    }
                    // Kursant bez kartoteki w CRM — prosto do jego panelu (sesja panelu kursanta)
                    session_write_close();
                    $url = TiLogin::completePanel($stu[0], $login);
                    if ($url) $go($url);
                    $err = TiLogin::ERROR;
                } elseif ($usable) {
                    // Rodzic / osoba upoważniona — ich panele są w TI
                    TiLogin::clearAttempts($login);
                    session_write_close();
                    $url = TiLogin::completePanel($usable[0], $login);
                    if ($url) $go($url);
                    $err = TiLogin::ERROR;
                } elseif ($r['matches']) {
                    $err = 'Rodzic lub opiekun wstrzymał dostęp do panelu. Skontaktuj się z nim.';
                } elseif ($r['reauth']) {
                    // Pierwsze logowanie / ponowna autoryzacja kodem SMS — obsługuje strona logowania TI
                    $go(TiLogin::url(['tab' => 'kursant']));
                } else {
                    TiLogin::recordAttempt($login);
                    $err = TiLogin::ERROR . ' Nie pamiętasz hasła? Zostaw pole hasła puste i wpisz adres e-mail — wyślemy kod.';
                }
            }
        } elseif (filter_var($login, FILTER_VALIDATE_EMAIL)) {
            // ── Sam e-mail: link i kod ──
            $email = mb_strtolower($login);
            $ids = crm_portal_email_login_send($email);
            $_SESSION['portal_pending'] = ['email' => $email, 'ids' => $ids, 'ts' => time()];
            $go(crm_portal_url('login.php?email=1'));
        } else {
            $err = 'Do loginu panelu kursanta wpisz hasło. Bez hasła wpisz adres e-mail — wyślemy na niego kod.';
        }
    } elseif ($op === 'code') {
        $p = $_SESSION['portal_pending'] ?? null;
        $code = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
        $ok = null;
        if ($p && time() - (int)$p['ts'] < 1200 && strlen($code) === 6) foreach ($p['ids'] as $cid) if (crm_portal_code_check((int)$cid, $code)) { $ok = (int)$cid; break; }
        if ($ok) { unset($_SESSION['portal_pending'], $_SESSION['portal_login_csrf']); crm_portal_login($ok, 'kod e-mail'); $go(crm_portal_url('index.php')); }
        $err = 'Kod jest nieprawidłowy albo wygasł. Sprawdź wiadomość albo poproś o nowy kod.';
        $step = 'code';
    } elseif ($op === 'again') {
        unset($_SESSION['portal_pending']); $go(crm_portal_url('login.php?email=1'));
    }
}
header('Cache-Control: no-store');
portal_page_start('Logowanie');
$welcome = trim(crm_setting('crm_portal_welcome'));
?>
<?php if ($err): ?><div class="alert alert-danger" role="alert" id="pu-err"><?= h($err) ?></div><?php endif; ?>
<div class="pu-card">
<?php if ($step === 'email'): ?>
  <?php if ($welcome !== ''): ?><p><?= nl2br(h($welcome)) ?></p><?php endif; ?>
  <p>Portal beneficjenta jest dla uczestników wszystkich naszych działań. Wpisz adres e-mail, który podajesz w fundacji, a wyślemy link i kod do logowania.</p>
  <form method="post" novalidate>
    <input type="hidden" name="_csrf" value="<?= h($csrf) ?>"><input type="hidden" name="op" value="login">
    <label class="form-label fw-semibold" for="login">Adres e-mail</label>
    <input class="form-control form-control-lg mb-3" type="email" id="login" name="login" autocomplete="email" autocapitalize="none" spellcheck="false" required
      value="<?= h((string)($_POST['login'] ?? '')) ?>"<?= $err ? ' aria-invalid="true" aria-describedby="pu-err"' : '' ?>>
    <button class="btn btn-primary btn-lg">Wyślij link i kod</button>
  </form>
  <p class="mt-3 mb-0"><a href="<?= h(TiLogin::url(['tab' => 'kursant'])) ?>">Mam login do panelu kursanta — zaloguj się nim</a></p>
<?php else: $p = $_SESSION['portal_pending']; ?>
  <p role="status">Jeśli adres <strong><?= h($p['email']) ?></strong> jest w naszej bazie, właśnie wysłaliśmy na niego wiadomość.
    Kliknij w niej przycisk <strong>„Wejdź do portalu”</strong> albo wpisz kod poniżej. Sprawdź też folder „Spam”.</p>
  <form method="post" class="mb-3" novalidate>
    <input type="hidden" name="_csrf" value="<?= h($csrf) ?>"><input type="hidden" name="op" value="code">
    <label class="form-label fw-semibold" for="code">Kod z wiadomości (6 cyfr)</label>
    <input class="form-control form-control-lg mb-3" style="max-width:12rem;letter-spacing:.3em" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required<?= $err ? ' aria-invalid="true" aria-describedby="pu-err"' : '' ?>>
    <button class="btn btn-primary btn-lg">Zaloguj</button>
  </form>
  <form method="post"><input type="hidden" name="_csrf" value="<?= h($csrf) ?>"><input type="hidden" name="op" value="again">
    <button class="btn btn-link p-0">Podaj inny adres albo wyślij ponownie</button></form>
<?php endif; ?>
</div>
<p class="mt-3 pu-muted small">Nie masz adresu e-mail ani loginu? Zadzwoń do nas — pomożemy.</p>
<?php portal_page_end();
