<?php
declare(strict_types=1);

/**
 * modules/cloudDav/lib/DavPrompt.php — okienko „Podepnij kalendarz z chmury w dPoczcie” po zalogowaniu (2026-12-04).
 *
 * Pokazuje się raz na sesję osobie, która ma konto w chmurze (sso_accounts.cloud_uid), a nie podpięła jeszcze kalendarza
 * w dPoczcie. Za podpięty uznajemy kalendarz po udanym połączeniu „Kalendarz w poczcie dPoczta” na /kalendarz-kontakty
 * (CloudDavController::poll) albo gdy osoba kliknie „Mam już podpięty” (POST /kalendarz-kontakty/podpiete).
 * Wyświetla je includes/dav_connect_prompt.php ze wspólnej stopki.
 */
final class DavPrompt
{
    public const SESSION_FLAG = 'dav_prompt_shown';

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        db()->exec("CREATE TABLE IF NOT EXISTS cloud_dav_prompt (
            user_id      INTEGER PRIMARY KEY,
            dpoczta_at   TEXT,
            dismissed_at TEXT
        )");
        // any_at: udane połączenie z chmurą na /kalendarz-kontakty dla dowolnego urządzenia (bramka CRM „Połącz poświadczenia”, 2026-12-04)
        $cols = array_column(db_all("PRAGMA table_info(cloud_dav_prompt)"), 'name');
        if (!in_array('any_at', $cols, true)) db()->exec("ALTER TABLE cloud_dav_prompt ADD COLUMN any_at TEXT");
    }

    /** Udane połączenie z chmurą (dowolne urządzenie). */
    public static function markAny(int $uid): void
    {
        self::migrate();
        db()->prepare("INSERT INTO cloud_dav_prompt (user_id, any_at) VALUES (?, datetime('now','localtime'))
                       ON CONFLICT(user_id) DO UPDATE SET any_at=excluded.any_at")->execute([$uid]);
    }

    /** Czy osoba ma podpięty kalendarz z chmury (połączenie na /kalendarz-kontakty albo „Mam już podpięty”). */
    public static function connected(int $uid): bool
    {
        self::migrate();
        $r = db_one("SELECT dpoczta_at, dismissed_at, any_at FROM cloud_dav_prompt WHERE user_id=?", [$uid]);
        return $r && ($r['dpoczta_at'] || $r['dismissed_at'] || $r['any_at']);
    }

    public static function markConnected(int $uid): void
    {
        self::migrate();
        db()->prepare("INSERT INTO cloud_dav_prompt (user_id, dpoczta_at) VALUES (?, datetime('now','localtime'))
                       ON CONFLICT(user_id) DO UPDATE SET dpoczta_at=excluded.dpoczta_at")->execute([$uid]);
    }

    public static function dismiss(int $uid): void
    {
        self::migrate();
        db()->prepare("INSERT INTO cloud_dav_prompt (user_id, dismissed_at) VALUES (?, datetime('now','localtime'))
                       ON CONFLICT(user_id) DO UPDATE SET dismissed_at=excluded.dismissed_at")->execute([$uid]);
    }

    /** Czy pokazać okienko teraz (i oznacz w sesji, że już było). */
    public static function shouldShow(): bool
    {
        if (!empty($_SESSION[self::SESSION_FLAG])) return false;
        if (str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), 'kalendarz-kontakty')) return false;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return false;
        $me = function_exists('current_user') ? current_user() : null;
        $uid = (int)($me['id'] ?? 0);
        if (!$uid) return false;
        try {
            self::migrate();
            $row = db_one("SELECT dpoczta_at, dismissed_at FROM cloud_dav_prompt WHERE user_id=?", [$uid]);
            if ($row && ($row['dpoczta_at'] || $row['dismissed_at'])) { $_SESSION[self::SESSION_FLAG] = 1; return false; }
            require_once dirname(__DIR__, 2) . '/sso_logto/logic/SsoAccounts.php';
            if (!class_exists('SsoConfig') || !SsoConfig::cloudConfigured()) return false;
            $u = db_one("SELECT email FROM users WHERE id=?", [$uid]);
            $email = strtolower(trim((string)($u['email'] ?? '')));
            $acc = $email !== '' ? SsoAccounts::get($email) : null;
            if (trim((string)($acc['cloud_uid'] ?? '')) === '') { $_SESSION[self::SESSION_FLAG] = 1; return false; }
        } catch (\Throwable $e) {
            return false;
        }
        $_SESSION[self::SESSION_FLAG] = 1;
        return true;
    }
}
