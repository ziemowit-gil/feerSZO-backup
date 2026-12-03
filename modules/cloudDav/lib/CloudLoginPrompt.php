<?php
declare(strict_types=1);

/**
 * modules/cloudDav/lib/CloudLoginPrompt.php — okienko „Zaloguj się do chmury” po zalogowaniu do SZO (2026-12-04).
 *
 * Raz na sesję sprawdza w chmurze (API administratora, OCS users/{uid}) konto osoby z sso_accounts.cloud_uid:
 *   - nigdy się nie logowała (lastLogin = 0)                → „first”
 *   - zmieniła hasło w SZO/Logto po ostatnim logowaniu do chmury → „password”
 *   - konto wyłączone albo go nie ma, choć SZO je zna         → „missing”
 * Wtedy pokazuje okienko z logowaniem do chmury i podpowiedzią podpięcia poczty (dPoczta: kalendarz i kontakty).
 * Gdy okienko się pokaże, okienko „Podepnij kalendarz w dPoczcie” (DavPrompt) w tej sesji już nie wyskakuje.
 * Wyświetla je includes/cloud_login_prompt.php ze wspólnej stopki.
 */
final class CloudLoginPrompt
{
    public const SESSION_FLAG = 'cloud_login_prompt_checked';

    /** @return array{reason:string, cloudUrl:string, uid:string}|null */
    public static function check(): ?array
    {
        if (!empty($_SESSION[self::SESSION_FLAG])) return null;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return null;
        if (str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), 'kalendarz-kontakty')) return null;
        $me = function_exists('current_user') ? current_user() : null;
        $uid = (int)($me['id'] ?? 0);
        if (!$uid) return null;
        $_SESSION[self::SESSION_FLAG] = 1;   // jedno sprawdzenie na sesję, także gdy chmura nie odpowie
        try {
            require_once dirname(__DIR__, 2) . '/sso_logto/logic/SsoAccounts.php';
            if (!class_exists('SsoConfig') || !SsoConfig::cloudConfigured()) return null;
            $u = db_one("SELECT email FROM users WHERE id=?", [$uid]);
            $email = strtolower(trim((string)($u['email'] ?? '')));
            $acc = $email !== '' ? SsoAccounts::get($email) : null;
            $cuid = trim((string)($acc['cloud_uid'] ?? ''));
            if ($cuid === '') return null;                       // osoba bez konta w chmurze: nic do logowania
            $info = SsoConfig::cloud()->user($cuid);
            return self::reason($info, (string)($acc['logto_pwd_at'] ?? ''), SsoConfig::cloudUrl(), $cuid);
        } catch (\Throwable $e) {
            error_log('[cloud_login_prompt] ' . $e->getMessage());
            return null;                                         // chmura nie odpowiada: nie straszymy okienkiem
        }
    }

    /** Decyzja na podstawie danych konta z chmury (osobno, żeby dało się ją sprawdzić testem). */
    public static function reason(?array $info, string $pwdAt, string $cloudUrl, string $uid): ?array
    {
        $out = fn(string $r) => ['reason' => $r, 'cloudUrl' => $cloudUrl, 'uid' => $uid];
        if ($info === null || (isset($info['enabled']) && !$info['enabled'])) return $out('missing');
        $last = (int)($info['lastLogin'] ?? 0);                 // milisekundy (Nextcloud), 0 = nigdy
        if ($last <= 0) return $out('first');
        $pwd = $pwdAt !== '' ? strtotime($pwdAt) : false;
        if ($pwd && $pwd * 1000 > $last) return $out('password');
        return null;
    }
}
