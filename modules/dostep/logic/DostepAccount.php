<?php
declare(strict_types=1);

/**
 * modules/dostep/logic/DostepAccount.php — diagnoza i naprawa konta na /dostep (polecenie 2026-12-01).
 *
 * Diagnoza (dopiero po potwierdzeniu kodem):
 *  • SZO: ok | none (brak konta, jest umowa) | warden (wyłączone przez Mietka — cykl „deactivated”) | blocked (wyłączone z innego
 *    powodu: koniec umowy, administrator) — decyzja użytkownika: samoobsługa TYLKO dla blokad Mietka, reszta do Helpdesku;
 *  • FEER SSO (Logto + chmura): ok | none (brak konta — założymy) | suspended (zawieszone przez Mietka → odwieszamy) |
 *    suspended_other (zawieszone ręcznie → Helpdesk) | nopass (konto bez hasła, np. po migracji) | initial (hasło startowe w terminie) |
 *    initial_expired (hasło startowe po 7 dniach) | cloud_only (sama chmura) | unknown (Logto nie odpowiada).
 * Naprawa (repair): odblokowanie Mietka (WardenEngine::reactivate, źródło 'self') → konto SSO: założenie (SsoAccounts::provision,
 * z chmurą) albo nowe hasło (NoweHaslo::change — te same zasady co /nowehaslo: hasło inne niż do poczty, SMS i e-mail o zmianie,
 * notatka w Helpdesku, znacznik hasła startowego). Hasło do poczty zostaje osobne (tylko /nowehaslo).
 * Limit: 3 naprawy na osobę na dobę. Dziennik: audit_log `dostep.repair|reactivated|provisioned|helpdesk`.
 */
require_once __DIR__ . '/DostepAuth.php';
require_once dirname(__DIR__, 2) . '/nowe_haslo/logic/NoweHaslo.php';

final class DostepAccount
{
    public const DAY_LIMIT = 3;

    /** Atrapa w testach: odblokowanie Mietka fn(int $userId, string $actor): void. */
    public static ?\Closure $reactivate = null;
    /** Atrapa w testach: cykl blokady Mietka fn(int $userId): ?array. */
    public static ?\Closure $wardenCycle = null;

    /**
     * @return array{szo:string, sso:string, login:string, cloudUid:string, mailbox:string, ssoDetail:string, actions:list<string>,
     *               canFix:bool, helpdesk:bool, needPassword:bool, initialDeadline:?int}
     */
    public static function diagnose(array $p): array
    {
        $uid = (int)($p['user_id'] ?? 0);
        $wardenCycle = $uid > 0 ? self::wardenCycle($uid) : null;

        // SZO
        if ($uid === 0) $szo = 'none';
        elseif (self::szoActive($uid)) $szo = 'ok';
        else $szo = $wardenCycle ? 'warden' : 'blocked';

        // FEER SSO
        $acc = null; $sso = 'none'; $detail = '';
        try { $acc = NoweHaslo::ssoAccount($p, true); } catch (\Throwable $e) { error_log('[dostep] konto SSO: ' . $e->getMessage()); }
        $login = $acc ? (string)$acc['email'] : (string)$p['email'];
        $initialDeadline = null;
        if ($acc && !empty($acc['logto_id']) && SsoConfig::logtoConfigured()) {
            try {
                $lu = SsoConfig::logto()->get((string)$acc['logto_id']);
                if (!$lu) $sso = 'none';   // konto usunięte w Logto — provision założy nowe
                elseif (!empty($lu['isSuspended'])) $sso = $wardenCycle && (string)($wardenCycle['logto_id'] ?? '') !== '' ? 'suspended' : 'suspended_other';
                elseif (array_key_exists('hasPassword', $lu) && !$lu['hasPassword']) $sso = 'nopass';
                else $sso = 'ok';
            } catch (\Throwable $e) {
                error_log('[dostep] Logto ' . $acc['logto_id'] . ': ' . $e->getMessage());
                $sso = 'unknown';
            }
        } elseif ($acc && !empty($acc['cloud_uid'])) {
            $sso = SsoConfig::logtoConfigured() ? 'none' : 'cloud_only';   // Logto działa → dołożymy konto Logto tym samym hasłem
        }
        if (in_array($sso, ['ok', 'cloud_only'], true)) {
            $init = self::initialRow($login, $uid);
            if ($init) {
                $initialDeadline = (strtotime((string)$init['set_at']) ?: time()) + NoweHasloInitial::GRACE_DAYS * 86400;
                $sso = time() >= $initialDeadline ? 'initial_expired' : 'initial';
            }
        }
        if ($sso === 'none' && !SsoConfig::logtoConfigured() && !SsoConfig::cloudConfigured()) $sso = 'unknown';

        // Co zrobimy
        $actions = [];
        $helpdesk = $szo === 'blocked' || $sso === 'suspended_other';
        if (!$helpdesk) {
            if ($szo === 'warden' || $sso === 'suspended') $actions[] = 'reactivate';
            if ($sso === 'none') $actions[] = 'create';
            elseif (in_array($sso, ['nopass', 'initial', 'initial_expired'], true)) $actions[] = 'password';
        }
        $needPassword = in_array('create', $actions, true) || in_array('password', $actions, true);
        return ['szo' => $szo, 'sso' => $sso, 'login' => $login, 'cloudUid' => (string)($acc['cloud_uid'] ?? ''),
                'mailbox' => (string)($p['mailbox'] ?? ''), 'ssoDetail' => $detail, 'actions' => $actions,
                'canFix' => $actions !== [] || in_array($sso, ['ok', 'cloud_only'], true),
                'helpdesk' => $helpdesk, 'needPassword' => $needPassword, 'initialDeadline' => $initialDeadline];
    }

    /**
     * Naprawa. $pw1/$pw2 — nowe hasło FEER SSO (wymagane, gdy needPassword; przy samym odblokowaniu opcjonalne).
     * Zwraca ['msg' => komunikat, 'login' => login SSO, 'done' => list<string>]. RuntimeException = nic nie zmieniono (albo
     * odblokowanie się udało, a hasło nie — wtedy komunikat to mówi).
     */
    public static function repair(array $p, string $pw1, string $pw2): array
    {
        $d = self::diagnose($p);
        if ($d['helpdesk']) throw new RuntimeException('Tego konta nie odblokujesz sam(a). Wyślij zgłoszenie do Helpdesku IT przyciskiem poniżej.');
        $setPw = $d['needPassword'] || $pw1 !== '' || $pw2 !== '';
        if (!$d['actions'] && !$setPw) throw new RuntimeException('Twoje konto działa. Zaloguj się przez FEER SSO albo ustaw nowe hasło.');
        if (NoweHasloLimit::count('dostep:fix:' . $p['key'], 86400) >= self::DAY_LIMIT) {
            throw new RuntimeException('Konto naprawiano dziś już ' . self::DAY_LIMIT . ' razy. Spróbuj jutro albo napisz do Helpdesku IT.');
        }
        if ($setPw) NoweHaslo::validate($p, $pw1, $pw2);
        $create = in_array('create', $d['actions'], true);
        if ($setPw && $create && (string)($p['mailbox'] ?? '') !== '') {   // przy zmianie hasła sprawdza to NoweHaslo::change
            $same = NoweHasloCheck::sameAsMail((string)$p['mailbox'], $pw1);
            if ($same === true) throw new RuntimeException('To samo hasło masz do poczty. Wpisz inne.');
            if ($same === null) throw new RuntimeException('Nie udało się sprawdzić, czy to hasło różni się od hasła do poczty. Spróbuj za kilka minut.');
        }
        NoweHasloLimit::hit('dostep:fix:' . $p['key']);
        $by = 'samoobsługa /dostep (' . ($p['via'] === 'link' ? DostepAuth::confirmedBy() : ($p['via'] === 'pesel' ? 'PESEL' : 'prywatny e-mail') . ' + ' . DostepAuth::confirmedBy()) . ')';
        $done = [];

        // 1) Odblokowanie po Mietku (Logto + SZO)
        if (in_array('reactivate', $d['actions'], true)) {
            try {
                if (self::$reactivate) (self::$reactivate)((int)$p['user_id'], $by);
                else {
                    require_once dirname(__DIR__, 2) . '/warden/logic/WardenEngine.php';
                    \Feer\Szo\Warden\WardenEngine::fromSzo()->reactivate((int)$p['user_id'], $by, 'self');
                }
                $done[] = 'konto odblokowane';
                DostepAuth::audit('dostep.reactivated', ['user_id' => (int)$p['user_id'], 'key' => $p['key']]);
            } catch (\Throwable $e) {
                error_log('[dostep] odblokowanie ' . $p['key'] . ': ' . $e->getMessage());
                DostepAuth::audit('dostep.failed', ['key' => $p['key'], 'step' => 'reactivate', 'error' => mb_substr($e->getMessage(), 0, 200)]);
                throw new RuntimeException('Nie udało się odblokować konta. Spróbuj za kilka minut albo napisz do Helpdesku IT.');
            }
        }

        // 2) Konto FEER SSO: założenie albo nowe hasło
        if ($setPw) {
            try {
                if ($create) {
                    $email = (string)$p['email'];
                    $res = SsoAccounts::provision(['email' => $email, 'name' => (string)$p['name'], 'login' => (string)$p['address'],
                                                   'user_id' => (int)$p['user_id'] ?: null],
                                                  ['password' => $pw1, 'cloud' => SsoConfig::cloudConfigured(), 'by' => $by, 'via' => 'self']);
                    NoweHasloInitial::clear('sso', $email);   // hasło wybrała sama osoba
                    $done[] = 'założone konto FEER SSO' . (in_array($res['cloud'] ?? '', ['created', 'linked', 'synced'], true) ? ' i chmura plików' : '');
                    DostepAuth::audit('dostep.provisioned', ['key' => $p['key'], 'logto' => $res['logto'] ?? '', 'cloud' => $res['cloud'] ?? '']);
                    NoweHasloHelpdesk::event($p + ['login' => $email], 'Odzyskanie dostępu na /dostep (' . $by . '): założone konto logowania jednokrotnego ('
                        . ($res['logto'] ?? '') . '), chmura: ' . (($res['cloud'] ?? '') ?: 'bez zmian') . '. Hasło: własne (inne niż do poczty).'
                        . ($done[0] === 'konto odblokowane' ? ' Wcześniej: odblokowanie konta zablokowanego przez Mietka.' : ''));
                } else {
                    NoweHaslo::change($p, 'sso', 'own', $pw1, $pw2, $by, DostepAuth::confirmedBy());
                    $done[] = 'nowe hasło FEER SSO';
                }
            } catch (\Throwable $e) {
                $m = $e instanceof RuntimeException ? $e->getMessage() : 'Nie udało się ustawić hasła. Spróbuj za kilka minut albo napisz do Helpdesku IT.';
                if (!$e instanceof RuntimeException) error_log('[dostep] konto SSO ' . $p['key'] . ': ' . $e->getMessage());
                DostepAuth::audit('dostep.failed', ['key' => $p['key'], 'step' => $create ? 'create' : 'password', 'error' => mb_substr($e->getMessage(), 0, 200)]);
                if ($done) $m = 'Konto jest już odblokowane, ale hasła nie ustawiliśmy: ' . lcfirst($m);
                throw new RuntimeException($m);
            }
        } elseif ($done) {
            NoweHasloHelpdesk::event($p, 'Odzyskanie dostępu na /dostep (' . $by . '): konto zablokowane przez Mietka odblokowane, hasło bez zmian.');
        }
        DostepAuth::audit('dostep.repair', ['key' => $p['key'], 'user_id' => (int)$p['user_id'], 'done' => $done]);
        return ['msg' => 'Gotowe: ' . implode(', ', $done) . '.', 'login' => $d['login'], 'done' => $done];
    }

    /** Zgłoszenie do Helpdesku, gdy samoobsługa nie wystarcza (blokada administratora, koniec umowy). */
    public static function askHelpdesk(array $p, string $note): void
    {
        if (NoweHasloLimit::count('dostep:hd:' . $p['key'], 86400) >= 2) throw new RuntimeException('Zgłoszenie już wysłaliśmy. Helpdesk IT odezwie się do Ciebie.');
        $d = self::diagnose($p);
        NoweHasloLimit::hit('dostep:hd:' . $p['key']);
        $note = trim(mb_substr($note, 0, 1000));
        $id = NoweHasloHelpdesk::event($p + ['login' => $d['login']], 'Prośba o przywrócenie dostępu z /dostep (potwierdzone: ' . DostepAuth::confirmedBy()
            . '). Stan: SZO ' . $d['szo'] . ', logowanie jednokrotne ' . $d['sso'] . '.' . ($note !== '' ? ' Wiadomość od osoby: ' . $note : ''));
        DostepAuth::audit('dostep.helpdesk', ['key' => $p['key'], 'ticket' => $id, 'szo' => $d['szo'], 'sso' => $d['sso']]);
        if (!$id) throw new RuntimeException('Nie udało się wysłać zgłoszenia. Napisz do Helpdesku IT e-mailem.');
    }

    // ── Pomocnicze ────────────────────────────────────────────────────────────────────────────

    private static function wardenCycle(int $uid): ?array
    {
        if (self::$wardenCycle) return (self::$wardenCycle)($uid);
        try {
            require_once dirname(__DIR__, 2) . '/warden/logic/WardenEngine.php';
            return \Feer\Szo\Warden\WardenEngine::deactivatedCycle($uid);
        } catch (\Throwable $e) {
            error_log('[dostep] Mietek: ' . $e->getMessage());
            return null;
        }
    }

    private static function szoActive(int $uid): bool
    {
        return (int)(db_one("SELECT is_active FROM users WHERE id=?", [$uid])['is_active'] ?? 0) === 1;
    }

    private static function initialRow(string $login, int $uid): ?array
    {
        try {
            NoweHasloInitial::migrate();
            return db_one("SELECT set_at FROM password_initial WHERE system='sso' AND (login=? OR (user_id IS NOT NULL AND user_id=?)) ORDER BY set_at LIMIT 1",
                          [strtolower($login), $uid ?: -1]) ?: null;
        } catch (\Throwable $e) { return null; }
    }
}
