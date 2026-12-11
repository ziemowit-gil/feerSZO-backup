<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/lib/TiBbbInstructors.php — prowadzący TI w Greenlight (bbb.feer.org.pl, logowanie Logto).
 *
 * Prowadzący = osoba z SZO wpisana jako prowadzący aktywnej grupy TI albo lekcji od 30 dni wstecz do 90 dni naprzód.
 *   • syncLogtoRole() — agent CRON ti_bbb_logto_roles: nadaje w Logto rolę bbb-prowadzacy kontom o tym samym e-mailu
 *     (tylko dopisuje; odebranie roli robi się ręcznie w konsoli Logto).
 *   • allowed() — api/internal/ti_bbb_greenlight.php: skrypt na serwerze BBB pyta o konta czekające na zatwierdzenie
 *     w Greenlight, SZO odpowiada, które z nich to prowadzący (te Greenlight zatwierdza sam).
 * Klucz serwera BBB: ustawienie ti_bbb_gl_key (cli/tiBbbGreenlightKey.php).
 */
final class TiBbbInstructors
{
    public const ROLE = 'bbb-prowadzacy';

    /** E-maile (małe litery) aktywnych prowadzących TI. */
    public static function emails(): array
    {
        $rows = db_all(
            "SELECT DISTINCT LOWER(TRIM(u.email)) AS email FROM users u
             WHERE TRIM(COALESCE(u.email,'')) != '' AND u.id IN (
                 SELECT instructor_id FROM k30_ti_courses
                  WHERE instructor_id IS NOT NULL AND is_active=1 AND COALESCE(status,'active')='active'
                    AND (closed_at IS NULL OR closed_at='')
                 UNION
                 SELECT instructor_id FROM k30_ti_sessions
                  WHERE instructor_id IS NOT NULL AND lesson_date BETWEEN ? AND ? AND status NOT LIKE 'cancel%'
             )",
            [date('Y-m-d', strtotime('-30 days')), date('Y-m-d', strtotime('+90 days'))]
        );
        return array_values(array_filter(array_column($rows, 'email'), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }

    /** Które z podanych adresów należą do prowadzących. */
    public static function allowed(array $emails): array
    {
        $set = array_flip(self::emails());
        $out = [];
        foreach ($emails as $e) {
            $e = strtolower(trim((string)$e));
            if ($e !== '' && isset($set[$e])) $out[$e] = $e;
        }
        return array_values($out);
    }

    /** Sprawdzenie klucza serwera BBB (stała długość porównania). */
    public static function checkKey(string $key): bool
    {
        $k = org_setting('ti_bbb_gl_key');
        return strlen($k) >= 32 && $key !== '' && hash_equals($k, $key);
    }

    /** Nadaje rolę bbb-prowadzacy w Logto prowadzącym, którzy mają tam konto. Zwraca [nadane, bez konta w Logto]. */
    public static function syncLogtoRole(): array
    {
        require_once dirname(__DIR__, 2) . '/sso_logto/lib/SsoConfig.php';
        if (!SsoConfig::logtoConfigured()) return [0, 0];
        $api = SsoConfig::logto();
        $roleId = '';
        foreach ($api->request('GET', '/api/roles', null, ['page_size' => 100]) as $r) {
            if (is_array($r) && ($r['name'] ?? '') === self::ROLE) { $roleId = (string)$r['id']; break; }
        }
        if ($roleId === '') throw new RuntimeException('W Logto nie ma roli ' . self::ROLE . '.');
        $has = [];
        for ($page = 1; $page <= 20; $page++) {
            $list = $api->request('GET', '/api/roles/' . rawurlencode($roleId) . '/users', null, ['page' => $page, 'page_size' => 100]);
            foreach ($list as $u) if (is_array($u) && isset($u['id'])) $has[(string)$u['id']] = true;
            if (count($list) < 100) break;
        }
        $add = []; $missing = 0;
        foreach (self::emails() as $email) {
            $u = $api->findByEmail($email);
            if (!$u) { $missing++; continue; }
            if (!isset($has[(string)$u['id']])) $add[] = (string)$u['id'];
        }
        foreach (array_chunk($add, 50) as $chunk) {
            $api->request('POST', '/api/roles/' . rawurlencode($roleId) . '/users', ['userIds' => $chunk]);
        }
        return [count($add), $missing];
    }
}
