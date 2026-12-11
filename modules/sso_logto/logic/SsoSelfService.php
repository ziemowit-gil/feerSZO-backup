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
 *   Zabezpieczenie: kody zapasowe i usunięcie metody weryfikacji wymagają hasła logowania jednokrotnego
 *            (POST /password/verify), najwyżej 5 błędnych prób na 15 minut w sesji.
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
