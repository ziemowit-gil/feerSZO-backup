<?php
declare(strict_types=1);

/**
 * modules/sso_logto/logic/SsoSelfService.php — samoobsługa konta logowania jednokrotnego (Logto) w Tożsamości.
 *
 * Zamiast odsyłać do Account Center na logto.feer.org.pl, SZO pokazuje i zmienia konto przez Management API
 * (aplikacja Machine-to-machine z SsoConfig::logto()). Konto osoby = sso_accounts.logto_id dla jej e-maila w SZO.
 *
 *   Odczyt:  GET /api/users/{id}, /mfa-verifications, /sessions, /grants, /trusted-devices.
 *   Zmiany:  imię i nazwisko (PATCH /api/users/{id}), aplikacja uwierzytelniająca (sekret generuje SZO, zapis dopiero
 *            po poprawnym kodzie), kody zapasowe (pokazane raz), usunięcie metody weryfikacji, wylogowanie sesji,
 *            odebranie dostępu aplikacji, usunięcie zaufanego urządzenia.
 *   Zabezpieczenie: wystarczy zalogowanie do SZO (polecenie 2026-12-11 „nie wymagaj hasła”). Klucz dostępu Logto zapisuje
 *            dopiero po kodzie e-mailem (Account API wymaga weryfikacji tożsamości). verifyPassword() zostaje nieużywane.
 *
 * Polecenie 2026-12-11: „Zrób self service logto panel w SZO, w ramach Tożsamości, którą uprość”.
 */
require_once dirname(__DIR__) . '/lib/SsoConfig.php';
require_once __DIR__ . '/SsoAccounts.php';
require_once dirname(__DIR__, 3) . '/includes/totp.php';

final class SsoSelfService
{
    public const MFA_LABELS = [
        'Totp' => 'Aplikacja uwierzytelniająca', 'WebAuthn' => 'Klucz dostępu', 'BackupCode' => 'Kody zapasowe',
        'EmailVerificationCode' => 'Kod e-mailem', 'PhoneVerificationCode' => 'Kod SMS',
    ];
    private const TOTP_TTL = 900;     // 15 min na zeskanowanie kodu QR
    private const PWD_MAX  = 5;       // błędne hasła w oknie
    private const PWD_WIN  = 900;

    /** logto_id zalogowanej osoby albo '' (brak konta / Logto nieskonfigurowane). */
    public static function myId(): string
    {
        $me = current_user();
        if (!$me || !SsoConfig::logtoConfigured()) return '';
        $acc = SsoAccounts::get((string)($me['email'] ?? ''));
        return (string)($acc['logto_id'] ?? '');
    }

    /** Stan konta do widoku. Każda część osobno: błąd jednej nie gasi reszty (klucz 'errors'). */
    public static function load(string $id): array
    {
        $api = SsoConfig::logto();
        $out = ['user' => null, 'mfa' => [], 'sessions' => [], 'grants' => [], 'trusted' => [], 'errors' => []];
        $base = '/api/users/' . rawurlencode($id);
        $parts = [
            'user'     => fn() => $api->request('GET', $base),
            'mfa'      => fn() => $api->request('GET', $base . '/mfa-verifications'),
            'sessions' => fn() => (array)($api->request('GET', $base . '/sessions')['sessions'] ?? []),
            'grants'   => fn() => (array)($api->request('GET', $base . '/grants')['grants'] ?? []),
            'trusted'  => fn() => $api->request('GET', $base . '/trusted-devices'),
        ];
        foreach ($parts as $k => $fn) {
            try { $out[$k] = $fn(); } catch (\Throwable $e) { $out['errors'][$k] = $e->getMessage(); }
        }
        usort($out['sessions'], fn($a, $b) => ($b['payload']['loginTs'] ?? 0) <=> ($a['payload']['loginTs'] ?? 0));
        return $out;
    }

    // ── Aplikacja uwierzytelniająca (TOTP) ─────────────────────────────────────────────────

    /** Sekret w trakcie dodawania (sesja PHP) albo null. */
    public static function pendingTotp(): ?string
    {
        $p = $_SESSION['sso_self_totp'] ?? null;
        if (!is_array($p) || ($p['ts'] ?? 0) < time() - self::TOTP_TTL) return null;
        return (string)$p['secret'];
    }

    public static function totpStart(): void
    {
        $_SESSION['sso_self_totp'] = ['secret' => TOTP::generate_secret(), 'ts' => time()];
    }

    public static function totpCancel(): void
    {
        unset($_SESSION['sso_self_totp']);
    }

    public static function totpUri(string $secret, string $label): string
    {
        return TOTP::get_qr_uri($secret, $label, 'FEER SSO');
    }

    /** Zapis w Logto dopiero po poprawnym kodzie z aplikacji (bez tego osoba mogłaby się zablokować). */
    public static function totpConfirm(string $id, string $code): void
    {
        $secret = self::pendingTotp();
        if ($secret === null) throw new \RuntimeException('Minęło za dużo czasu. Zacznij dodawanie aplikacji od nowa.');
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6 || !TOTP::verify($secret, $code)) throw new \RuntimeException('Kod się nie zgadza. Wpisz 6 cyfr, które teraz pokazuje aplikacja.');
        foreach (self::mfaList($id) as $m) {
            if (($m['type'] ?? '') === 'Totp') throw new \RuntimeException('Masz już aplikację uwierzytelniającą. Usuń starą, a potem dodaj nową.');
        }
        SsoConfig::logto()->request('POST', '/api/users/' . rawurlencode($id) . '/mfa-verifications', ['type' => 'Totp', 'secret' => $secret]);
        self::totpCancel();
    }

    // ── Kody zapasowe i usuwanie metod ─────────────────────────────────────────────────────

    /** Nowe kody zapasowe (stare przestają działać). Zwraca kody do pokazania raz. */
    public static function backupCodes(string $id): array
    {
        $api = SsoConfig::logto();
        $base = '/api/users/' . rawurlencode($id) . '/mfa-verifications';
        foreach (self::mfaList($id) as $m) {
            if (($m['type'] ?? '') === 'BackupCode') $api->request('DELETE', $base . '/' . rawurlencode((string)$m['id']));
        }
        $r = $api->request('POST', $base, ['type' => 'BackupCode']);
        return array_values(array_map('strval', (array)($r['codes'] ?? [])));
    }

    public static function mfaDelete(string $id, string $vid): void
    {
        self::assertOwned(array_column(self::mfaList($id), 'id'), $vid);
        SsoConfig::logto()->request('DELETE', '/api/users/' . rawurlencode($id) . '/mfa-verifications/' . rawurlencode($vid));
    }

    // ── Sesje, aplikacje, zaufane urządzenia ───────────────────────────────────────────────

    public static function sessionDelete(string $id, string $sid): void
    {
        $api = SsoConfig::logto();
        $base = '/api/users/' . rawurlencode($id) . '/sessions';
        $own = array_map(fn($s) => (string)($s['payload']['uid'] ?? ''), (array)($api->request('GET', $base)['sessions'] ?? []));
        self::assertOwned($own, $sid);
        $api->request('DELETE', $base . '/' . rawurlencode($sid));
    }

    public static function grantDelete(string $id, string $gid): void
    {
        $api = SsoConfig::logto();
        $base = '/api/users/' . rawurlencode($id) . '/grants';
        self::assertOwned(array_column((array)($api->request('GET', $base)['grants'] ?? []), 'id'), $gid);
        $api->request('DELETE', $base . '/' . rawurlencode($gid));
    }

    public static function trustedDelete(string $id, string $tid): void
    {
        $api = SsoConfig::logto();
        $base = '/api/users/' . rawurlencode($id) . '/trusted-devices';
        self::assertOwned(array_column($api->request('GET', $base), 'id'), $tid);
        $api->request('DELETE', $base . '/' . rawurlencode($tid));
    }

    public static function setName(string $id, string $name): void
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 128) throw new \RuntimeException('Wpisz imię i nazwisko (najwyżej 128 znaków).');
        SsoConfig::logto()->request('PATCH', '/api/users/' . rawurlencode($id), ['name' => $name]);
    }

    // ── Potwierdzenie hasłem ───────────────────────────────────────────────────────────────

    /** Sprawdza hasło logowania jednokrotnego. Rzuca wyjątek z komunikatem dla osoby. */
    public static function verifyPassword(string $id, string $password): void
    {
        $now = time();
        $fails = array_values(array_filter((array)($_SESSION['sso_self_pwd_fails'] ?? []), fn($t) => $t > $now - self::PWD_WIN));
        if (count($fails) >= self::PWD_MAX) throw new \RuntimeException('Za dużo błędnych haseł. Spróbuj za 15 minut.');
        if ($password === '') throw new \RuntimeException('Wpisz hasło logowania jednokrotnego.');
        $api = SsoConfig::logto();
        try {
            $api->request('POST', '/api/users/' . rawurlencode($id) . '/password/verify', ['password' => $password]);
        } catch (LogtoApiException $e) {
            if ($api->lastHttp === 422 || in_array($e->apiCode, ['session.invalid_credentials', 'user.password_not_match'], true)) {
                $fails[] = $now;
                $_SESSION['sso_self_pwd_fails'] = $fails;
                throw new \RuntimeException('Hasło się nie zgadza. Wpisz hasło, którym logujesz się na stronie logowania jednokrotnego.');
            }
            throw $e;
        }
        $_SESSION['sso_self_pwd_fails'] = [];
    }

    // ── Klucz dostępu (WebAuthn) przez Account API ──────────────────────────────────────────
    //
    // Management API nie rejestruje kluczy, więc SZO działa w imieniu osoby: token przez podszycie (POST /api/subject-tokens)
    // i wymianę tokenu w aplikacji SZO (grant token-exchange, w Logto „allowTokenExchange”), potem kod e-mailem
    // /api/verifications/verification-code (+ /verify; rekord weryfikacji = nagłówek logto-verification-id), /api/verifications/web-authn/registration (opcje dla przeglądarki),
    // .../registration/verify i POST /api/my-account/mfa-verifications {type: WebAuthn}. Przeglądarka tworzy klucz na stronie SZO
    // dla rpId Logto, więc Account Center musi mieć adres SZO w webauthnRelatedOrigins (Logto podaje go w /.well-known/webauthn).
    // Konfigurację Logto sprawdza i ustawia passkeySetup() (przycisk administratora i CLI).

    private const PK_TTL = 600;

    /**
     * Krok 1: kod e-mailem na adres konta (Logto wysyła go sam). Potwierdzenie kodem zastępuje hasło (polecenie 2026-12-11
     * „nie wymagaj hasła”; Account API bez rekordu weryfikacji tożsamości nie zapisze klucza). Zwraca zamaskowany adres.
     */
    public static function passkeyCode(string $id): string
    {
        $email = (string)(SsoConfig::logto()->request('GET', '/api/users/' . rawurlencode($id))['primaryEmail'] ?? '');
        if ($email === '') throw new \RuntimeException('Twoje konto logowania jednokrotnego nie ma adresu e-mail. Napisz do Helpdesku IT.');
        $token = self::userToken($id);
        $idf = ['type' => 'email', 'value' => $email];
        $rec = (string)(self::account('POST', '/api/verifications/verification-code', $token, ['identifier' => $idf])['verificationRecordId'] ?? '');
        if ($rec === '') throw new \RuntimeException('Nie udało się wysłać kodu. Spróbuj za chwilę.');
        $_SESSION['sso_self_pk'] = ['id' => $id, 'token' => $token, 'idf' => $idf, 'rec' => $rec, 'tries' => 0, 'ts' => time()];
        return self::maskEmail($email);
    }

    /** Krok 2: kod z e-maila → opcje rejestracji klucza dla navigator.credentials.create(). */
    public static function passkeyStart(string $id, string $code): array
    {
        $pk = $_SESSION['sso_self_pk'] ?? null;
        if (!is_array($pk) || $pk['id'] !== $id || empty($pk['rec']) || $pk['ts'] < time() - self::PK_TTL) throw new \RuntimeException('Minęło za dużo czasu. Zacznij dodawanie klucza od nowa.');
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) < 4) throw new \RuntimeException('Wpisz kod z e-maila.');
        try {
            $v1 = (string)(self::account('POST', '/api/verifications/verification-code/verify', $pk['token'],
                ['identifier' => $pk['idf'], 'verificationId' => $pk['rec'], 'code' => $code])['verificationRecordId'] ?? '');
        } catch (\RuntimeException $e) {
            $_SESSION['sso_self_pk']['tries'] = ++$pk['tries'];
            if ($pk['tries'] >= 5) { unset($_SESSION['sso_self_pk']); throw new \RuntimeException('Za dużo błędnych kodów. Zacznij od nowa, wyślemy nowy kod.'); }
            throw new \RuntimeException('Kod się nie zgadza albo wygasł. Sprawdź e-mail i wpisz najnowszy kod.');
        }
        if ($v1 === '') throw new \RuntimeException('Logowanie jednokrotne nie potwierdziło kodu. Spróbuj ponownie.');
        $reg = self::account('POST', '/api/verifications/web-authn/registration', $pk['token'], [], $v1);
        $v2 = (string)($reg['verificationRecordId'] ?? '');
        if ($v2 === '' || empty($reg['registrationOptions'])) throw new \RuntimeException('Logowanie jednokrotne nie przygotowało rejestracji klucza.');
        $_SESSION['sso_self_pk'] = ['id' => $id, 'token' => $pk['token'], 'v1' => $v1, 'v2' => $v2, 'ts' => time()];
        return (array)$reg['registrationOptions'];
    }

    private static function maskEmail(string $e): string
    {
        [$l, $d] = array_pad(explode('@', $e, 2), 2, '');
        return mb_substr($l, 0, 1) . str_repeat('•', max(2, min(6, mb_strlen($l) - 1))) . '@' . $d;
    }

    /** Zapis klucza: odpowiedź przeglądarki (PublicKeyCredential w JSON, pola base64url) i nazwa urządzenia. */
    public static function passkeyFinish(string $id, array $payload, string $name): void
    {
        $pk = $_SESSION['sso_self_pk'] ?? null;
        unset($_SESSION['sso_self_pk']);
        if (!is_array($pk) || $pk['id'] !== $id || empty($pk['v2']) || $pk['ts'] < time() - self::PK_TTL) throw new \RuntimeException('Minęło za dużo czasu. Zacznij dodawanie klucza od nowa.');
        $payload['type'] = 'WebAuthn';
        $payload['clientExtensionResults'] = (object)($payload['clientExtensionResults'] ?? []);   // JSON: {} zamiast []
        $v2 = (string)(self::account('POST', '/api/verifications/web-authn/registration/verify', $pk['token'],
            ['verificationRecordId' => $pk['v2'], 'payload' => $payload], $pk['v1'])['verificationRecordId'] ?? $pk['v2']);
        $name = trim(mb_substr(preg_replace('/\s+/u', ' ', $name), 0, 64));
        self::account('POST', '/api/my-account/mfa-verifications', $pk['token'],
            ['type' => 'WebAuthn', 'newIdentifierVerificationRecordId' => $v2] + ($name !== '' ? ['name' => $name] : []), $pk['v1']);
    }

    public static function passkeyCancel(): void
    {
        unset($_SESSION['sso_self_pk']);
    }

    /**
     * Stan konfiguracji Logto potrzebnej do kluczy z SZO; z $apply = true dopisuje brakujące (nic nie usuwa).
     * @param list<string> $origins adresy stron SZO z Tożsamością (https://host)
     * @return array{ok:bool, missing:list<string>, changed:list<string>}
     */
    public static function passkeySetup(array $origins, bool $apply = false): array
    {
        $api = SsoConfig::logto();
        $missing = []; $changed = [];
        $ac = $api->request('GET', '/api/account-center');
        $fields = (array)($ac['fields'] ?? []);
        $rel = array_values(array_map('strval', (array)($ac['webauthnRelatedOrigins'] ?? [])));
        $acPatch = [];
        if (empty($ac['enabled'])) { $missing[] = 'Account API wyłączone'; $acPatch['enabled'] = true; }
        if (($fields['mfa'] ?? 'Off') !== 'Edit') { $missing[] = 'Account API: MFA bez edycji'; $fields['mfa'] = 'Edit'; $acPatch['fields'] = $fields; }
        $add = array_values(array_diff($origins, $rel));
        if ($add) { $missing[] = 'adresy SZO dla kluczy: ' . implode(', ', $add); $acPatch['webauthnRelatedOrigins'] = array_values(array_merge($rel, $add)); }
        $appId = SsoConfig::get('sso_szo_app_id');
        $app = $api->request('GET', '/api/applications/' . rawurlencode($appId));
        $ccm = (array)($app['customClientMetadata'] ?? []);
        $needTx = empty($ccm['allowTokenExchange']);
        if ($needTx) $missing[] = 'aplikacja SZO bez wymiany tokenu';
        if ($apply) {
            if ($acPatch) { $api->request('PATCH', '/api/account-center', $acPatch); $changed[] = 'Account Center'; }
            if ($needTx) { $ccm['allowTokenExchange'] = true; $api->request('PATCH', '/api/applications/' . rawurlencode($appId), ['customClientMetadata' => $ccm]); $changed[] = 'wymiana tokenu w aplikacji SZO'; }
        }
        return ['ok' => !$missing, 'missing' => $missing, 'changed' => $changed];
    }

    /** Token dostępu osoby do Account API: podszycie (subject token) + wymiana tokenu w aplikacji SZO. */
    private static function userToken(string $id): string
    {
        $sub = (string)(SsoConfig::logto()->request('POST', '/api/subject-tokens', ['userId' => $id])['subjectToken'] ?? '');
        if ($sub === '') throw new \RuntimeException('Logowanie jednokrotne nie wydało tokenu.');
        $ch = curl_init(SsoConfig::logtoUrl() . '/oidc/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_USERPWD => SsoConfig::get('sso_szo_app_id') . ':' . SsoConfig::szoAppSecret(),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange', 'subject_token' => $sub,
                'subject_token_type' => 'urn:ietf:params:oauth:token-type:access_token', 'scope' => 'openid profile']),
        ]);
        $j = json_decode((string)curl_exec($ch), true);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        if (empty($j['access_token'])) {
            error_log('[sso] wymiana tokenu: HTTP ' . $code . ' ' . json_encode($j));
            throw new \RuntimeException('Dodawanie klucza nie jest jeszcze włączone w logowaniu jednokrotnym. Napisz do Helpdesku IT.');
        }
        return (string)$j['access_token'];
    }

    /** Żądanie do Account API Logto w imieniu osoby. */
    private static function account(string $method, string $path, string $token, array $json = [], string $verification = ''): array
    {
        $h = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'Content-Type: application/json'];
        if ($verification !== '') $h[] = 'logto-verification-id: ' . $verification;
        $ch = curl_init(SsoConfig::logtoUrl() . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => json_encode((object)$json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        $j = json_decode($raw, true);
        if ($code >= 200 && $code < 300) return is_array($j) ? $j : [];
        error_log('[sso] Account API ' . $path . ': HTTP ' . $code . ' ' . mb_substr($raw, 0, 300));
        $c = is_array($j) ? (string)($j['code'] ?? '') : '';
        throw new \RuntimeException(match (true) {
            $c === 'session.invalid_credentials' || $code === 422 && str_contains($path, 'password') => 'Hasło się nie zgadza.',
            str_contains($c, 'webauthn') || str_contains($path, 'web-authn') => 'Logowanie jednokrotne nie przyjęło klucza (' . ($c !== '' ? $c : 'HTTP ' . $code) . '). Spróbuj ponownie albo użyj innego klucza.',
            default => 'Logowanie jednokrotne odrzuciło zmianę (' . ($c !== '' ? $c : 'HTTP ' . $code) . ').',
        });
    }

    // ── Pomocnicze ─────────────────────────────────────────────────────────────────────────

    private static function mfaList(string $id): array
    {
        return SsoConfig::logto()->request('GET', '/api/users/' . rawurlencode($id) . '/mfa-verifications');
    }

    private static function assertOwned(array $ids, string $want): void
    {
        if ($want === '' || !in_array($want, array_map('strval', $ids), true)) throw new \RuntimeException('Nie znaleziono tej pozycji na Twoim koncie. Odśwież stronę.');
    }

    /** „Chrome na macOS” z User-Agenta (wystarczy do rozpoznania urządzenia). */
    public static function uaLabel(?string $ua): string
    {
        $ua = (string)$ua;
        if ($ua === '') return 'Nieznane urządzenie';
        $b = match (true) {
            str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') => 'Opera', str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome', str_contains($ua, 'Safari/') => 'Safari', default => 'Przeglądarka',
        };
        $o = match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS', str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Mac OS X') => 'macOS', str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Linux') => 'Linux', default => '',
        };
        return $b . ($o !== '' ? ' na ' . $o : '');
    }

    /** Data z sekund albo milisekund (Logto miesza oba). */
    public static function date(int|float|string|null $t): string
    {
        if ($t === null || $t === '') return '—';
        $n = is_numeric($t) ? (float)$t : (float)strtotime((string)$t);
        if ($n > 1e11) $n /= 1000;
        return $n > 0 ? date('d.m.Y, H:i', (int)$n) : '—';
    }
}
