<?php
declare(strict_types=1);

/**
 * modules/nowe_haslo/lib/NoweHasloBiurko.php — konto Microsoft 365 (Office) z biurka (biurko.feer.org.pl, polecenie 2026-11-30:
 * „to ma działać głównie z pozycji biurka”). Endpoint: api/internal/biurko_m365.php; strona biurka: docker/biurko/m365.php.
 *
 * Dwa zabezpieczenia naraz:
 *  1) nagłówek X-Internal-Key = ustawienie SZO biurko_m365_key (OSOBNY klucz, nie roundcube_signature_key — ten mają też
 *     chmura i Roundcube, a tu zmieniamy hasła; ustawia go cli/biurko_m365_key.php);
 *  2) token dostępu Logto osoby zalogowanej na biurku (Authorization: Bearer …) — SZO sam pyta Logto (/oidc/me), kim jest
 *     osoba. Adres e-mail bierzemy z odpowiedzi Logto, nigdy z żądania, więc samym kluczem nie zmieni się cudzego hasła.
 *     Token żyje około godziny: po tym czasie biurko prosi o ponowne zalogowanie (świeże potwierdzenie przed zmianą hasła).
 *
 * action=status → {ok, login, enabled, licensed, admin, phone, note} (bez zmian);
 * action=change (POST, mode own|random, password, password2) → {ok, msg} albo {ok:false, error}. Logika: NoweHaslo::change('m365').
 * Testy: $userinfo = fn(string $token): ?array (atrapa Logto).
 */
require_once dirname(__DIR__) . '/logic/NoweHaslo.php';

final class NoweHasloBiurko
{
    public static ?\Closure $userinfo = null;

    /** @return array{0:int,1:array} kod HTTP i odpowiedź JSON */
    public static function handle(string $key, string $bearer, string $action, array $in): array
    {
        $want = org_setting('biurko_m365_key');
        if (strlen($want) < 32 || $key === '' || !hash_equals($want, $key)) return [403, ['ok' => false, 'error' => 'forbidden']];
        $info = $bearer !== '' ? self::userinfo($bearer) : null;
        $email = strtolower(trim((string)($info['email'] ?? '')));
        if ($email === '') return [401, ['ok' => false, 'error' => 'Sesja logowania wygasła. Zaloguj się na biurku jeszcze raz.', 'relogin' => true]];
        $u = db_one("SELECT id, name, email, alt_email, phone_number, microsoft_id, m365_login FROM users WHERE LOWER(email)=? AND is_active=1 LIMIT 1", [$email]);
        if (!$u) return [404, ['ok' => false, 'error' => 'Nie znaleźliśmy Twojego konta w SZO. Napisz do Helpdesku IT.']];
        $p = NoweHasloAuth::personForUser($u, 'biurko');

        if ($action === 'status') {
            $out = ['ok' => true, 'note' => NoweHaslo::M365_NOTE, 'phone' => $p['phone'] !== '', 'admin' => NoweHasloM365::adminOnly($p),
                    'login' => '', 'enabled' => null, 'licensed' => null, 'error' => ''];
            if ($out['admin']) { $out['error'] = NoweHaslo::M365_ADMIN; return [200, $out]; }
            try {
                $acc = NoweHasloM365::find($p);
                $out['login'] = $acc['upn']; $out['enabled'] = $acc['enabled']; $out['licensed'] = $acc['licensed'];
                if (!$acc['enabled']) $out['canActivate'] = $acc['contract'] !== null && m365_should_be_active($acc['contract']);
            } catch (\RuntimeException $e) {
                $out['error'] = $e->getMessage();
            }
            return [200, $out];
        }
        if ($action === 'change') {
            try {
                $msg = NoweHaslo::change($p, 'm365', (string)($in['mode'] ?? ''), (string)($in['password'] ?? ''), (string)($in['password2'] ?? ''),
                                         'biurko: ' . $email, 'logowanie jednokrotne na biurku (token Logto)');
                return [200, ['ok' => true, 'msg' => $msg]];
            } catch (\RuntimeException $e) {
                try {
                    if (!function_exists('audit_log')) require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php';
                    audit_log('nowehaslo.failed', ['target' => 'm365', 'mode' => (string)($in['mode'] ?? ''), 'error' => $e->getMessage(), 'who' => $email, 'via' => 'biurko']);
                } catch (\Throwable $e2) {}
                return [200, ['ok' => false, 'error' => $e->getMessage()]];
            }
        }
        return [400, ['ok' => false, 'error' => 'action']];
    }

    /** Kim jest właściciel tokenu: Logto GET /oidc/me. null = token nieważny albo Logto nie odpowiada. */
    private static function userinfo(string $token): ?array
    {
        if (self::$userinfo) return (self::$userinfo)($token);
        $ch = curl_init(SsoConfig::logtoUrl() . '/oidc/me');
        curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
                                CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 15]);
        $raw = (string)curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        if ($http !== 200) { if ($http !== 401) error_log('[biurko_m365] Logto /oidc/me HTTP ' . $http); return null; }
        $j = json_decode($raw, true);
        return is_array($j) && !empty($j['sub']) ? $j : null;
    }
}
