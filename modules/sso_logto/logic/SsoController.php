<?php
declare(strict_types=1);

/**
 * modules/sso_logto/logic/SsoController.php — logowanie jednokrotne (Logto) i chmura plików w SZO.
 *
 * Administrator (role:admin + IKA): GET /ssoadmin (ustawienia, adresy webhooka i SMS dla Logto, testy połączeń),
 *   POST /ssoadmin/ustawienia, /ssoadmin/test, /ssoadmin/test-chmury,
 *   POST /ssoadmin/osoba — konto Logto / nowe hasło / konto w chmurze dla osoby z umowy (karta w tozsamosc/access.php),
 *   POST /ssoadmin/pliki — anuluj / ponów kopiowanie plików z OneDrive,
 *   POST /migracjaadmin/pliki — migrator: konta Logto + chmura + kopiowanie plików dla zaznaczonych kont Microsoft 365.
 * Użytkownik (zalogowany): POST /sso/konto (sam zakłada konto), POST /sso/haslo (nowe hasło) — sekcja #sso w Tożsamości;
 *   GET /sso/start — prośba po zalogowaniu (lib/ssoPrompt.php): ten sam formularz co w Tożsamości, z from=start wraca tutaj.
 * Logowanie do SZO przez Logto (bez zalogowania): GET /sso/logowanie (start, OpenID Connect) i GET /sso/powrot (Redirect URI)
 *   — lib/LogtoOidc.php; te same bramki co logowanie hasłem (aktywność, panel TI, Microsoft-only administratorów, IKA w CRM, 2FA, WebAuthn).
 * Wygenerowane hasła admin widzi tylko raz (sesja), nigdy w adresie.
 */
require_once dirname(__DIR__) . '/lib/SsoConfig.php';
require_once __DIR__ . '/SsoAccounts.php';
require_once __DIR__ . '/CloudFilesCopy.php';
require_once __DIR__ . '/CloudTeamsSync.php';
require_once __DIR__ . '/CloudAssignIssues.php';
require_once dirname(__DIR__) . '/lib/ssoPrompt.php';
require_once dirname(__DIR__) . '/lib/LogtoOidc.php';
require_once dirname(__DIR__) . '/lib/LogtoRedirects.php';

final class SsoController
{
    private const VIEW = __DIR__ . '/../view/';
    public const K_RESULT = 'ssoResult';
    private const K_FLASH = 'ssoFlash';
    private const K_TEST = 'ssoTest';
    private const CONTRACT_TYPES = ['wolontariat', 'zlecenie', 'dzielo'];

    // ── Administrator: ustawienia ─────────────────────────────────────────────────────────

    public function index(): string
    {
        ika_require();
        return Router::view(self::VIEW . 'admin.php', [
            'flash' => $this->take(self::K_FLASH),
            'test'  => $this->take(self::K_TEST),
            'deliveries' => SsoAccounts::recentDeliveries(10),
            'jobs'  => CloudFilesCopy::jobs(20),
            'cfg'   => [
                'logto_url'   => SsoConfig::get('sso_logto_url', SsoConfig::DEFAULT_LOGTO_URL),
                'm2m_id'      => SsoConfig::get('sso_logto_m2m_id'),
                'has_secret'  => SsoConfig::has('sso_logto_m2m_secret'),
                'has_webhook' => SsoConfig::has('sso_logto_webhook_key'),
                'self'        => SsoConfig::selfEnabled(),
                'prompt'      => SsoConfig::get('sso_login_prompt', '1') !== '0',
                'admin_login' => SsoConfig::get('sso_admin_login', '1') !== '0',
                'szo_login'   => SsoConfig::get('sso_szo_login') === '1',
                'szo_app_id'  => SsoConfig::get('sso_szo_app_id'),
                'has_szo_secret' => SsoConfig::has('sso_szo_app_secret'),
                'szo_ready'   => LogtoOidc::configured(),
                'ms_off_date' => SsoConfig::get('sso_ms_off_date'),
                'sms_prefix'  => SsoConfig::get('sso_sms_prefix'),
                'cloud_kind'  => SsoConfig::cloudKind(),
                'cloud_url'   => SsoConfig::get('sso_cloud_url'),
                'cloud_user'  => SsoConfig::get('sso_cloud_user'),
                'has_cloud_pass' => SsoConfig::has('sso_cloud_pass'),
                'cloud_group' => SsoConfig::cloudGroup(),
                'cloud_quota' => SsoConfig::cloudQuota(),
                'cloud_self'  => SsoConfig::cloudSelf(),
                'graph'       => GraphDrive::configured(),
            ],
        ]);
    }

    public function saveSettings(): ?string
    {
        $back = route('sso.index');
        if (!ika_ok($back)) return $this->flash($back, 'warning', 'Sesja kodu IKA wygasła — ustawień NIE zapisano. Potwierdź kod IKA i powtórz.');
        try {
            SsoConfig::save($_POST);
        } catch (\Throwable $e) {
            return $this->flash($back . '#ustawienia', 'danger', $e->getMessage());
        }
        $this->audit('sso.settings', ['kto' => (string)(current_user()['email'] ?? '')]);
        return $this->flash($back . '#ustawienia', 'success', 'Zapisano ustawienia logowania jednokrotnego i chmury.');
    }

    public function testLogto(): ?string
    {
        $out = ['what' => 'Logto', 'ok' => true, 'lines' => []];
        try {
            $n = SsoConfig::logto()->ping();
            $out['lines'][] = 'Połączenie z ' . SsoConfig::logtoUrl() . ' działa' . ($n >= 0 ? ', kont użytkowników: ' . $n : '') . '.';
        } catch (\Throwable $e) {
            $out['ok'] = false;
            $out['lines'][] = $e->getMessage();
        }
        $_SESSION[self::K_TEST] = $out;
        return Router::redirect(route('sso.index') . '#ustawienia');
    }

    /** Sprawdza (check) albo dopisuje (apply) adresy powrotu aliasów w aplikacji logowania do SZO w Logto. */
    public function redirects(): ?string
    {
        $apply = (string)($_POST['do'] ?? '') === 'apply';
        $out = ['what' => 'Adresy powrotu w Logto', 'ok' => true, 'lines' => []];
        try {
            if ($apply) {
                $added = LogtoRedirects::apply();
                $out['lines'][] = $added ? 'Dopisano w Logto: ' . implode(', ', $added) . '.' : 'Nic do dopisania, wszystkie adresy są już w Logto.';
            }
            $st = LogtoRedirects::status();
            foreach ($st['rows'] as $r) {
                $ok = $r['redirect'] && $r['logout'];
                if (!$ok) $out['ok'] = false;
                $out['lines'][] = ($ok ? 'OK: ' : 'BRAK: ') . $r['host'] . ($ok ? '' : ' (' . implode(', ', array_filter([
                    $r['redirect'] ? '' : 'adres powrotu', $r['logout'] ? '' : 'adres po wylogowaniu'])) . ')');
            }
            if (!$apply && !$out['ok']) $out['lines'][] = 'Kliknij „Dopisz brakujące adresy”, żeby je zarejestrować.';
        } catch (\Throwable $e) {
            $out['ok'] = false;
            $out['lines'][] = $e->getMessage();
        }
        $_SESSION[self::K_TEST] = $out;
        return Router::redirect(route('sso.index') . '#ustawienia');
    }

    public function testCloud(): ?string
    {
        $out = ['what' => 'Chmura', 'ok' => true, 'lines' => []];
        try {
            $ver = SsoConfig::cloud()->ping();
            $out['lines'][] = 'Połączenie z ' . SsoConfig::cloudUrl() . ' działa: ' . $ver . ', konto administratora przyjęte.';
        } catch (\Throwable $e) {
            $out['ok'] = false;
            $out['lines'][] = $e->getMessage();
        }
        $_SESSION[self::K_TEST] = $out;
        return Router::redirect(route('sso.index') . '#chmura');
    }

    // ── Administrator: osoba z umowy (karta w Zarządzaniu dostępem) ───────────────────────

    public function personAction(): ?string
    {
        $type = (string)($_POST['type'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        // type=person — „Resetuj dane dostępowe” z karty osoby (persons/view.php, polecenie 2026-11-27): tylko do=reset
        if ($type === 'person' && $id > 0) return $this->personReset($id);
        // type=user — to samo z Administracja → Użytkownicy (okno „Ustaw hasło”), do=auto: reset albo założenie konta
        if ($type === 'user' && $id > 0) return $this->personReset($id, 'user');
        if (!in_array($type, self::CONTRACT_TYPES, true) || $id <= 0) return Router::redirect(APP_URL . '/tozsamosc/index.php');
        // ret=contract — karta „Hasła” na stronie umowy (zakładka M365) wraca na umowę, a nie do Zarządzania dostępem
        $back = ($_POST['ret'] ?? '') === 'contract'
            ? rtrim(APP_URL, '/') . '/contracts/' . $type . '/view.php?id=' . $id . '&tab=m365'
            : APP_URL . '/tozsamosc/access.php?type=' . rawurlencode($type) . '&id=' . $id;
        $row = db_one("SELECT * FROM umowy_{$type} WHERE id=?", [$id]);
        if (!$row) return $this->flashGlobal($back, 'danger', 'Nie znaleziono umowy.');
        $person = self::personFromContract($row);
        $by = (string)(current_user()['email'] ?? '');
        $do = (string)($_POST['do'] ?? '');
        if ($do === 'rename') {   // login w chmurze z „_” → imie.nazwisko: nowe konto i hasło, stare wyłączone, SMS i e-mail (polecenie 2026-11-13)
            try { $rn = SsoAccounts::renameCloudLogin($person['email'], $by, $person); }   // dane z umowy — login jak w propozycji na karcie
            catch (\Throwable $e) { return $this->flashGlobal($back . '#sso', 'danger', 'Chmura: ' . $e->getMessage()); }
            if ($rn['error'] !== '') return $this->flashGlobal($back . '#sso', 'danger', 'Chmura: ' . $rn['error']);
            $_SESSION[self::K_RESULT] = ['ctx' => $type . ':' . $id, 'rows' => [[
                'email' => $rn['email'], 'name' => $person['name'], 'username' => $rn['new'], 'cloud_uid' => $rn['new'], 'password' => $rn['password'],
                'logto' => $rn['logto'] === 'to samo hasło' ? 'password' : '', 'job' => null,
                'cloud' => 'nowy login (było: ' . $rn['old'] . ', stare konto: ' . ($rn['old_disabled'] ?: '—') . ')' . ($rn['files'] !== '' ? '; pliki z OneDrive: ' . $rn['files'] : ''),
                'sms' => $rn['sms'] . ', e-mail: ' . $rn['mail'],
            ]]];
            if (function_exists('log_contract_action')) {
                try { log_contract_action($type, $id, (int)(current_user()['id'] ?? 0), 'note', 'Chmura: login zmieniony z ' . $rn['old'] . ' na ' . $rn['new'] . ' (SMS: ' . $rn['sms'] . ', e-mail: ' . $rn['mail'] . ')'); } catch (\Throwable $e) {}
            }
            return Router::redirect($back . '#sso');
        }
        try {
            $res = match ($do) {
                'create'   => SsoAccounts::provision($person, ['cloud' => !empty($_POST['cloud']), 'files' => !empty($_POST['files']), 'by' => $by, 'via' => 'admin']),
                'password' => SsoAccounts::setPassword($person['email'], null, $by),
                'reset'    => SsoAccounts::resetPassword($person['email'], $by),   // jedno nowe hasło: chmura (NC) + logowanie jednokrotne
                'cloud'    => SsoAccounts::provision($person, ['cloud' => true, 'files' => !empty($_POST['files']), 'by' => $by, 'via' => 'admin']),
                default    => throw new InvalidArgumentException('Nieznana czynność.'),
            };
        } catch (\Throwable $e) {
            return $this->flashGlobal($back . '#sso', 'danger', 'Logowanie jednokrotne: ' . $e->getMessage());
        }
        $res['name'] = $person['name'];
        $res['sms'] = !empty($_POST['sms']) && $res['password'] ? $this->smsCredentials($person['phone'], $res) : '';
        $_SESSION[self::K_RESULT] = ['ctx' => $type . ':' . $id, 'rows' => [$res]];
        if (function_exists('log_contract_action')) {
            try { log_contract_action($type, $id, (int)(current_user()['id'] ?? 0), 'note', 'Logowanie jednokrotne (' . $do . '): ' . $res['username'] . ($res['cloud'] ? ', chmura: ' . $res['cloud'] : '')); } catch (\Throwable $e) {}
        }
        return Router::redirect($back . '#sso');
    }

    /**
     * „Resetuj dane dostępowe” z karty osoby (persons/view.php): jedno nowe hasło do chmury i logowania jednokrotnego
     * (SsoAccounts::resetPassword), opcjonalnie SMS. Wynik pokazuje raz modules/sso_logto/view/resetAccessButton.php (ctx „person:id”).
     */
    private function personReset(int $id, string $src = 'person'): ?string
    {
        if ($src === 'user') {   // konto SZO: imię i nazwisko, e-mail, telefon z tabeli users
            $back = rtrim(APP_URL, '/') . '/admin/users.php?ra=' . $id;
            $u = db_one("SELECT id, name, email, phone_number FROM users WHERE id=?", [$id]);
            if (!$u) return $this->flashGlobal(rtrim(APP_URL, '/') . '/admin/users.php', 'danger', 'Nie znaleziono użytkownika.');
            $row = ['imie_nazwisko' => (string)$u['name'], 'email' => (string)$u['email'], 'telefon' => (string)($u['phone_number'] ?? '')];
        } else {
            $back = rtrim(APP_URL, '/') . '/persons/view.php?id=' . $id;
            $row = db_one("SELECT * FROM persons WHERE id=?", [$id]);
            if (!$row) return $this->flashGlobal(rtrim(APP_URL, '/') . '/persons/index.php', 'danger', 'Nie znaleziono osoby.');
        }
        $do = (string)($_POST['do'] ?? '');
        if ($do === 'auto') {   // okno w Użytkownikach: jest konto — nowe hasło, nie ma — załóż
            $acc = ($em = strtolower(trim((string)($row['email'] ?? '')))) !== '' ? SsoAccounts::get($em) : null;
            $do = $acc && (!empty($acc['logto_id']) || !empty($acc['cloud_uid'])) ? 'reset' : (SsoConfig::logtoConfigured() ? 'create' : 'cloud');
        }
        if (!in_array($do, ['reset', 'create', 'cloud'], true)) return $this->flashGlobal($back, 'danger', 'Nieznana czynność.');
        $person = self::personFromContract($row);
        if ($person['email'] === '') return $this->flashGlobal($back, 'warning', 'Osoba nie ma adresu e-mail. Dopisz go, a potem załóż konto.');
        $by = (string)(current_user()['email'] ?? '');
        try {
            // create/cloud — brak konta: okno „Resetuj dane dostępowe” proponuje założenie (polecenie 2026-11-27)
            $res = $do === 'reset' ? SsoAccounts::resetPassword($person['email'], $by)
                 : SsoAccounts::provision($person, ['cloud' => $do === 'cloud' || !empty($_POST['cloud']), 'by' => $by, 'via' => 'admin']);
        } catch (\Throwable $e) { return $this->flashGlobal($back, 'danger', ($do === 'reset' ? 'Reset danych dostępowych: ' : 'Zakładanie konta: ') . $e->getMessage()); }
        $res['name'] = $person['name'];
        $res['sms'] = !empty($_POST['sms']) && $res['password'] ? $this->smsCredentials($person['phone'], $res) : '';
        $_SESSION[self::K_RESULT] = ['ctx' => $src . ':' . $id, 'rows' => [$res]];
        return Router::redirect($back . '#raResult');
    }

    /** Stan konta logowania jednokrotnego z wyniku resetPassword/provision — opis dla administratora. */
    public static function logtoLabel(string $state): string
    {
        return match ($state) {
            'password' => 'to samo nowe hasło',
            'created'  => 'nowe konto, to samo hasło',
            'linked'   => 'istniejące konto, to samo nowe hasło',
            default    => 'brak konta',
        };
    }

    /** Osoba z wiersza umowy: e-mail z SZO, login organizacji (Microsoft 365) jako podstawa nazwy użytkownika. */
    public static function personFromContract(array $row): array
    {
        $email = strtolower(trim((string)($row['email'] ?? '')));
        $user = $email !== '' ? db_one("SELECT id, name, phone_number FROM users WHERE LOWER(email)=?", [$email]) : null;
        $hasM365 = !empty($row['m365_konto']) && trim((string)($row['m365_user_id'] ?? '')) !== '';
        return [
            'email'   => $email,
            'name'    => trim((string)($row['imie_nazwisko'] ?? ($user['name'] ?? ''))),
            'login'   => trim((string)($row['m365_login'] ?? '')),
            'm365'    => $hasM365 ? trim((string)($row['m365_login'] ?? '') ?: (string)$row['m365_user_id']) : '',
            'user_id' => $user ? (int)$user['id'] : null,
            'phone'   => trim((string)($user['phone_number'] ?? '') ?: (string)($row['telefon'] ?? '')),
        ];
    }

    /**
     * POST /ssoadmin/loginy — loginy w chmurze z „_” zamieniane na imie.nazwisko (polecenie 2026-11-13): dla zaznaczonych osób nowe konto
     * i nowe hasło (też w Logto), stare konto wyłączone, SMS z loginem i hasłem, e-mail bez hasła (SsoAccounts::renameCloudLogin).
     */
    public function cloudRename(): ?string
    {
        $back = route('sso.index') . '#loginy';
        $emails = array_values(array_unique(array_filter(array_map(fn($e) => strtolower(trim((string)$e)), (array)($_POST['emails'] ?? [])))));
        if (!$emails) return $this->flash($back, 'warning', 'Zaznacz co najmniej jedną osobę.');
        if (count($emails) > 25) return $this->flash($back, 'warning', 'Naraz najwyżej 25 osób. Zaznacz mniej i powtórz.');
        @set_time_limit(300);
        $by = (string)(current_user()['email'] ?? '');
        $rows = [];
        foreach ($emails as $em) {
            try { $rows[] = SsoAccounts::renameCloudLogin($em, $by); }
            catch (\Throwable $e) { $rows[] = ['email' => $em, 'name' => '', 'old' => '', 'new' => '', 'password' => null, 'logto' => '', 'old_disabled' => '', 'files' => '', 'sms' => '', 'mail' => '', 'error' => $e->getMessage()]; }
        }
        $this->audit('sso.cloud_rename_batch', ['osoby' => count($rows), 'items' => array_map(fn($r) => ['email' => $r['email'], 'old' => $r['old'], 'new' => $r['new'], 'error' => $r['error']], $rows)]);
        $_SESSION[self::K_RESULT] = ['ctx' => 'loginy', 'rows' => $rows];
        return Router::redirect($back);
    }

    /**
     * POST /ssoadmin/nc-uid — login w chmurze (imie.nazwisko) zapisany w customData.nc_uid kont Logto, żeby Nextcloud (user_oidc)
     * przy logowaniu jednokrotnym trafiał w istniejące konta. Nowe konta dostają nc_uid same (SsoAccounts::provision); to jest
     * jednorazowe uzupełnienie istniejących. do=preview — tylko podgląd.
     */
    public function ncUidSync(): ?string
    {
        $back = route('sso.index') . '#ncuid';
        if (!SsoConfig::logtoConfigured()) return $this->flash($back, 'warning', 'Logto nie jest skonfigurowane — najpierw uzupełnij połączenie.');
        @set_time_limit(600);
        $dry = ($_POST['do'] ?? '') === 'preview';
        $rows = SsoAccounts::syncAllCloudUids($dry);
        if (!$dry) $this->audit('sso.nc_uid_batch', ['konta' => count($rows), 'zapisano' => count(array_filter($rows, fn($r) => $r['result'] === 'zapisano'))]);
        $_SESSION[self::K_RESULT] = ['ctx' => 'ncuid', 'rows' => $rows, 'dry' => $dry];
        return Router::redirect($back);
    }

    /**
     * POST /ssoadmin/hasla — „Resetuj hasła dla użytkowników w NC” (polecenie 2026-11-13): dla zaznaczonych osób nowe hasło naraz
     * w chmurze i w logowaniu jednokrotnym (SsoAccounts::resetPassword), opcjonalnie SMS z loginem i hasłem. Najwyżej 25 osób naraz.
     */
    public function passwordReset(): ?string
    {
        $back = route('sso.index') . '#hasla';
        $emails = array_values(array_unique(array_filter(array_map(fn($e) => strtolower(trim((string)$e)), (array)($_POST['emails'] ?? [])))));
        if (!$emails) return $this->flash($back, 'warning', 'Zaznacz co najmniej jedną osobę.');
        if (count($emails) > 25) return $this->flash($back, 'warning', 'Naraz najwyżej 25 osób. Zaznacz mniej i powtórz.');
        @set_time_limit(300);
        $by = (string)(current_user()['email'] ?? '');
        $sms = !empty($_POST['sms']);
        $rows = [];
        foreach ($emails as $em) {
            try {
                $res = SsoAccounts::resetPassword($em, $by);
                $res['sms'] = $sms ? $this->smsCredentials(SsoAccounts::cloudPerson($em)['phone'], $res) : 'nie wysyłano';
                $res['error'] = '';
            } catch (\Throwable $e) {
                $res = ['email' => $em, 'name' => '', 'username' => '', 'cloud_uid' => '', 'password' => null, 'logto' => '', 'cloud' => '', 'sms' => '', 'error' => $e->getMessage()];
            }
            $rows[] = $res;
        }
        $this->audit('sso.password_reset_batch', ['osoby' => count($rows), 'sms' => $sms,
            'items' => array_map(fn($r) => ['email' => $r['email'], 'cloud' => $r['cloud'], 'logto' => $r['logto'], 'sms' => $r['sms'], 'error' => $r['error']], $rows)]);
        $_SESSION[self::K_RESULT] = ['ctx' => 'hasla', 'rows' => $rows];
        return Router::redirect($back);
    }

    /**
     * POST /ssoadmin/zespoly — grupy w chmurze z SZO: zespoły i obszary Zadań, Działania, jednostki organizacyjne (CloudTeamsSync;
     * polecenia 2026-11-13 „zespoły też pobierz z SZO” i 2026-11-14 „dodaj obszary robocze”, „zespoły to działania i grupy w umowach”). do=preview — tylko podgląd. Ten sam przebieg robi co 2 min agent CRON sso_cloud_teams.
     */
    /**
     * GET /ssoadmin/grupy — grupy w chmurze z SZO dla Koordynatorów IT (administrator albo uprawnienie grupy_chmury; polecenie 2026-11-14
     * „zarządzanie grupami tylko dla nowej roli Koordynatorzy IT”): synchronizacja, okno „Problemy z przypisaniami”, konta w chmurze.
     */
    public function groups(): string
    {
        ika_require();
        return Router::view(self::VIEW . 'groups.php', ['flash' => $this->take(self::K_FLASH)]);
    }

    /** POST /ssoadmin/grupy/ignoruj — ignoruj albo przywróć ostrzeżenie (pozycję albo cały rodzaj). Fetch z Accept: JSON dostaje {ok}. */
    public function assignIgnore(): array|string|null
    {
        $key = (string)($_POST['key'] ?? '');
        $on = ($_POST['do'] ?? 'ignore') !== 'restore';
        $ok = CloudAssignIssues::setIgnored($key, $on, (string)($_POST['label'] ?? ''), (int)(current_user()['id'] ?? 0));
        if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) return ['ok' => $ok];
        if (!$ok) return $this->flash(route('sso.groups') . '?problemy=1', 'danger', 'Nie rozpoznano ostrzeżenia.');
        return Router::redirect(route('sso.groups') . '?problemy=1');
    }

    /**
     * POST /ssoadmin/grupy/konto — konto w chmurze (i w logowaniu jednokrotnym) z okna „Problemy z przypisaniami”. Z umowy (ctype, cid)
     * albo, gdy osoba nie ma aktywnej umowy, z konta SZO (user_id) — wtedy także zgłoszenie w Helpdesku (polecenie 2026-11-14:
     * „załóż konto mimo braku umowy i rób ticket, ale twórz konto”). Hasło: SMS, gdy jest numer, i raz na ekranie; nigdzie go nie zapisujemy.
     */
    public function assignAccount(): ?string
    {
        $back = route('sso.groups');
        if (!SsoConfig::cloudConfigured()) return $this->flash($back, 'warning', 'Chmura plików nie jest skonfigurowana.');
        $ctype = (string)($_POST['ctype'] ?? '');
        $by = (string)(current_user()['email'] ?? '');
        if ($ctype !== '') {
            $cid = (int)($_POST['cid'] ?? 0);
            if (!in_array($ctype, ['wolontariat', 'zlecenie', 'dzielo', 'praca'], true) || $cid <= 0) return $this->flash($back, 'danger', 'Nieznana umowa.');
            $row = db_one("SELECT * FROM umowy_{$ctype} WHERE id=?", [$cid]);
            if (!$row) return $this->flash($back, 'danger', 'Nie znaleziono umowy.');
            $person = self::personFromContract($row);
        } else {
            $u = db_one("SELECT id, name, email, phone_number, m365_login, is_active FROM users WHERE id=?", [(int)($_POST['user_id'] ?? 0)]);
            if (!$u || (int)$u['is_active'] !== 1) return $this->flash($back, 'danger', 'Nie znaleziono aktywnego konta SZO tej osoby.');
            $person = ['email' => strtolower(trim((string)$u['email'])), 'name' => trim((string)$u['name']), 'user_id' => (int)$u['id'],
                       'login' => trim((string)($u['m365_login'] ?? '')), 'phone' => trim((string)$u['phone_number'])];
        }
        @set_time_limit(120);
        try {
            $res = SsoAccounts::provision($person, ['cloud' => true, 'files' => false, 'by' => $by, 'via' => 'admin']);
        } catch (\Throwable $e) {
            return $this->flash($back, 'danger', 'Konto w chmurze: ' . $e->getMessage());
        }
        $res['name'] = $person['name'];
        $res['sms'] = $res['password'] && ($person['phone'] ?? '') !== '' ? $this->smsCredentials((string)$person['phone'], $res) : '';
        $res['ticket'] = $ctype === '' ? self::noContractTicket($person, $res) : '';
        $_SESSION[self::K_RESULT] = ['ctx' => 'grupy-konto', 'rows' => [$res]];
        if (function_exists('audit_log')) {
            try { audit_log('sso.cloud_account_from_groups', ['osoba' => $person['email'], 'login' => $res['username'], 'chmura' => $res['cloud'],
                'zrodlo' => $ctype !== '' ? $ctype . ' nr ' . (int)$_POST['cid'] : 'konto SZO bez umowy', 'sms' => $res['sms'], 'zgloszenie' => $res['ticket']]); } catch (\Throwable $e) {}
        }
        return Router::redirect($back . '#konto');
    }

    /** Zgłoszenie w Helpdesku o koncie w chmurze dla osoby bez aktywnej umowy (bez hasła). Zwraca numer albo opis błędu. */
    private static function noContractTicket(array $person, array $res): string
    {
        try {
            require_once dirname(__DIR__, 3) . '/includes/helpdesk.php';
            $u = current_user() ?: [];
            $desc = "Założono konto w chmurze plików i w logowaniu jednokrotnym osobie, która nie ma w SZO aktywnej umowy.\n\n"
                  . 'Osoba: ' . $person['name'] . ' (' . $person['email'] . ")\n"
                  . 'Login: ' . $res['username'] . "\n"
                  . 'Chmura: ' . ($res['cloud'] !== '' ? $res['cloud'] : '—') . "\n"
                  . 'Dane logowania: ' . ($res['sms'] !== '' ? 'SMS ' . $res['sms'] : 'przekazuje osoba zakładająca konto') . "\n"
                  . 'Założył(a): ' . (string)($u['name'] ?? '') . "\n\n"
                  . 'Do zrobienia: uzupełnić umowę tej osoby albo potwierdzić, że konto bez umowy jest potrzebne. Hasła nie zapisujemy w zgłoszeniu.';
            $tid = hd_ticket_quick_create(['id' => (int)($u['id'] ?? 0), 'name' => (string)($u['name'] ?? ''), 'email' => (string)($u['email'] ?? '')],
                'Konto w chmurze bez umowy: ' . $person['name'], str_replace(['<', '>'], ['‹', '›'], $desc), 'it_konto', 'normalny', 'grupy_chmury');
            return (string)(db_one("SELECT number FROM helpdesk_tickets WHERE id=?", [$tid])['number'] ?? ('#' . $tid));
        } catch (\Throwable $e) {
            error_log('[sso] zgłoszenie konta bez umowy: ' . $e->getMessage());
            return 'nie udało się założyć: ' . $e->getMessage();
        }
    }

    public function teamsSync(): ?string
    {
        $back = route('sso.groups') . '#zespoly';
        if (!SsoConfig::cloudConfigured()) return $this->flash($back, 'warning', 'Chmura plików nie jest skonfigurowana. Najpierw uzupełnij połączenie.');
        @set_time_limit(300);
        $dry = ($_POST['do'] ?? '') === 'preview';
        $res = CloudTeamsSync::run($dry);
        $_SESSION[self::K_RESULT] = ['ctx' => 'zespoly', 'rows' => ['dry' => $dry] + $res];
        return Router::redirect($back);
    }

    public function filesAction(): ?string
    {
        $back = (string)($_POST['back'] ?? '');
        if (!str_starts_with($back, '/')) $back = '/migracjaadmin';
        $back = rtrim(APP_URL, '/') . $back . '#pliki';
        $id = (int)($_POST['job'] ?? 0);
        if (($_POST['do'] ?? '') === 'cancel') {
            CloudFilesCopy::cancel($id);
            $this->audit('sso.files_cancel', ['job' => $id]);
        } else {
            CloudFilesCopy::runSoon($id);
        }
        return Router::redirect($back);
    }

    // ── Migrator: zaznaczone konta Microsoft 365 → Logto + chmura + pliki ───────────────────

    public function migratorFiles(): ?string
    {
        $back = route('dhm.index');
        if (!ika_ok($back)) {
            $_SESSION['dhmFlash'] = ['type' => 'warning', 'msg' => 'Sesja kodu IKA wygasła — kont w chmurze NIE założono. Potwierdź kod IKA i powtórz.'];
            return Router::redirect($back);
        }
        $ids = array_values(array_unique(array_filter(array_map('strval', (array)($_POST['ids'] ?? [])))));
        if (!$ids) {
            $_SESSION['dhmFlash'] = ['type' => 'warning', 'msg' => 'Zaznacz co najmniej jedno konto.'];
            return Router::redirect($back);
        }
        if (count($ids) > 25) {
            $_SESSION['dhmFlash'] = ['type' => 'warning', 'msg' => 'Naraz najwyżej 25 kont do chmury — zaznacz mniej i powtórz.'];
            return Router::redirect($back);
        }
        @set_time_limit(300);
        $by = (string)(current_user()['email'] ?? '');
        $rows = [];
        foreach ($ids as $mid) {
            $person = self::personByM365Id($mid);
            if (!$person || $person['email'] === '') {
                $rows[] = ['email' => '', 'name' => $mid, 'username' => '', 'password' => null, 'logto' => '', 'cloud' => 'błąd: brak osoby z umową i e-mailem w SZO dla tego konta Microsoft', 'job' => null, 'sms' => ''];
                continue;
            }
            try {
                $res = SsoAccounts::provision($person, ['cloud' => true, 'files' => !empty($_POST['files_copy']), 'by' => $by, 'via' => 'migrator']);
            } catch (\Throwable $e) {
                $rows[] = ['email' => $person['email'], 'name' => $person['name'], 'username' => '', 'password' => null, 'logto' => '', 'cloud' => 'błąd: ' . $e->getMessage(), 'job' => null, 'sms' => ''];
                continue;
            }
            $res['name'] = $person['name'];
            $res['sms'] = !empty($_POST['files_sms']) && $res['password'] ? $this->smsCredentials($person['phone'], $res) : '';
            $rows[] = $res;
        }
        $this->audit('sso.migrator_cloud', ['konta' => count($rows), 'pliki' => !empty($_POST['files_copy']),
            'items' => array_map(fn($r) => ['email' => $r['email'], 'logto' => $r['logto'], 'cloud' => $r['cloud'], 'job' => $r['job']], $rows)]);
        $_SESSION[self::K_RESULT] = ['ctx' => 'migrator', 'rows' => $rows];
        return Router::redirect($back . '#pliki');
    }

    /** Osoba po identyfikatorze konta Microsoft 365: najnowsza umowa z tym kontem, inaczej konto SZO z microsoft_id. */
    public static function personByM365Id(string $mid): ?array
    {
        foreach (self::CONTRACT_TYPES as $t) {
            try {
                $row = db_one("SELECT * FROM umowy_{$t} WHERE m365_user_id=? AND email<>'' ORDER BY id DESC LIMIT 1", [$mid]);
            } catch (\Throwable $e) { $row = null; }
            if ($row) return self::personFromContract($row);
        }
        $u = db_one("SELECT id, email, name, phone_number, m365_login FROM users WHERE microsoft_id=?", [$mid]);
        if (!$u) return null;
        return ['email' => strtolower((string)$u['email']), 'name' => (string)$u['name'], 'login' => (string)($u['m365_login'] ?? ''),
                'm365' => (string)($u['m365_login'] ?? '') ?: $mid, 'user_id' => (int)$u['id'], 'phone' => (string)($u['phone_number'] ?? '')];
    }

    // ── Logowanie do SZO przez Logto (OpenID Connect) ────────────────────────────────────────

    /** GET /sso/logowanie?redirect= — przekierowanie na stronę logowania Logto. */
    public function loginStart(): ?string
    {
        $raw = (string)($_GET['redirect'] ?? '');
        $redirect = ($raw !== '' && str_starts_with($raw, APP_URL . '/')) ? $raw : '';
        if (current_user()) return Router::redirect($redirect !== '' ? $redirect : auth_default_landing());
        if (!LogtoOidc::enabled()) return $this->loginFail('Logowanie jednokrotne nie jest jeszcze włączone. Zaloguj się e-mailem i hasłem.');
        try {
            return Router::redirect(LogtoOidc::authUrl($redirect, strtolower(trim((string)($_GET['hint'] ?? '')))));
        } catch (\Throwable $e) {
            error_log('[sso] logowanie Logto — start: ' . $e->getMessage());
            return $this->loginFail('Serwer logowania jednokrotnego nie odpowiada. Spróbuj za chwilę albo zaloguj się e-mailem i hasłem.');
        }
    }

    /** GET /sso/powrot — Redirect URI aplikacji SZO w Logto: konto SZO po identyfikatorze Logto albo potwierdzonym e-mailu. */
    public function loginCallback(): ?string
    {
        // Sesja MUSI ruszyć przed odczytem state/PKCE z $_SESSION (LogtoOidc::callback) i przed zapisem komunikatu błędu (loginFail).
        // Bez tego powrót z Logto widział pustą sesję, odrzucał logowanie i odsyłał na ekran logowania bez żadnego komunikatu.
        auth_start();
        $root = dirname(__DIR__, 3);
        require_once $root . '/includes/approval.php';        // log_auth_action
        require_once $root . '/includes/auth_security.php';   // authlog_write
        require_once $root . '/modules/user_merge/lib/userMergeResolve.php';
        if (!LogtoOidc::enabled()) return $this->loginFail('Logowanie jednokrotne nie jest włączone.');
        try {
            $c = LogtoOidc::callback($_GET);
        } catch (\Throwable $e) {
            error_log('[sso] logowanie Logto — powrót: ' . $e->getMessage());
            if (($_GET['error'] ?? '') === 'access_denied') return $this->loginFail('Logowanie zostało przerwane. Spróbuj ponownie.');
            return $this->loginFail('Nie udało się zalogować przez logowanie jednokrotne. Spróbuj ponownie albo zaloguj się e-mailem i hasłem.');
        }

        // Konto SZO: najpierw powiązanie z Logto (sso_accounts.logto_id), potem potwierdzony e-mail z Logto (i dowiązanie).
        $acc = SsoAccounts::byLogtoId($c['sub']);
        $email = $acc ? (string)$acc['email'] : '';
        if ($email === '' && $c['email'] !== '' && $c['email_verified']) {
            if (!db_one("SELECT id FROM users WHERE LOWER(email)=?", [$c['email']])) {   // nie zakładamy powiązań dla obcych adresów
                authlog_write(null, 'login_fail', $c['email'], 'Logto: brak konta w SZO');
                return $this->loginFail('Nie ma konta w SZO z adresem ' . $c['email'] . '. Napisz do Helpdesku IT.', $c['redirect']);
            }
            $email = SsoAccounts::linkFromLogto(['id' => $c['sub'], 'primaryEmail' => $c['email'], 'username' => $c['username'], 'name' => $c['name']]);
        }
        if ($email === '') {
            authlog_write(null, 'login_fail', $c['email'], 'Logto: konto bez powiązania z SZO (' . $c['sub'] . ')');
            return $this->loginFail('Twoje konto logowania jednokrotnego nie jest połączone z kontem w SZO' . ($c['email'] !== '' ? ' (' . $c['email'] . ')' : '') . '. Zaloguj się e-mailem i hasłem albo napisz do Helpdesku IT.', $c['redirect']);
        }
        $user = userMergeFollow(db_one("SELECT * FROM users WHERE LOWER(email)=?", [$email]) ?: null);
        if (!$user) {
            authlog_write(null, 'login_fail', $email, 'Logto: brak konta w SZO');
            return $this->loginFail('Nie ma konta w SZO z adresem ' . $email . '. Napisz do Helpdesku IT.', $c['redirect']);
        }
        $uid = (int)$user['id'];
        if (empty($user['is_active'])) return $this->loginFail('Konto zostało dezaktywowane. Jeśli zawiesiliśmy je za brak logowania, odblokujesz je sam(a) na stronie ' . rtrim(APP_URL, '/') . '/dostep. W innym przypadku napisz do Helpdesku IT.', $c['redirect']);
        // Panel dydaktyka TI (2026-11-14 „pozwól już na jednokrotne albo logowanie kursanta”): logowanie jednokrotne ze strony
        // ti.feer.org.pl wraca na mostek karty30/ti/dydaktyk/sso_enter.php. Sesji SZO tu nie zakładamy, bo konta dydaktyk_ti
        // nie mają wstępu do SZO. Mostek dostaje jednorazowy znacznik z id konta i otwiera sesję panelu po obowiązkowym kodzie TOTP.
        if (self::isTiBridge($c['redirect'])) {
            // 2026-12-05 „administratorzy też mogą przez SSO”: ten sam wyłącznik co w SZO (sso_admin_login, /ssoadmin);
            // w panelu TI i tak obowiązuje kod TOTP (sso_enter.php → totp_gate.php).
            if (account_is_office_only($user) && SsoConfig::get('sso_admin_login', '1') === '0') return Router::redirect(APP_URL . self::TI_BRIDGE . '?blad=admin');
            try { SsoAccounts::touchSignIn($c['sub']); } catch (\Throwable $e) {}
            authlog_write($uid, 'login', (string)$user['email'], 'Logowanie jednokrotne (Logto): panel dydaktyka TI');
            $_SESSION['sso_dyd'] = ['uid' => $uid, 'at' => time()];
            return Router::redirect(APP_URL . self::TI_BRIDGE);
        }
        if (account_is_ti_panel_only($user)) {
            authlog_write($uid, 'login_blocked_ti_panel', (string)$user['email'], 'Logto: konto panelu dydaktyka TI');
            return $this->loginFail('To konto działa wyłącznie w panelu dydaktyka TI — zaloguj się pod adresem karty30/ti/dydaktyk/.');
        }
        // Administratorzy @feer.org.pl: od 2026-11-15 mogą logować się też przez Logto (polecenie „włącz adminom możliwość SSO już bez MS”).
        // Wyłącznik: sso_admin_login = '0' (/ssoadmin). Dalej obowiązują: bramka WebAuthn (konta z flagą webauthn_required), 2FA konta i ograniczenie IP panelu admina.
        if (account_is_office_only($user) && SsoConfig::get('sso_admin_login', '1') === '0') {
            authlog_write($uid, 'login_blocked_office', (string)$user['email'], 'Logto: konto administratora — wymagane logowanie przez Microsoft 365');
            return $this->loginFail('Konto administratora @feer.org.pl loguje się wyłącznie przez Microsoft 365 (Office).');
        }
        $crmOnly = ($user['role'] ?? '') === 'crm_user';
        if (!$crmOnly) { try { $crmOnly = !empty(db_one("SELECT crm_only FROM roles WHERE name=?", [(string)$user['role']])['crm_only']); } catch (\Throwable $e) {} }
        if ($crmOnly && empty($user['cpc_code'])) {
            return $this->loginFail('Twoje konto wymaga aktywacji kodu IKA przed pierwszym logowaniem. Skontaktuj się z administratorem.');
        }

        $target = auth_login_landing($user, $c['redirect']);
        $endUrl = LogtoOidc::endSessionUrl($c['id_token']);
        try { SsoAccounts::touchSignIn($c['sub']); } catch (\Throwable $e) {}

        // Logowanie dwuetapowe SZO (TOTP/SMS) — jak przy haśle (dotyczy też administratorów, gdy sso_admin_login nie jest wyłączone).
        if (!empty($user['twofa_method'])) {
            $_SESSION['2fa_uid']      = $uid;
            $_SESSION['2fa_method']   = $user['twofa_method'];
            $_SESSION['2fa_phone']    = $user['twofa_phone'] ?? '';
            $_SESSION['2fa_attempts'] = 0;
            if ($endUrl !== '') $_SESSION['logto_logout'] = $endUrl;
            if ($user['twofa_method'] === 'sms' && !empty($user['twofa_phone'])) {
                try {
                    require_once $root . '/includes/sms.php';
                    $otp = sms_generate_otp($user['twofa_phone'], $uid);
                    sms_send_with_fallback($user['twofa_phone'], "Kod 2FA: {$otp} (ważny 5 min)", $user['email'] ?? '', 'twofa_code');
                    $_SESSION['2fa_sms_sent'] = true;
                } catch (\Throwable $e) {}
            }
            return Router::redirect(APP_URL . '/auth/2fa.php?redirect=' . urlencode($target));
        }

        log_auth_action($uid, 'login_logto', 'Logowanie jednokrotne (Logto): ' . $user['email']);
        authlog_write($uid, 'login', (string)$user['email'], 'Logowanie jednokrotne (Logto)');
        if ($endUrl !== '') $_SESSION['logto_logout'] = $endUrl;   // auth/logout.php kończy też sesję w Logto
        require_once $root . '/includes/webauthn.php';
        if (webauthn_login_gate($user, $target)) exit;
        login_user($user);
        return Router::redirect($target);
    }

    /** Mostek panelu dydaktyka TI: logowanie jednokrotne z ti.feer.org.pl (karty30/ti/dydaktyk/sso_enter.php). */
    public const TI_BRIDGE = '/karty30/ti/dydaktyk/sso_enter.php';

    private static function isTiBridge(string $redirect): bool
    {
        return $redirect !== '' && strtok($redirect, '?') === APP_URL . self::TI_BRIDGE;
    }

    /**
     * Błąd logowania przez Logto — komunikat na zwykłym ekranie logowania (auth/login.php czyta login_notice_error).
     * Gdy logowanie zaczęło się w panelu dydaktyka TI, wracamy na mostek, a on na stronę logowania TI z kodem błędu.
     */
    private function loginFail(string $msg, string $redirect = ''): ?string
    {
        if (self::isTiBridge($redirect)) return Router::redirect(APP_URL . self::TI_BRIDGE . '?blad=konto');
        $_SESSION['login_notice_error'] = $msg;
        return Router::redirect(APP_URL . '/auth/login.php');
    }

    // ── Użytkownik (Tożsamość → Logowanie jednokrotne) ───────────────────────────────────────

    /**
     * GET /sso/start — prośba po zalogowaniu: załóż konto logowania jednokrotnego i w chmurze (Nextcloud).
     * Gdy prośba jest wyłączona albo nie da się założyć konta samemu — od razu dalej ($next). Po założeniu konta
     * ta sama strona pokazuje „Gotowe” (login, link do chmury) i przycisk „Przejdź dalej”.
     */
    public function prompt(): ?string
    {
        $_SESSION[SSO_PROMPT_K_CHECKED] = 1;
        $next = ssoPromptSafeNext((string)($_GET['next'] ?? ''));
        $me   = current_user();
        $db   = db_one("SELECT id, email, name, first_name, m365_login FROM users WHERE id=?", [(int)$me['id']]) ?: [];
        $flash = function_exists('flash_get') ? flash_get() : null;
        require_once dirname(__DIR__, 3) . '/includes/permissions.php';   // panel_volunteer_shell — strona startowa Panelu albo SZO
        $home = function_exists('panel_volunteer_shell') && panel_volunteer_shell($me) ? APP_URL . '/panel/index.php' : APP_URL . '/index.php';
        $cont = $next !== '' ? $next : $home;
        if (!SsoConfig::selfEnabled() || !SsoConfig::logtoConfigured()) {
            if ($flash) flash_set($flash['type'], $flash['msg']);
            return Router::redirect($cont);
        }
        $email = strtolower((string)($db['email'] ?? ''));
        return Router::view(self::VIEW . 'loginPrompt.php', [
            'me'    => $db,
            'email' => $email,
            'need'  => ssoPromptNeed($email),
            'acc'   => $email !== '' ? SsoAccounts::get($email) : null,
            'cloud' => ssoPromptWantsCloud(),
            'next'  => $next,
            'cont'  => $cont,
            'flash' => $flash,
        ]);
    }

    /** Dokąd wrócić po formularzu: ekran po zalogowaniu (/sso/start), strona migracji poczty albo Tożsamość. */
    private function selfBack(): string
    {
        $from = (string)($_POST['from'] ?? '');
        if ($from === 'start') {
            $pnext = ssoPromptSafeNext((string)($_POST['next'] ?? ''));
            return rtrim(APP_URL, '/') . SSO_PROMPT_PATH . ($pnext !== '' ? '?next=' . rawurlencode($pnext) : '');
        }
        if ($from === 'migracja') return rtrim(APP_URL, '/') . '/migracjapoczty#hSso';
        return APP_URL . '/tozsamosc/index.php#sso';
    }

    public function selfCreate(): ?string
    {
        // z ekranu prośby po zalogowaniu (/sso/start) wracamy tam — ze ścieżką dalszą; ze strony migracji poczty — na nią; w innym razie do Tożsamości
        $fromPrompt = ($_POST['from'] ?? '') === 'start';
        $back = $this->selfBack();
        if (!SsoConfig::selfEnabled() || !SsoConfig::logtoConfigured()) return $this->flashGlobal($back, 'warning', 'Konta logowania jednokrotnego zakłada teraz tylko administrator. Napisz do Helpdesku IT.');
        $me = current_user();
        $db = db_one("SELECT id, email, name, m365_login FROM users WHERE id=?", [(int)$me['id']]);
        $pass = $this->newPasswordFromPost($back);
        if ($pass === null) return Router::redirect($back);
        try {
            $res = SsoAccounts::provision(
                ['email' => (string)$db['email'], 'name' => (string)$db['name'], 'login' => (string)($db['m365_login'] ?? ''), 'user_id' => (int)$db['id']],
                ['password' => $pass, 'cloud' => SsoConfig::cloudSelf() && SsoConfig::cloudConfigured(), 'files' => false, 'by' => (string)$db['email'], 'via' => 'self']
            );
        } catch (\Throwable $e) {
            if ($fromPrompt) {   // ekran po zalogowaniu: bez technicznych szczegółów — te idą do dziennika
                error_log('[sso] prośba po zalogowaniu, ' . (string)$db['email'] . ': ' . $e->getMessage());
                return $this->flashGlobal($back, 'danger', 'Nie udało się teraz założyć konta. Spróbuj za kilka minut, a jeśli dalej nie działa, napisz do Helpdesku IT.');
            }
            return $this->flashGlobal($back, 'danger', $e->getMessage());
        }
        if (function_exists('log_user_action')) { try { log_user_action((int)$db['id'], (int)$db['id'], 'sso_create', 'Konto logowania jednokrotnego: ' . $res['username']); } catch (\Throwable $e) {} }
        $msg = $res['logto'] === 'created'
            ? 'Gotowe, masz konto logowania jednokrotnego. Login: ' . $res['username'] . ' albo Twój adres e-mail.'
            : 'Konto logowania jednokrotnego już miałeś(-aś). Połączyliśmy je z SZO i ustawiliśmy nowe hasło.';
        if (in_array($res['cloud'], ['created', 'linked', 'synced'], true)) $msg .= ' W chmurze plików działa to samo hasło.';
        elseif (str_starts_with($res['cloud'], 'błąd')) $msg .= ' Konta w chmurze nie udało się przygotować. Administrator już o tym wie.';
        return $this->flashGlobal($back, 'success', $msg);
    }

    public function selfPassword(): ?string
    {
        $back = $this->selfBack();
        $me = current_user();
        $db = db_one("SELECT id, email FROM users WHERE id=?", [(int)$me['id']]);
        $pass = $this->newPasswordFromPost($back);
        if ($pass === null) return Router::redirect($back);
        try {
            $res = SsoAccounts::setPassword((string)$db['email'], $pass, (string)$db['email']);
        } catch (\Throwable $e) {
            return $this->flashGlobal($back, 'danger', $e->getMessage());
        }
        require_once dirname(__DIR__, 2) . '/nowe_haslo/lib/NoweHasloInitial.php';
        NoweHasloInitial::clear('sso', (string)$res['email']);   // własne hasło — już nie startowe
        if (function_exists('log_user_action')) { try { log_user_action((int)$db['id'], (int)$db['id'], 'sso_password', 'Nowe hasło logowania jednokrotnego'); } catch (\Throwable $e) {} }
        $msg = 'Zmieniliśmy hasło logowania jednokrotnego.';
        if (in_array($res['cloud'], ['linked', 'synced'], true)) $msg .= ' W chmurze plików też działa już nowe hasło.';
        elseif (str_starts_with($res['cloud'], 'błąd')) $msg .= ' W chmurze plików zostało stare hasło, bo zmiana się nie udała (' . mb_substr($res['cloud'], 6) . ').';
        return $this->flashGlobal($back, 'success', $msg);
    }

    /**
     * Samoobsługa konta logowania jednokrotnego z Tożsamości (POST /sso/moje, pole „op”). Logika: SsoSelfService.
     * Kody zapasowe trafiają do sesji i widok pokazuje je raz (klucz sso_self_codes).
     */
    public function selfManage(): ?string
    {
        require_once __DIR__ . '/SsoSelfService.php';
        $back = APP_URL . '/tozsamosc/index.php#sso';
        $id = SsoSelfService::myId();
        if ($id === '') return $this->flashGlobal($back, 'danger', 'Nie masz konta logowania jednokrotnego.');
        $op  = (string)($_POST['op'] ?? '');
        $ref = (string)($_POST['ref'] ?? '');
        $me  = current_user();
        if (str_starts_with($op, 'pk_')) return $this->selfPasskey($id, $op, (int)$me['id']);
        try {
            $msg = match ($op) {
                'name'          => (SsoSelfService::setName($id, (string)($_POST['name'] ?? '')) ?? 'Zapisaliśmy imię i nazwisko.'),
                'totp_start'    => (SsoSelfService::totpStart() ?? ''),
                'totp_cancel'   => (SsoSelfService::totpCancel() ?? ''),
                'totp_confirm'  => (SsoSelfService::totpConfirm($id, (string)($_POST['code'] ?? '')) ?? 'Dodaliśmy aplikację uwierzytelniającą. Przy logowaniu poda Ci kod.'),
                'backup'        => (function () use ($id) {
                                       SsoSelfService::verifyPassword($id, (string)($_POST['password'] ?? ''));
                                       $_SESSION['sso_self_codes'] = SsoSelfService::backupCodes($id);
                                       return 'Masz nowe kody zapasowe. Zapisz je teraz, bo więcej ich nie pokażemy.';
                                   })(),
                'mfa_delete'    => (function () use ($id, $ref) {
                                       SsoSelfService::verifyPassword($id, (string)($_POST['password'] ?? ''));
                                       SsoSelfService::mfaDelete($id, $ref);
                                       return 'Usunęliśmy metodę weryfikacji.';
                                   })(),
                'session_delete' => (SsoSelfService::sessionDelete($id, $ref) ?? 'Wylogowaliśmy to urządzenie.'),
                'grant_delete'   => (SsoSelfService::grantDelete($id, $ref) ?? 'Aplikacja nie ma już dostępu. Przy następnym wejściu zapyta o zgodę.'),
                'trusted_delete' => (SsoSelfService::trustedDelete($id, $ref) ?? 'Urządzenie nie jest już zaufane. Następnym razem zapytamy o drugi składnik.'),
                default          => throw new \RuntimeException('Nieznana czynność.'),
            };
        } catch (\Throwable $e) {
            return $this->flashGlobal($back, 'danger', $e->getMessage());
        }
        if ($op !== 'totp_start' && $op !== 'totp_cancel' && function_exists('log_user_action')) {
            try { log_user_action((int)$me['id'], (int)$me['id'], 'sso_self_' . $op, 'Samoobsługa logowania jednokrotnego: ' . $op); } catch (\Throwable $e) {}
        }
        if ($msg === '') return Router::redirect($back);
        return $this->flashGlobal($back, 'success', $msg);
    }

    /** Klucz dostępu: odpowiedzi JSON dla skryptu w userSection.php (pk_start → opcje, pk_finish → zapis, pk_cancel). */
    private function selfPasskey(string $id, string $op, int $uid): ?string
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            if ($op === 'pk_start') {
                $out = ['ok' => true, 'options' => SsoSelfService::passkeyStart($id, (string)($_POST['password'] ?? ''))];
            } elseif ($op === 'pk_finish') {
                $cred = json_decode((string)($_POST['credential'] ?? ''), true);
                if (!is_array($cred) || empty($cred['id']) || empty($cred['response'])) throw new \RuntimeException('Przeglądarka nie zwróciła klucza.');
                SsoSelfService::passkeyFinish($id, $cred, (string)($_POST['name'] ?? ''));
                if (function_exists('log_user_action')) { try { log_user_action($uid, $uid, 'sso_self_passkey', 'Samoobsługa logowania jednokrotnego: nowy klucz dostępu'); } catch (\Throwable $e) {} }
                flash_set('success', 'Dodaliśmy klucz dostępu. Przy logowaniu możesz go użyć zamiast kodu.');
                $out = ['ok' => true];
            } else {
                SsoSelfService::passkeyCancel();
                $out = ['ok' => true];
            }
        } catch (\Throwable $e) {
            $out = ['ok' => false, 'error' => $e->getMessage()];
        }
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return null;
    }

    /** Hasło z formularza: dwa razy to samo, min. 8 znaków. null = błąd (komunikat już ustawiony). */
    private function newPasswordFromPost(string $back): ?string
    {
        $p1 = (string)($_POST['password'] ?? '');
        $p2 = (string)($_POST['password2'] ?? '');
        if ($p1 === '' || $p1 !== $p2) { flash_set('danger', 'Hasła się różnią. Wpisz to samo hasło w obu polach.'); return null; }
        if (mb_strlen($p1) < 10) { flash_set('danger', 'Hasło musi mieć co najmniej 10 znaków.'); return null; }
        if (mb_strlen($p1) > 128) { flash_set('danger', 'Hasło może mieć najwyżej 128 znaków.'); return null; }
        return $p1;
    }

    // ── Pomocnicze ─────────────────────────────────────────────────────────────────────────

    private function smsCredentials(string $phone, array $res): string
    {
        if ($phone === '') return 'brak numeru';
        try {
            require_once dirname(__DIR__, 3) . '/includes/sms.php';
            if (!sms_channel_ready()) return 'brak dostawcy SMS';
            $cloudOnly = ($res['logto'] ?? '') === 'pominięte';   // Logto nieskonfigurowane — samo konto w chmurze
            $cloudUid = (string)($res['cloud_uid'] ?? '');   // login w chmurze (imie.nazwisko) różni się od nazwy w Logto („_” zamiast kropki)
            $msg = sms_ascii(SsoConfig::smsPrefix() . ($cloudOnly ? ': chmura plikow' : ': logowanie jednokrotne') . '. Login: ' . $res['username']
                . (!$cloudOnly && $cloudUid !== '' && $cloudUid !== $res['username'] ? ' (w chmurze: ' . $cloudUid . ')' : '') . ' Haslo: ' . $res['password']
                . ' Haslo obowiazuje od ' . date('d.m.y H:i:s') . '. Strona: ' . preg_replace('~^https://~', '', $cloudOnly ? SsoConfig::cloudUrl() : SsoConfig::logtoUrl()));
            // Zawsze ręczna akcja administratora: wychodzi od razu, także w ciszy nocnej (22–7). Bez tego SMS z hasłem czekałby
            // do rana w sms_deferred otwartym tekstem, a tu widniałoby „wysłano” (zob. PocztaStud::sendLoginData).
            $GLOBALS['__sms_quiet_bypass'] = true;
            $prov = sms_send($phone, $msg, 'access_data');
            return $prov !== '' && $prov !== 'odlozony' ? 'wysłano' : 'nie wyszedł';
        } catch (\Throwable $e) {
            return 'błąd SMS';
        } finally {
            unset($GLOBALS['__sms_quiet_bypass']);
        }
    }

    private function audit(string $action, array $data): void
    {
        try {
            if (!function_exists('audit_log')) require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php';
            audit_log($action, $data);
        } catch (\Throwable $e) { error_log('[sso] audit: ' . $e->getMessage()); }
    }

    private function take(string $k): mixed
    {
        $v = $_SESSION[$k] ?? null;
        unset($_SESSION[$k]);
        return $v;
    }

    private function flash(string $url, string $type, string $msg): ?string
    {
        $_SESSION[self::K_FLASH] = ['type' => $type, 'msg' => $msg];
        return Router::redirect($url);
    }

    /** Komunikat w zwykłym mechanizmie SZO (flash_set) — dla stron Tożsamości. */
    private function flashGlobal(string $url, string $type, string $msg): ?string
    {
        flash_set($type, $msg);
        return Router::redirect($url);
    }

    /** Wynik z hasłami do pokazania raz (karta osoby: ctx „typ:id”, migrator: „migrator”). */
    public static function takeResult(string $ctx): ?array
    {
        $r = $_SESSION[self::K_RESULT] ?? null;
        if (!is_array($r) || ($r['ctx'] ?? '') !== $ctx) return null;
        unset($_SESSION[self::K_RESULT]);
        return $r['rows'];
    }
}
