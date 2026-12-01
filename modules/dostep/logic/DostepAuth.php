<?php
declare(strict_types=1);

/**
 * modules/dostep/logic/DostepAuth.php — kto odzyskuje dostęp na /dostep i kod potwierdzenia (polecenie 2026-12-01:
 * „węzeł uwierzytelniania na Logto: kto ma nieaktywne konto albo nie nadał hasła po migracji, może to zrobić sam”).
 *
 * Wejście bez logowania (osoba właśnie nie może się zalogować):
 *  • adres służbowy @feer.org.pl + prywatny e-mail albo PESEL — jak /nowehaslo (DhostingGuest::find: umowy i AKTYWNE konta SZO),
 *    a dodatkowo konta SZO WYŁĄCZONE (np. przez Mietka), bo właśnie takie osoby tu trafiają;
 *  • osoba bez adresu służbowego: e-mail konta SZO (prywatny) + PESEL albo drugi e-mail z konta.
 * Odpowiedź jest zawsze ta sama („jeśli dane się zgadzają, wysłaliśmy kod”); bez dopasowania albo kanału zapisujemy atrapę kodu.
 *
 * Kod (decyzja użytkownika 2026-12-01: „e-mail, SMS zapasowo”): e-mailem na e-mail konta SZO i prywatne adresy; gdy nie znamy
 * żadnego prywatnego adresu, a jest numer komórkowy — SMS-em (skrzynka służbowa może być niedostępna). Kod: 6 cyfr, 10 min,
 * 5 błędnych prób = od początku, ponowna wysyłka po 60 s, 3 kody na wejście. W sesji tylko skrót SHA-256 z solą.
 * Limity (login_attempts przez NoweHasloLimit, identyfikatory NOWEHASLO:dostep:…): wejście 10 / IP / h i 5 / adres / h,
 * kody 5 / osobę / h. Potwierdzona osoba ma 30 min na dokończenie.
 * Dziennik: audit_log `dostep.*` (adres, bez kodów i haseł).
 */
require_once dirname(__DIR__, 2) . '/nowe_haslo/logic/NoweHasloAuth.php';

final class DostepAuth
{
    public const TTL = 1800;
    public const CODE_TTL = 600;
    public const CODE_FAILS = 5;
    public const RESEND_AFTER = 60;
    private const SENDS = 3;
    private const CODES_PER_HOUR = 5;
    private const RATE_IP = 10;
    private const RATE_ADDR = 5;
    private const K = 'dsGuest';
    private const K_CODE = 'dsCode';

    /** Atrapy w testach: fn($phone, $message, $kind): bool oraz fn($to, $name, $subject, $html, $text): bool. */
    public static ?\Closure $sendSms = null;
    public static ?\Closure $sendMail = null;

    /** Stan: ['step' => 'ident'|'code'|'ready', 'p' => osoba|null, 'address' => string]. */
    public static function state(): array
    {
        $g = $_SESSION[self::K] ?? null;
        if (!is_array($g) || (int)($g['until'] ?? 0) < time()) {
            unset($_SESSION[self::K], $_SESSION[self::K_CODE]);
            return ['step' => 'ident', 'p' => null, 'address' => ''];
        }
        return ['step' => !empty($g['confirmed']) ? 'ready' : 'code', 'p' => is_array($g['p'] ?? null) ? $g['p'] : null,
                'address' => (string)($g['address'] ?? '')];
    }

    // ── Wejście ───────────────────────────────────────────────────────────────────────────────

    /** Krok 1: dane osoby. Od razu wysyła kod (albo atrapę). Wyjątek = zły format pól albo limit. */
    public static function start(string $ident, string $address): void
    {
        $ident = trim($ident);
        $address = strtolower(trim($address));
        if ($address === '' || $ident === '') throw new DostepFieldError('Wypełnij oba pola.', $address === '' ? 'address' : 'ident');
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) throw new DostepFieldError('Wpisz adres e-mail, np. imie.nazwisko@feer.org.pl.', 'address');
        $digits = (string)preg_replace('/\D/', '', $ident);
        $isPesel = !str_contains($ident, '@') && strlen($digits) === 11;
        if (!$isPesel && !filter_var(strtolower($ident), FILTER_VALIDATE_EMAIL)) throw new DostepFieldError('Wpisz prywatny e-mail albo PESEL (11 cyfr).', 'ident');
        if (!$isPesel && strtolower($ident) === $address) throw new DostepFieldError('W tym polu wpisz inny adres niż wyżej (prywatny) albo PESEL.', 'ident');

        $ip = NoweHasloLimit::ip();
        if (NoweHasloLimit::count('dostep:ip:' . $ip, 3600) >= self::RATE_IP || NoweHasloLimit::count('dostep:addr:' . $address, 3600) >= self::RATE_ADDR) {
            self::audit('dostep.rate_limited', ['address' => $address]);
            throw new RuntimeException('Za dużo prób. Spróbuj ponownie za godzinę albo napisz do Helpdesku IT.');
        }
        NoweHasloLimit::hit('dostep:ip:' . $ip);
        NoweHasloLimit::hit('dostep:addr:' . $address);

        $p = self::find($ident, $address, $isPesel, $digits);
        self::audit($p ? 'dostep.ident' : 'dostep.ident_no_match', ['address' => $address, 'via' => $p['via'] ?? ($isPesel ? 'pesel' : 'email')]);
        unset($_SESSION[self::K_CODE]);
        $_SESSION[self::K] = ['p' => $p, 'address' => $address, 'confirmed' => false, 'sends' => 0, 'until' => time() + self::CODE_TTL * 2];
        self::sendCode();
    }

    /**
     * Osoba po danych (patrz NoweHasloAuth::person, plus 'szo_active' — stan konta SZO) albo null.
     * Kolejność: DhostingGuest::find (umowy + aktywne konta) → konta SZO także wyłączone (to ta sama weryfikacja: adres
     * w koncie + prywatny e-mail/PESEL z konta albo potwierdzenie umową).
     */
    public static function find(string $ident, string $address, bool $isPesel, string $digits): ?array
    {
        $orgAddr = DhostingConfig::mailboxFor($address) !== null;
        $email = $isPesel ? '' : strtolower(trim($ident));
        $f = null;
        if ($orgAddr && ($isPesel || DhostingConfig::mailboxFor($email) === null)) {
            try { $f = DhostingGuest::find($ident, $address); } catch (\RuntimeException $e) { $f = null; }
        }
        $uid = (int)($f['user_id'] ?? 0);
        if ($uid === 0) {
            // Konta SZO bez względu na is_active (Mietek wyłącza users.is_active) — tylko niescalone
            $rows = db_all("SELECT id, name, email, alt_email, phone_number FROM users
                             WHERE merged_into_id IS NULL AND (LOWER(TRIM(COALESCE(m365_login,'')))=? OR LOWER(TRIM(email))=?) ORDER BY is_active DESC, id",
                           [$address, $address]);
            foreach ($rows as $u) {
                $ok = $f !== null;   // umowa z tym adresem już potwierdziła osobę
                if (!$ok && $isPesel) {
                    try { [$w, $pp] = fcMatchPesel('users', 'rpts_pesel', $digits); $ok = (bool)db_one("SELECT id FROM users WHERE id=? AND {$w}", [(int)$u['id'], ...$pp]); }
                    catch (\Throwable $e) { error_log('[dostep] PESEL: ' . $e->getMessage()); }
                }
                if (!$ok && !$isPesel) {
                    foreach ([(string)$u['alt_email'], (string)$u['email']] as $e) {
                        $e = strtolower(trim($e));
                        if ($e !== '' && $e === $email && $e !== $address) { $ok = true; break; }
                    }
                }
                if ($ok) { $uid = (int)$u['id']; break; }
            }
        }
        if (!$f && $uid === 0) return null;

        $u = $uid > 0 ? db_one("SELECT id, name, email, alt_email, phone_number, is_active FROM users WHERE id=?", [$uid]) : null;
        $szoEmail = (string)($u['email'] ?? '');
        if ($szoEmail === '' && !empty($f['contract'])) {
            try { $szoEmail = (string)(db_one("SELECT email FROM {$f['contract']['table']} WHERE id=?", [(int)$f['contract']['id']])['email'] ?? ''); }
            catch (\Throwable $e) { $szoEmail = ''; }
        }
        $p = NoweHasloAuth::person($uid, (string)(($u['name'] ?? '') ?: ($f['name'] ?? '')), $szoEmail !== '' ? $szoEmail : $address,
                                   $orgAddr ? $address : '', [(string)($u['phone_number'] ?? ''), (string)($f['phone'] ?? '')],
                                   [$email, (string)($f['private_email'] ?? ''), (string)($u['alt_email'] ?? ''), $szoEmail],
                                   $isPesel ? 'pesel' : 'email');
        $p['szo_active'] = $u ? (int)$u['is_active'] === 1 : null;
        $p['contract'] = $f['contract'] ?? null;
        return $p;
    }

    /** Gdzie pójdzie kod: e-mail (prywatne + konto SZO), a bez prywatnego adresu i z numerem — SMS. */
    public static function channelFor(?array $p): ?array
    {
        if (!$p) return null;
        $mask = fn(array $to) => implode(', ', array_map([DhostingGuest::class, 'maskEmail'], $to));
        if ($p['privates']) return ['channel' => 'email', 'to' => $p['contacts'], 'mask' => 'e-mailem na ' . $mask($p['contacts'])];
        if ($p['phone'] !== '') return ['channel' => 'sms', 'to' => [$p['phone']], 'mask' => 'SMS-em na numer ' . DhostingMigrator::maskPhone($p['phone'])];
        if ($p['contacts']) return ['channel' => 'email', 'to' => $p['contacts'], 'mask' => 'e-mailem na ' . $mask($p['contacts'])];
        return null;
    }

    public static function end(): void
    {
        unset($_SESSION[self::K], $_SESSION[self::K_CODE]);
    }

    // ── Kod ───────────────────────────────────────────────────────────────────────────────────

    public static function sendCode(): void
    {
        $g = $_SESSION[self::K] ?? null;
        if (!is_array($g)) throw new RuntimeException('Zacznij od początku i wpisz swoje dane.');
        $old = $_SESSION[self::K_CODE] ?? null;
        if (is_array($old) && time() - (int)$old['sentAt'] < self::RESEND_AFTER) {
            throw new RuntimeException('Kod wysłaliśmy przed chwilą. Nowy możesz zamówić za ' . (self::RESEND_AFTER - (time() - (int)$old['sentAt'])) . ' s.');
        }
        if ((int)$g['sends'] >= self::SENDS) throw new RuntimeException('Wysłaliśmy już ' . self::SENDS . ' kody. Zacznij od początku za chwilę albo napisz do Helpdesku IT.');
        $p = is_array($g['p'] ?? null) ? $g['p'] : null;
        $key = 'dostep:code:' . ($p['key'] ?? ('g:' . $g['address']));
        if (NoweHasloLimit::count($key, 3600) >= self::CODES_PER_HOUR) {
            throw new RuntimeException('Wysłaliśmy już kilka kodów w ostatniej godzinie. Spróbuj później albo napisz do Helpdesku IT.');
        }
        NoweHasloLimit::hit($key);
        $_SESSION[self::K]['sends'] = (int)$g['sends'] + 1;
        $ch = self::channelFor($p);
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        if ($ch) {
            if ($ch['channel'] === 'sms') self::sms($ch['to'][0], $code);
            else self::mail($ch['to'], (string)$p['name'], $code);
            self::audit('dostep.code_sent', ['address' => $g['address'], 'channel' => $ch['channel']]);
        } elseif ($p) {
            self::audit('dostep.no_channel', ['address' => $g['address']]);
        }
        $salt = bin2hex(random_bytes(8));
        $_SESSION[self::K_CODE] = ['salt' => $salt, 'hash' => $ch ? self::hash($code, $salt) : bin2hex(random_bytes(32)),
                                   'mask' => $ch['mask'] ?? '', 'exp' => time() + self::CODE_TTL, 'sentAt' => time(), 'fails' => 0];
        $_SESSION[self::K]['until'] = max((int)$_SESSION[self::K]['until'], time() + self::CODE_TTL + 60);
    }

    /** Do widoku: null albo ['exp', 'canResendIn']. Kanału nie pokazujemy przed potwierdzeniem (nie zdradzamy konta). */
    public static function codeInfo(): ?array
    {
        $c = $_SESSION[self::K_CODE] ?? null;
        if (!is_array($c)) return null;
        return ['exp' => (int)$c['exp'], 'canResendIn' => max(0, self::RESEND_AFTER - (time() - (int)$c['sentAt']))];
    }

    /** Sprawdza kod; dobry kod potwierdza osobę na 30 min. Błąd = RuntimeException z liczbą prób. */
    public static function checkCode(string $code): void
    {
        $g = $_SESSION[self::K] ?? null;
        $c = $_SESSION[self::K_CODE] ?? null;
        if (!is_array($g)) throw new RuntimeException('Zacznij od początku i wpisz swoje dane.');
        if (!is_array($c)) throw new RuntimeException('Najpierw zamów kod.');
        if ((int)$c['exp'] < time()) throw new DostepFieldError('Kod wygasł. Zamów nowy.', 'code');
        $digits = (string)preg_replace('/\D/', '', $code);
        if ($digits === '' || !hash_equals((string)$c['hash'], self::hash($digits, (string)$c['salt']))) {
            $c['fails'] = (int)$c['fails'] + 1;
            if ($c['fails'] >= self::CODE_FAILS) {
                self::audit('dostep.code_blocked', ['address' => $g['address']]);
                self::end();
                throw new RuntimeException('Za dużo błędnych kodów. Zacznij od początku.');
            }
            $_SESSION[self::K_CODE] = $c;
            throw new DostepFieldError('Kod się nie zgadza. Sprawdź i wpisz ponownie (zostało prób: ' . (self::CODE_FAILS - $c['fails']) . ').', 'code');
        }
        if (function_exists('session_regenerate_id')) @session_regenerate_id(true);
        unset($_SESSION[self::K_CODE]);
        $_SESSION[self::K]['confirmed'] = true;
        $_SESSION[self::K]['confirmedBy'] = (string)$c['mask'];
        $_SESSION[self::K]['until'] = time() + self::TTL;
        self::audit('dostep.confirmed', ['address' => $g['address'], 'user_id' => (int)($g['p']['user_id'] ?? 0)]);
    }

    /** Link jednorazowy z CLI (DostepLink::open): potwierdzona sesja bez danych i kodu — tożsamość sprawdził administrator. */
    public static function confirmByLink(?array $p, string $address, string $by): void
    {
        if (function_exists('session_regenerate_id')) @session_regenerate_id(true);
        unset($_SESSION[self::K_CODE]);
        $_SESSION[self::K] = ['p' => $p, 'address' => $address, 'confirmed' => true, 'confirmedBy' => $by, 'sends' => self::SENDS, 'until' => time() + self::TTL];
    }

    /** Czym osoba się potwierdziła (do notatek). */
    public static function confirmedBy(): string
    {
        return (string)($_SESSION[self::K]['confirmedBy'] ?? '');
    }

    // ── Pomocnicze ────────────────────────────────────────────────────────────────────────────

    private static function sms(string $phone, string $code): void
    {
        $org = function_exists('org_setting') ? (org_setting('org_short_name') ?: 'FEER') : 'FEER';
        $msg = $org . ': kod do odzyskania dostepu do konta: ' . $code . '. Wazny 10 min. Nie podawaj go nikomu - nikt z Fundacji o niego nie prosi.';
        if (self::$sendSms) {
            if (!(self::$sendSms)($phone, $msg, 'authorization_code')) throw new RuntimeException('Nie udało się wysłać SMS-a z kodem. Spróbuj za chwilę albo napisz do Helpdesku IT.');
            return;
        }
        $prev = $GLOBALS['__sms_quiet_bypass'] ?? null;
        $GLOBALS['__sms_quiet_bypass'] = true;   // kod na prośbę osoby — także w godzinach ciszy
        try {
            sms_send($phone, $msg, 'authorization_code');
        } catch (\Throwable $e) {
            error_log('[dostep] SMS z kodem: ' . $e->getMessage());
            throw new RuntimeException('Nie udało się wysłać SMS-a z kodem. Spróbuj za chwilę albo napisz do Helpdesku IT.');
        } finally {
            if ($prev === null) unset($GLOBALS['__sms_quiet_bypass']); else $GLOBALS['__sms_quiet_bypass'] = $prev;
        }
    }

    private static function mail(array $to, string $name, string $code): void
    {
        $c = htmlspecialchars($code, ENT_QUOTES);
        $html = '<p>Dzień dobry' . ($name !== '' ? ', ' . htmlspecialchars($name, ENT_QUOTES) : '') . ',</p>'
              . '<p>ktoś (mamy nadzieję, że Ty) odzyskuje dostęp do konta Fundacji na stronie „Odzyskaj dostęp”. Kod potwierdzenia:</p>'
              . '<p style="font-size:24px;font-weight:700;letter-spacing:4px">' . $c . '</p>'
              . '<p>Kod jest ważny 10 minut. Jeśli to nie Ty, nie podawaj go nikomu i napisz do Helpdesku IT. Nikt z Fundacji nie poprosi Cię o ten kod.</p>';
        $text = "Kod do odzyskania dostępu do konta Fundacji: {$code}\nWażny 10 minut. Jeśli to nie Ty, nie podawaj go nikomu i napisz do Helpdesku IT.";
        $send = self::$sendMail ?? (function (string $t, string $nm, string $s, string $h, string $x): bool {
            require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
            return (bool)mail_queue_add($t, $nm, $s, $h, $x, 'dostep_kod', null, '', true);
        });
        $ok = 0;
        foreach ($to as $addr) {
            try { if ($send($addr, $name, 'Kod do odzyskania dostępu', $html, $text)) $ok++; }
            catch (\Throwable $e) { error_log('[dostep] e-mail z kodem ' . $addr . ': ' . $e->getMessage()); }
        }
        if ($ok === 0) throw new RuntimeException('Nie udało się wysłać e-maila z kodem. Spróbuj za chwilę albo napisz do Helpdesku IT.');
    }

    private static function hash(string $code, string $salt): string
    {
        return hash('sha256', $salt . '|' . preg_replace('/\D/', '', $code));
    }

    public static function audit(string $event, array $data): void
    {
        try {
            if (!function_exists('audit_log')) require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php';
            audit_log($event, $data, 0);   // 0: bez current_user() (gość)
        } catch (\Throwable $e) { error_log('[dostep] audit: ' . $e->getMessage()); }
    }
}

/** Błąd przypisany do pola formularza (WCAG: komunikat pod polem, aria-invalid). */
final class DostepFieldError extends RuntimeException
{
    public function __construct(string $msg, public readonly string $field) { parent::__construct($msg); }
}
