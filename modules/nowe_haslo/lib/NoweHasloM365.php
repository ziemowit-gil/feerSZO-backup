<?php
declare(strict_types=1);

/**
 * modules/nowe_haslo/lib/NoweHasloM365.php — konto Microsoft 365 (Office) osoby na /nowehaslo (polecenie 2026-11-30:
 * samoobsługowa aktywacja i reset hasła M365 w domenie feer.org.pl; w M365 Fundacji są aplikacje Office, poczty tam NIE ma).
 *
 * Szukanie konta (login M365 bywa inny niż users.email, zob. tozsamosc/index.php):
 *  users.microsoft_id → umowy (m365_user_id po e-mailu / m365_login / adresie) → Graph po users.m365_login albo adresie służbowym.
 * Konto musi mieć UPN w domenie DOMAIN. Konto nie jest zakładane — brak konta = komunikat dla osoby.
 * Aktywacja: konto wyłączone (accountEnabled=false) włączamy tylko, gdy umowa osoby kwalifikuje się do aktywnego konta
 * (m365_should_be_active); inaczej osoba pisze do Helpdesku IT.
 * Konta administratorów (logowanie do SZO tylko przez Microsoft, account_is_office_only) są wyłączone z /nowehaslo: reset
 * hasła M365 dawałby wejście do SZO z uprawnieniami administratora komuś, kto zna PESEL i ma telefon osoby.
 *
 * Testy: $graph = fn(): obiekt z metodami is_configured(), get_user_by_id(), find_by_email_or_upn(), set_enabled(), set_password()
 * (atrapa — NIGDY prawdziwy tenant, zob. pamięć feedback_m365_tests_hit_real_tenant).
 */
require_once dirname(__DIR__, 3) . '/includes/m365.php';

final class NoweHasloM365
{
    public const DOMAIN = 'feer.org.pl';
    public const OFFICE_URL = 'https://www.office.com';
    public const MAIL_URL = 'https://poczta.feer.org.pl';
    private const TYPES = ['wolontariat', 'zlecenie', 'dzielo', 'uslugi'];

    public static ?\Closure $graph = null;

    /** Czy samoobsługa M365 jest włączona w SZO (bez łączenia z Microsoft). */
    public static function enabled(): bool
    {
        if (self::$graph) return true;
        return m365_setting('m365_enabled') === '1' && m365_setting('m365_graph_client_id') !== '';
    }

    /** Konto SZO osoby (po id albo e-mailu / adresie służbowym) albo null. */
    public static function userRow(array $p): ?array
    {
        $id = (int)($p['user_id'] ?? 0);
        if ($id > 0 && ($r = db_one("SELECT id, email, role, microsoft_id, m365_login FROM users WHERE id=?", [$id]))) return $r;
        foreach ([(string)($p['email'] ?? ''), (string)($p['address'] ?? '')] as $e) {
            if ($e === '') continue;
            $r = db_one("SELECT id, email, role, microsoft_id, m365_login FROM users WHERE LOWER(email)=LOWER(?) OR LOWER(COALESCE(m365_login,''))=LOWER(?) LIMIT 1", [$e, $e]);
            if ($r) return $r;
        }
        return null;
    }

    /** Konto administratora (tylko Microsoft) — bez samoobsługi na /nowehaslo. */
    public static function adminOnly(array $p): bool
    {
        $u = self::userRow($p);
        if ($u && account_is_office_only($u)) return true;
        $a = strtolower((string)($p['address'] ?? ''));
        return $a !== '' && account_is_office_only($a);
    }

    /** Login M365 do pokazania osobie bez łączenia z Microsoft ('' = nie wiemy). */
    public static function knownLogin(array $p): string
    {
        $u = self::userRow($p);
        if ($u && (string)($u['m365_login'] ?? '') !== '') return strtolower((string)$u['m365_login']);
        foreach (self::contracts($p, $u) as $c) if ((string)($c['m365_login'] ?? '') !== '') return strtolower((string)$c['m365_login']);
        return '';
    }

    /**
     * Konto w Microsoft 365: ['id','upn','enabled','licensed','contract'(?array)]. RuntimeException = komunikat dla osoby.
     */
    public static function find(array $p): array
    {
        if (!self::enabled()) throw new RuntimeException('Zmiana hasła do Microsoft 365 jest chwilowo niedostępna. Napisz do Helpdesku IT.');
        $g = self::graph();
        if (!$g->is_configured()) throw new RuntimeException('Zmiana hasła do Microsoft 365 jest chwilowo niedostępna. Napisz do Helpdesku IT.');
        $u = self::userRow($p);
        $contracts = self::contracts($p, $u);
        $ids = [];
        if ($u && (string)($u['microsoft_id'] ?? '') !== '') $ids[] = (string)$u['microsoft_id'];
        foreach ($contracts as $c) if ((string)($c['m365_user_id'] ?? '') !== '') $ids[] = (string)$c['m365_user_id'];
        $acc = [];
        foreach (array_unique($ids) as $id) {
            $acc = $g->get_user_by_id($id);
            if (!empty($acc['id'])) break;
        }
        if (empty($acc['id'])) {
            foreach (array_unique(array_filter([strtolower((string)($u['m365_login'] ?? '')), strtolower((string)($p['address'] ?? ''))])) as $login) {
                if (!str_ends_with($login, '@' . self::DOMAIN)) continue;
                $hit = $g->find_by_email_or_upn($login);
                if (!empty($hit['id'])) { $acc = $g->get_user_by_id((string)$hit['id']); if (!empty($acc['id'])) break; }
            }
        }
        if (empty($acc['id'])) {
            throw new RuntimeException('Nie masz konta Microsoft 365 w Fundacji. Jeśli go potrzebujesz, napisz do Helpdesku IT.');
        }
        $upn = strtolower((string)($acc['userPrincipalName'] ?? ''));
        if (!str_ends_with($upn, '@' . self::DOMAIN)) {
            throw new RuntimeException('Twoje konto Microsoft nie jest w domenie ' . self::DOMAIN . '. Napisz do Helpdesku IT.');
        }
        $contract = null;
        foreach ($contracts as $c) if ((string)($c['m365_user_id'] ?? '') === (string)$acc['id']) { $contract = $c; break; }
        if (!$contract) {
            foreach (self::TYPES as $t) {
                try { $r = db_one("SELECT * FROM umowy_{$t} WHERE m365_user_id=? ORDER BY id DESC LIMIT 1", [(string)$acc['id']]); }
                catch (\Throwable $e) { $r = null; }
                if ($r) { $r['_type'] = $t; $contract = $r; break; }
            }
        }
        return ['id' => (string)$acc['id'], 'upn' => $upn, 'enabled' => ($acc['accountEnabled'] ?? true) !== false,
                'licensed' => !empty($acc['assignedLicenses']), 'contract' => $contract];
    }

    /**
     * Włącza wyłączone konto, gdy umowa na to pozwala. Zwraca true, gdy włączono. RuntimeException = nic nie zmieniono.
     */
    public static function activate(array $acc): bool
    {
        if ($acc['enabled']) return false;
        $c = $acc['contract'];
        if (!$c || !m365_should_be_active($c)) {
            throw new RuntimeException('Twoje konto Microsoft 365 jest wyłączone i nie możemy go włączyć samodzielnie (na przykład umowa się skończyła albo jeszcze się nie zaczęła). Napisz do Helpdesku IT.');
        }
        try {
            self::graph()->set_enabled($acc['id'], true);
        } catch (\Throwable $e) {
            error_log('[nowehaslo] M365 włączenie ' . $acc['upn'] . ': ' . $e->getMessage());
            throw new RuntimeException('Microsoft 365 nie włączył konta. Spróbuj za kilka minut albo napisz do Helpdesku IT.');
        }
        try { db_exec("UPDATE umowy_{$c['_type']} SET m365_konto_aktywne=1 WHERE id=?", [(int)$c['id']]); }
        catch (\Throwable $e) { error_log('[nowehaslo] M365 umowa ' . $c['_type'] . '#' . $c['id'] . ': ' . $e->getMessage()); }
        return true;
    }

    /** Ustawia hasło (bez wymuszania zmiany przy logowaniu). RuntimeException z komunikatem dla osoby. */
    public static function setPassword(array $acc, string $pw, bool $own): void
    {
        try {
            self::graph()->set_password($acc['id'], $pw, false);
        } catch (\Throwable $e) {
            error_log('[nowehaslo] M365 hasło ' . $acc['upn'] . ': ' . $e->getMessage());
            $code = (int)$e->getCode();
            throw new RuntimeException('Microsoft 365 nie przyjął hasła.' . ($own && $code === 400
                ? ' Może być za proste albo podobne do poprzedniego. Wpisz inne albo wybierz losowe.'
                : ' Spróbuj za kilka minut albo napisz do Helpdesku IT.'));
        }
    }

    /** Umowy osoby z kontem M365 (po e-mailu, adresie służbowym albo loginie M365). */
    private static function contracts(array $p, ?array $u): array
    {
        $keys = array_values(array_unique(array_filter(array_map(fn($s) => strtolower(trim((string)$s)),
            [$p['email'] ?? '', $p['address'] ?? '', $u['email'] ?? '', $u['m365_login'] ?? '']))));
        if (!$keys) return [];
        $in = implode(',', array_fill(0, count($keys), '?'));
        $out = [];
        foreach (self::TYPES as $t) {
            try {
                $rows = db_all("SELECT * FROM umowy_{$t} WHERE COALESCE(m365_user_id,'')<>'' AND (LOWER(email) IN ($in) OR LOWER(COALESCE(m365_login,'')) IN ($in)) ORDER BY id DESC",
                               [...$keys, ...$keys]);
            } catch (\Throwable $e) { $rows = []; }
            foreach ($rows as $r) { $r['_type'] = $t; $out[] = $r; }
        }
        return $out;
    }

    private static function graph(): object
    {
        return self::$graph ? (self::$graph)() : new M365Graph();
    }
}
