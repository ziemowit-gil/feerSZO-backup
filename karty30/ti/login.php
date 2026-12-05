<?php
/**
 * karty30/ti/login.php — wspólne logowanie TI (na ti.* / kurs.* pod „/login.php”).
 *
 * Jeden formularz „login + hasło” dla wszystkich: uczestnik, rodzic/opiekun, osoba upoważniona i kadra (prowadzący,
 * konsultant, kierownik). Rodzaj konta rozpoznaje TiLogin (modules/ti_login/logic/TiLogin.php) — reguły i zabezpieczenia
 * opisane tam. Adresy @feer.org.pl → hasło do SZO (administratorzy → Microsoft 365); kolizja loginów → wybór panelu po haśle.
 *
 * Stare wejścia (tozsamosc/kursant.php, kursant/login.php, kursant/parent_login.php, kursant/authp_login.php,
 * dydaktyk/login.php, dydaktyk/logowanie.php) przekierowują tutaj — POST kodem 307 (z danymi formularza).
 * Kody ?e=N ze starych przekierowań nadal działają (jeden ogólny komunikat dla błędnych danych).
 * Kandydaci (nabór) mają osobne konto: /nabor/logowanie (?tab=kandydat przekierowuje tam).
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/karty30.php';
require_once dirname(dirname(__DIR__)) . '/includes/pfron.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/org_case.php';
require_once dirname(dirname(__DIR__)) . '/includes/ti_messages.php';        // ti_account_log() — nieudane próby uczestnika
require_once dirname(dirname(__DIR__)) . '/includes/ti_student_otp.php';
require_once dirname(dirname(__DIR__)) . '/includes/ti_sec_image.php';
require_once dirname(dirname(__DIR__)) . '/includes/ti_student_reauth.php';
require_once __DIR__ . '/kursant/auth.php';
require_once dirname(dirname(__DIR__)) . '/modules/ti_login/logic/TiLogin.php';
require_once dirname(dirname(__DIR__)) . '/modules/ti_login/logic/TiLoginSms.php';

karty30_migrate();
ti_sec_image_migrate();
ti_reauth_migrate();

$TI_BASE = rtrim((string)(parse_url(APP_URL, PHP_URL_PATH) ?: ''), '/') . '/karty30/ti/';

$hint = in_array($_GET['tab'] ?? '', ['kursant', 'dydaktyk', 'rodzic', 'up', 'kandydat'], true) ? (string)$_GET['tab'] : '';
if ($hint === 'kandydat') { header('Location: /nabor/logowanie', true, 302); exit; }

$ERR = [
    2 => 'Rodzic lub opiekun wstrzymał dostęp do panelu. Skontaktuj się z nim.',
    4 => 'To konto Microsoft 365 nie ma dostępu do panelu prowadzącego. Napisz do kierownika.',
    5 => TiLogin::ERROR_THROTTLE,
    // Logowanie jednokrotne kadry (mostek dydaktyk/sso_enter.php, 2026-11-14)
    6 => 'Logowanie jednokrotne jest teraz niedostępne. Spróbuj za chwilę.',
    7 => 'Nie znaleźliśmy konta dla tego logowania jednokrotnego. Napisz do kierownika albo do Helpdesku IT.',
    8 => 'To konto nie ma dostępu do panelu dydaktyka. Napisz do kierownika.',
    9 => 'Logowanie jednokrotne administratorów jest wyłączone. Wpisz hasło do SZO albo zaloguj się przez Microsoft 365.',
];
$ec     = (int)($_GET['e'] ?? 0);
$error  = $ec > 0 ? ($ERR[$ec] ?? TiLogin::ERROR) : null;
$notice = ($_GET['out'] ?? '') === '1' ? 'Wylogowano z panelu.' : null;
$login  = '';
$view   = 'form';
$choiceItems = []; $choiceNonce = '';

$go = static function (string $url): void { header('Location: ' . $url, true, 303); exit; };

// Tymczasowe logowanie kodem SMS po samym loginie (uczestnik, prowadzący z umową) — TiLoginSms; wyłączenie: ti_login_sms = 0.
$smsOn  = TiLoginSms::enabled();
$smsMsg = [
    'throttled' => 'Wysłaliśmy już kilka kodów na ten login. Odczekaj kwadrans albo wpisz ostatni kod, który przyszedł.',
    'failed'    => 'Nie udało się wysłać SMS-a z kodem. Spróbuj za chwilę albo zaloguj się hasłem.',
    'expired'   => 'Kod wygasł albo wpisano go za wiele razy. Wpisz login jeszcze raz, a wyślemy nowy.',
];
$smsStart = static function (string $login) use ($go, $smsMsg): string {
    TiLogin::recordAttempt($login);   // jak przy kodzie SMS pierwszego logowania: wysyłka liczy się do limitu prób
    $res = TiLoginSms::start($login);
    if ($res === 'ok') $go(TiLogin::url(['krok' => 'kod']));
    if ($res === 'throttled' && TiLoginSms::pending()) $go(TiLogin::url(['krok' => 'kod', 'limit' => 1]));
    return $smsMsg[$res] ?? TiLogin::ERROR;
};

if ($smsOn && $_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['kod']) || isset($_POST['ponow']))) {
    // Krok kodu SMS: sprawdzenie albo ponowna wysyłka.
    $view = 'code';
    if (isset($_POST['ponow'])) {
        $res = TiLoginSms::resend();
        if ($res === 'ok') $go(TiLogin::url(['krok' => 'kod', 'ponow' => 1]));
        if ($res === 'expired') { $view = 'form'; }
        $error = $smsMsg[$res] ?? TiLogin::ERROR;
    } else {
        $ok = TiLoginSms::verify((string)$_POST['kod']);
        if ($ok && $ok['kind'] === TiLoginSms::KIND_STUDENT) {
            TiLogin::clearAttempts($ok['login']);
            $acc = db_one("SELECT child_access_blocked FROM k30_ti_student_accounts WHERE id = ? AND is_active = 1", [$ok['ref_id']]);
            $url = ($acc && empty($acc['child_access_blocked']))
                ? TiLogin::completePanel(['type' => TiLogin::STUDENT, 'id' => $ok['ref_id']], $ok['login'], 'sms') : null;
            if ($url !== null) $go($url);
            $view = 'form';
            $error = $acc ? $ERR[2] : TiLogin::ERROR;
        } elseif ($ok && $ok['kind'] === TiLoginSms::KIND_STAFF) {
            require_once __DIR__ . '/dydaktyk/auth.php';
            TiLogin::clearAttempts($ok['login']);
            $url = TiLogin::completeStaffSms($ok['ref_id']);
            if ($url !== null) $go($url);
            $view = 'form';
            $error = TiLogin::ERROR;
        } elseif (!TiLoginSms::pending()) {
            $view = 'form';
            $error = $smsMsg['expired'];
        } else {
            $error = 'Nieprawidłowy kod. Sprawdź SMS i wpisz kod jeszcze raz.';
        }
    }
} elseif ($smsOn && ($_GET['krok'] ?? '') === 'kod' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $view = TiLoginSms::pending() ? 'code' : 'form';
    if ($view === 'form') $error = $smsMsg['expired'];
    elseif (!empty($_GET['limit'])) $error = $smsMsg['throttled'];
    elseif (!empty($_GET['ponow'])) $notice = 'Wysłaliśmy nowy kod. Poprzedni już nie działa.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['wybor'])) {
    // Krok 2 przy kolizji: wybrany panel (konta zapamiętane w sesji po poprawnym haśle).
    $c = TiLogin::pendingChoice();
    $i = (int)$_POST['wybor'];
    if (!$c || !hash_equals((string)$c['nonce'], (string)($_POST['nonce'] ?? '')) || !isset($c['items'][$i])) {
        $error = 'Czas na wybór panelu minął. Zaloguj się ponownie.';
    } else {
        TiLogin::clearChoice();
        $url = TiLogin::completePanel($c['items'][$i], (string)$c['login']);
        if ($url !== null) $go($url);
        $error = TiLogin::ERROR;
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login = trim((string)($_POST['login'] ?? ($_POST['email'] ?? '')));
    $pass  = (string)($_POST['password'] ?? '');
    $error = null;

    if ($login === '' || mb_strlen($login) > 190) {
        $error = 'Wpisz login lub adres e-mail.';
    } elseif ($pass === '' && !TiLogin::isOfficeLogin($login) && filter_var($login, FILTER_VALIDATE_EMAIL)
              && ($pu = (function (string $e) {   // jeden punkt logowania: e-mail beneficjenta z portalem → kod na e-mail
                    require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
                    require_once dirname(dirname(__DIR__)) . '/includes/crm_portal.php';
                    try { return crm_portal_email_login_handoff($e); } catch (\Throwable $x) { return null; }
                 })($login))) {
        $go($pu);
    } elseif (TiLogin::isOfficeLogin($login) && $pass === '' && (TiLoginSms::isOfficeAdmin($login) || !$smsOn)) {
        // Administratorzy (konta „tylko Microsoft 365”) — zawsze logowanie Microsoft. Pozostali z adresem @feer.org.pl:
        // hasło do SZO (niżej, completeStaff), a bez hasła kod SMS (prowadzący z umową) albo Microsoft 365, gdy SMS wyłączone.
        // Polecenie 2026-11-15 „zrób też logowanie hasłem”: logowanie jednokrotne nie działało na ti.feer.org.pl.
        // 2026-12-03: administratorzy logują się do TI przez logowanie jednokrotne (SSO), gdy jest włączone.
        // 2026-12-05 „wyłącz logowanie adminów przez Microsoft tylko”: administrator z hasłem loguje się hasłem do SZO
        // (completeStaff niżej, potem obowiązkowe TOTP); bez hasła — jak dotąd logowanie jednokrotne / Microsoft 365.
        $go(TiLogin::ssoEnabled() && TiLogin::ssoUrl() ? TiLogin::ssoUrl() : TiLogin::officeUrl());
    } elseif (TiLogin::throttled($login)) {
        $error = TiLogin::ERROR_THROTTLE;
    } elseif (TiLogin::isAltConsultantLogin($login)) {
        // Login zastępczy konsultanta (numer 3-cyfrowy) ma osobny adres logowania (konsultant.php) — tu tylko podpowiedź.
        $error = 'Login zastępczy konsultanta wpisz na stronie: ' . TiLogin::altUrl();
    } elseif ($smsOn && $pass === '') {
        // Sam login (bez hasła): kod SMS dla uczestnika albo prowadzącego z umową. Odpowiedź zawsze taka sama.
        $error = $smsStart($login);
    } elseif (TiLogin::isStaffLogin($login)) {
        // Kadra hasłem do SZO (także adresy @feer.org.pl poza administratorami) → obowiązkowe TOTP w panelu dydaktyka.
        require_once __DIR__ . '/dydaktyk/auth.php';
        $url = TiLogin::completeStaff($login, $pass);
        if ($url !== null) { TiLogin::clearAttempts($login); $go($url); }
        TiLogin::recordAttempt($login);
        $error = TiLogin::ERROR;
    } else {
        $r = TiLogin::resolvePanelAccounts($login, $pass);
        $usable = array_values(array_filter($r['matches'], fn($m) => empty($m['blocked'])));
        if (count($usable) === 1) {
            TiLogin::clearAttempts($login);
            $url = TiLogin::completePanel($usable[0], $login);
            if ($url !== null) $go($url);
            $error = TiLogin::ERROR;
        } elseif (count($usable) > 1) {
            TiLogin::clearAttempts($login);
            $choiceItems = $usable;
            $choiceNonce = TiLogin::stashChoice($login, $usable);
            $view = 'choice';
        } elseif ($r['matches']) {
            // Hasło poprawne, ale uczestnik ma wstrzymany dostęp przez opiekuna — mówimy o tym dopiero po haśle.
            TiLogin::clearAttempts($login);
            $error = $ERR[2];
        } elseif ($r['reauth']) {
            // Pierwsze logowanie / ponowna autoryzacja uczestnika: kod SMS (liczony do limitu prób — chroni przed zalewem SMS-ów).
            TiLogin::recordAttempt($login);
            $url = TiLogin::startReauth($r['reauth']);
            if ($url !== null) $go($url);
            $error = TiLogin::ERROR;
        } else {
            TiLogin::recordAttempt($login);
            $error = TiLogin::ERROR;
        }
    }
} elseif ($ec === 0 && $notice === null) {
    // Podpowiedź dla wejść ze starych adresów (dawne zakładki ról) — formularz i tak jest jeden.
    $notice = [
        'dydaktyk' => TiLogin::ssoEnabled() ? 'Kadra: wybierz „Zaloguj przez logowanie jednokrotne”.'
                    : ($smsOn ? 'Kadra: wpisz adres e-mail. Prowadzący z umową dostanie kod SMS.'
                              : 'Kadra: zaloguj się przez Microsoft 365 albo wpisz adres e-mail konta panelu.'),
        'rodzic'   => 'Rodzic lub opiekun: wpisz login rodzica (np. j.kowalski-r) i hasło. Bez hasła — kod SMS w „Inne sposoby logowania”.',
        'up'       => 'Osoba upoważniona: wpisz login od uczestnika (np. a.nowak-up) i hasło.',
    ][$hint] ?? null;
}

$formAction = TiLogin::url();
$officeUrl  = TiLogin::officeUrl();
$ssoOn      = TiLogin::ssoEnabled();   // kadra: „Zaloguj przez logowanie jednokrotne”, Microsoft 365 schowany w „Inne sposoby”
$ssoUrl     = TiLogin::ssoUrl();
$pfronOn    = k30_pfron_enabled();
$naborOn    = org_setting('ti_nabor_enabled') === '1';
header('Cache-Control: no-store');
include dirname(dirname(__DIR__)) . '/modules/ti_login/view/loginPage.php';
