<?php
declare(strict_types=1);

/**
 * modules/eSign/logic/ESign.php — podpis w formie dokumentowej (art. 77² k.c.), na wzór Autenti, w SZO.
 *
 * Koperta = jeden PDF + lista podpisujących z kolejnością (ten sam numer = podpisują równolegle, wyższy numer czeka,
 * aż poprzedni podpiszą). Każdy podpisujący dostaje e-mail z linkiem (bez konta; w bazie tylko skrót tokenu), czyta PDF
 * i potwierdza tożsamość kodem jednorazowym SMS albo e-mail. Ślad dowodowy: SHA-256 PDF-u w chwili podpisu, czas, IP,
 * User-Agent, kanał kodu i łańcuch zdarzeń (każde zdarzenie ma skrót poprzedniego). Po ostatnim podpisie system składa
 * dokument końcowy: oryginał + karta podpisów, i podpisuje go certyfikatem (pieczęć systemowa, PdfSealer), po czym
 * wysyła wszystkim stronom.
 *
 * Źródło dokumentu: generator dokumentów (gen_doc), kreator umów, albo dowolny wgrany PDF (upload).
 */
require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
require_once dirname(__DIR__, 3) . '/includes/sms.php';
require_once dirname(__DIR__) . '/lib/PdfSealer.php';

final class ESign
{
    public const STATUSES = [
        'w_toku'     => 'W trakcie podpisywania',
        'podpisana'  => 'Podpisana',
        'odrzucona'  => 'Odrzucona',
        'anulowana'  => 'Anulowana',
        'wygasla'    => 'Wygasła',
    ];
    public const SIGNER_STATUSES = [
        'czeka'      => 'Czeka na swoją kolej',
        'zaproszony' => 'Zaproszony',
        'otworzyl'   => 'Otworzył dokument',
        'podpisal'   => 'Podpisał',
        'odrzucil'   => 'Odrzucił',
    ];
    public const OTP_TTL = 600;          // 10 min
    public const OTP_MAX_TRIES = 5;
    public const OTP_RESEND_AFTER = 60;  // s
    public const OTP_MAX_FAILS = 10;     // błędne kody łącznie na osobę — potem link zablokowany do ponownej wysyłki przez nadawcę
    public const OTP_MAX_ISSUED = 15;    // kodów wysłanych łącznie na osobę — j.w.
    public const DIR = 'esign/';         // w UPLOAD_DIR

    // ── Schemat ─────────────────────────────────────────────────────────────────

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        if (function_exists('szo_schema_current') && szo_schema_current('esign_migrate', __FILE__)) return;
        $pk = DB_TYPE === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
        db()->exec("CREATE TABLE IF NOT EXISTS esign_envelopes (
            id {$pk}, public_code VARCHAR(16) NOT NULL, title VARCHAR(255) NOT NULL, message TEXT,
            source_type VARCHAR(20) NOT NULL DEFAULT 'upload', source_id INTEGER,
            status VARCHAR(12) NOT NULL DEFAULT 'w_toku',
            original_path VARCHAR(255) NOT NULL, original_sha256 CHAR(64) NOT NULL, original_name VARCHAR(255) NOT NULL DEFAULT '',
            final_path VARCHAR(255), final_sha256 CHAR(64), seal_info TEXT,
            expires_at VARCHAR(19), created_by INTEGER, created_by_name VARCHAR(190) NOT NULL DEFAULT '',
            created_at VARCHAR(19), updated_at VARCHAR(19), completed_at VARCHAR(19)
        )");
        db()->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_esign_env_code ON esign_envelopes(public_code)");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_esign_env_src ON esign_envelopes(source_type, source_id)");
        db()->exec("CREATE TABLE IF NOT EXISTS esign_signers (
            id {$pk}, envelope_id INTEGER NOT NULL, ord INTEGER NOT NULL DEFAULT 1, role_label VARCHAR(120) NOT NULL DEFAULT '',
            name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL DEFAULT '', phone VARCHAR(40) NOT NULL DEFAULT '',
            auth VARCHAR(8) NOT NULL DEFAULT 'sms', user_id INTEGER,
            token_hash CHAR(64), status VARCHAR(12) NOT NULL DEFAULT 'czeka',
            otp_hash CHAR(64), otp_expires INTEGER, otp_tries INTEGER NOT NULL DEFAULT 0, otp_sent_at INTEGER,
            invited_at VARCHAR(19), opened_at VARCHAR(19), signed_at VARCHAR(19), declined_at VARCHAR(19), decline_reason TEXT,
            ip VARCHAR(64), user_agent VARCHAR(400), doc_sha256 CHAR(64), sign_hash CHAR(64)
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_esign_signers_env ON esign_signers(envelope_id)");
        db()->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_esign_signers_tok ON esign_signers(token_hash)");
        db()->exec("CREATE TABLE IF NOT EXISTS esign_events (
            id {$pk}, envelope_id INTEGER NOT NULL, signer_id INTEGER, event VARCHAR(40) NOT NULL, details TEXT,
            ip VARCHAR(64), user_agent VARCHAR(400), at VARCHAR(19) NOT NULL, prev_hash CHAR(64), hash CHAR(64) NOT NULL
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_esign_events_env ON esign_events(envelope_id)");
        // przypomnienia (modules/eSign/logic/ESignReminders.php): liczba, ostatnie, „ostatnia szansa” przed terminem
        foreach (['reminders INTEGER NOT NULL DEFAULT 0', 'reminded_at VARCHAR(19)', 'last_call_at VARCHAR(19)',
                  'otp_fails_total INTEGER NOT NULL DEFAULT 0', 'otp_issued INTEGER NOT NULL DEFAULT 0'] as $col) {
            try { db()->exec("ALTER TABLE esign_signers ADD COLUMN {$col}"); } catch (\Throwable $e) {}
        }
        try { db()->exec("ALTER TABLE esign_envelopes ADD COLUMN owner_warned_at VARCHAR(19)"); } catch (\Throwable $e) {}
    }

    // ── Odczyt ──────────────────────────────────────────────────────────────────

    public static function envelope(int $id): ?array
    {
        self::migrate();
        $e = db_one("SELECT * FROM esign_envelopes WHERE id = ?", [$id]);
        return $e ? self::expireIfDue($e) : null;
    }

    public static function byCode(string $code): ?array
    {
        self::migrate();
        $e = db_one("SELECT * FROM esign_envelopes WHERE public_code = ?", [strtoupper(trim($code))]);
        return $e ? self::expireIfDue($e) : null;
    }

    public static function envelopes(string $status = '', string $q = '', int $limit = 300): array
    {
        self::migrate();
        $w = []; $p = [];
        if ($status !== '' && isset(self::STATUSES[$status])) { $w[] = 'status = ?'; $p[] = $status; }
        if ($q !== '') { $w[] = '(title LIKE ? OR public_code LIKE ? OR id IN (SELECT envelope_id FROM esign_signers WHERE name LIKE ? OR email LIKE ?))'; array_push($p, "%$q%", "%$q%", "%$q%", "%$q%"); }
        return db_all("SELECT * FROM esign_envelopes" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY id DESC LIMIT " . (int)$limit, $p);
    }

    public static function signers(int $envId): array
    {
        return db_all("SELECT * FROM esign_signers WHERE envelope_id = ? ORDER BY ord, id", [$envId]);
    }

    public static function events(int $envId): array
    {
        return db_all("SELECT * FROM esign_events WHERE envelope_id = ? ORDER BY id", [$envId]);
    }

    /** Koperty dla źródła (np. dokument generatora). */
    public static function forSource(string $type, int $id): array
    {
        self::migrate();
        return db_all("SELECT * FROM esign_envelopes WHERE source_type = ? AND source_id = ? ORDER BY id DESC", [$type, $id]);
    }

    /** Podpisujący po tokenie z linku + jego koperta. */
    public static function byToken(string $token): ?array
    {
        self::migrate();
        if (!preg_match('/^[A-Za-z0-9_-]{30,80}$/', $token)) return null;
        $s = db_one("SELECT * FROM esign_signers WHERE token_hash = ?", [hash('sha256', $token)]);
        if (!$s) return null;
        $e = self::envelope((int)$s['envelope_id']);
        return $e ? ['signer' => $s, 'envelope' => $e] : null;
    }

    public static function path(string $rel): string { return UPLOAD_DIR . $rel; }

    // ── Tworzenie i wysyłka ─────────────────────────────────────────────────────

    /**
     * Tworzy kopertę i od razu zaprasza pierwszą grupę podpisujących.
     * $env: title, message, source_type, source_id, expires_days, original_name; $signers: [name, email, phone, auth, ord, role_label, user_id].
     * $by: ['id' => …, 'name' => …]. Zwraca id koperty.
     */
    public static function create(array $env, string $pdf, array $signers, array $by): int
    {
        self::migrate();
        if (!str_starts_with($pdf, '%PDF-')) throw new InvalidArgumentException('Dokument musi być plikiem PDF.');
        $title = trim((string)($env['title'] ?? ''));
        if ($title === '') throw new InvalidArgumentException('Podaj tytuł dokumentu.');
        $clean = self::validateSigners($signers);

        $now = self::now();
        $days = max(1, min(90, (int)($env['expires_days'] ?? 14)));
        $code = self::newCode();
        db()->beginTransaction();
        try {
            $id = db_insert('esign_envelopes', [
                'public_code' => $code, 'title' => mb_substr($title, 0, 255), 'message' => trim((string)($env['message'] ?? '')),
                'source_type' => (string)($env['source_type'] ?? 'upload'), 'source_id' => isset($env['source_id']) ? (int)$env['source_id'] : null,
                'status' => 'w_toku', 'original_path' => '', 'original_sha256' => hash('sha256', $pdf),
                'original_name' => mb_substr((string)($env['original_name'] ?? 'dokument.pdf'), 0, 255),
                'expires_at' => date('Y-m-d H:i:s', time() + $days * 86400),
                'created_by' => (int)($by['id'] ?? 0) ?: null, 'created_by_name' => (string)($by['name'] ?? ''),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $rel = self::DIR . $id . '/oryginal_' . bin2hex(random_bytes(6)) . '.pdf';
            self::write($rel, $pdf);
            db_exec("UPDATE esign_envelopes SET original_path = ? WHERE id = ?", [$rel, $id]);
            foreach ($clean as $s) {
                db_insert('esign_signers', $s + ['envelope_id' => $id, 'status' => 'czeka']);
            }
            self::event($id, null, 'utworzono', ['tytul' => $title, 'sha256' => hash('sha256', $pdf), 'przez' => (string)($by['name'] ?? ''), 'podpisujacy' => count($clean)]);
            db()->commit();
        } catch (\Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            throw $e;
        }
        self::advance($id);
        return $id;
    }

    /** Sprawdza i normalizuje listę podpisujących. */
    public static function validateSigners(array $signers): array
    {
        $out = [];
        foreach ($signers as $i => $s) {
            $name = trim((string)($s['name'] ?? ''));
            $email = trim((string)($s['email'] ?? ''));
            $phone = trim((string)($s['phone'] ?? ''));
            if ($name === '' && $email === '' && $phone === '') continue;   // pusty wiersz formularza
            $n = $i + 1;
            if ($name === '') throw new InvalidArgumentException("Podpisujący {$n}: podaj imię i nazwisko.");
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException("Podpisujący {$n} ({$name}): podaj poprawny adres e-mail — na niego idzie link do podpisu.");
            $auth = ($s['auth'] ?? 'email') === 'sms' && self::smsEnabled() ? 'sms' : 'email';   // domyślnie e-mail; SMS tylko wyjątkowo i gdy włączony
            if ($auth === 'sms') {
                $digits = preg_replace('/\D/', '', $phone);
                if (strlen($digits) < 9) throw new InvalidArgumentException("Podpisujący {$n} ({$name}): do kodu SMS potrzebny jest numer telefonu.");
            }
            $out[] = [
                'name' => mb_substr($name, 0, 190), 'email' => mb_substr($email, 0, 190), 'phone' => mb_substr($phone, 0, 40),
                'auth' => $auth, 'ord' => max(1, min(20, (int)($s['ord'] ?? 1))), 'role_label' => mb_substr(trim((string)($s['role_label'] ?? '')), 0, 120),
                'user_id' => (int)($s['user_id'] ?? 0) ?: null,
            ];
        }
        if (!$out) throw new InvalidArgumentException('Dodaj co najmniej jedną osobę podpisującą.');
        return $out;
    }

    /** Zaprasza kolejną grupę (najniższy numer kolejności wśród niepodpisanych), a gdy wszyscy podpisali — finalizuje. */
    public static function advance(int $envId): void
    {
        $e = self::envelope($envId);
        if (!$e || $e['status'] !== 'w_toku') return;
        $pending = array_values(array_filter(self::signers($envId), fn($s) => $s['status'] !== 'podpisal'));
        if (!$pending) { self::finalize($envId); return; }
        $ord = min(array_map(fn($s) => (int)$s['ord'], $pending));
        foreach ($pending as $s) {
            if ((int)$s['ord'] === $ord && $s['status'] === 'czeka') self::invite((int)$s['id']);
        }
    }

    /** Wysyła (albo ponawia) zaproszenie z nowym linkiem. Zwraca link (do pokazania osobie zalogowanej, która sama podpisuje). */
    /** $reminder — przypomnienie (inny temat i treść, zdarzenie „przypomnienie”); nowy link zastępuje poprzedni. */
    /**
     * $event — nazwa zdarzenia dla linku bez e-maila (domyślnie podpis z panelu SZO; po korekcie 'link_po_korekcie');
     * $unlock — ponowna wysyłka przez nadawcę zdejmuje blokadę po zbyt wielu błędnych / wysłanych kodach.
     */
    public static function invite(int $signerId, bool $sendMail = true, bool $reminder = false, string $event = 'link_dla_zalogowanego', bool $unlock = false): string
    {
        $s = db_one("SELECT * FROM esign_signers WHERE id = ?", [$signerId]);
        if (!$s) throw new RuntimeException('Brak podpisującego.');
        $e = self::envelope((int)$s['envelope_id']);
        if (!$e || $e['status'] !== 'w_toku') throw new RuntimeException('Koperta nie jest w trakcie podpisywania.');
        if (in_array($s['status'], ['podpisal', 'odrzucil'], true)) throw new RuntimeException('Ta osoba już ' . ($s['status'] === 'podpisal' ? 'podpisała' : 'odrzuciła') . ' dokument.');
        if (!self::orderReached((int)$e['id'], $s)) throw new RuntimeException('Ta osoba czeka na swoją kolej — zaproszenie pójdzie samo, gdy podpiszą poprzednie.');
        $token = rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
        $status = $s['status'] === 'czeka' ? 'zaproszony' : $s['status'];
        db_exec("UPDATE esign_signers SET token_hash = ?, status = ?, invited_at = COALESCE(invited_at, ?), otp_hash = NULL, otp_tries = 0"
              . ($unlock ? ", otp_fails_total = 0, otp_issued = 0" : "") . " WHERE id = ?",
            [hash('sha256', $token), $status, self::now(), $signerId]);
        $link = self::signUrl($token);
        if ($sendMail) {
            $body = self::mailInvite($e, $s, $link, $reminder);
            mail_queue_add($s['email'], $s['name'], ($reminder ? 'Przypomnienie: dokument czeka na Twój podpis — ' : 'Prośba o podpisanie dokumentu: ') . $e['title'],
                $body['html'], $body['text'], 'esign', (int)$e['id'], '', true);
            self::event((int)$e['id'], $signerId, $reminder ? 'przypomnienie' : 'zaproszenie', ['do' => self::maskEmail($s['email'])]);
        } else {
            self::event((int)$e['id'], $signerId, $event, $event === 'link_dla_zalogowanego' ? ['user_id' => (int)($s['user_id'] ?? 0)] : []);
        }
        return $link;
    }

    /**
     * Nowa wersja dokumentu w trakcie podpisywania (korekta danych): nowy PDF i skrót, złożone podpisy tracą ważność, wszyscy
     * wracają do kolejki, a zaproszenia idą od nowa (najpierw pierwsza grupa). Linki poprzedniej wersji przestają działać.
     * $exceptSignerId — ta osoba (np. ta, która właśnie poprawiła dane) dostaje nowy link bez e-maila; zwracamy go.
     */
    public static function replaceDocument(int $envId, string $pdf, array $details, ?int $exceptSignerId = null): string
    {
        $e = self::envelope($envId);
        if (!$e || $e['status'] !== 'w_toku') throw new RuntimeException('Dokument nie jest w trakcie podpisywania.');
        if (!str_starts_with($pdf, '%PDF-')) throw new RuntimeException('Nowa wersja dokumentu nie jest plikiem PDF.');
        $rel = self::DIR . $envId . '/oryginal_' . bin2hex(random_bytes(6)) . '.pdf';
        self::write($rel, $pdf);
        $sha = hash('sha256', $pdf);
        db_exec("UPDATE esign_envelopes SET original_path = ?, original_sha256 = ?, updated_at = ? WHERE id = ?", [$rel, $sha, self::now(), $envId]);
        self::event($envId, null, 'nowa_wersja', $details + ['sha256_poprzedni' => (string)$e['original_sha256'], 'sha256' => $sha]);
        foreach (self::signers($envId) as $s) {
            if ($s['status'] === 'podpisal') self::event($envId, (int)$s['id'], 'podpis_uniewazniony', ['podpisano' => (string)$s['signed_at'], 'powod' => 'korekta danych w dokumencie']);
        }
        db_exec("UPDATE esign_signers SET status = 'czeka', token_hash = NULL, otp_hash = NULL, otp_tries = 0, otp_sent_at = NULL, signed_at = NULL, opened_at = NULL,
                 doc_sha256 = NULL, sign_hash = NULL, ip = NULL, user_agent = NULL, invited_at = NULL, reminders = 0, reminded_at = NULL, last_call_at = NULL
                 WHERE envelope_id = ?", [$envId]);   // nowa wersja = nowy bieg terminów przypomnień
        // zaproszenia dla pierwszej grupy; osoba, która poprawiła dane, dostaje link od razu (bez e-maila, żeby nie dostać dwóch linków)
        $all = self::signers($envId);
        $ord = $all ? min(array_map(fn($x) => (int)$x['ord'], $all)) : 0;
        $link = '';
        foreach ($all as $s) {
            if ((int)$s['ord'] !== $ord) continue;
            if ($exceptSignerId && (int)$s['id'] === $exceptSignerId) $link = self::invite((int)$s['id'], false, false, 'link_po_korekcie');
            else self::invite((int)$s['id']);
        }
        return $link;
    }

    /** Czy kody SMS są dostępne (ustawienie esign_sms_enabled = 1, przełącznik w /podpis/panel). Domyślnie wyłączone: kod idzie e-mailem. */
    public static function smsEnabled(): bool
    {
        static $on = null;
        if ($on === null) { try { $on = (string)(db_one("SELECT value FROM settings WHERE key_ = 'esign_sms_enabled'")['value'] ?? '') === '1'; } catch (\Throwable $e) { $on = false; } }
        return $on;
    }

    public static function signUrl(string $token): string { return rtrim(APP_URL, '/') . '/podpis/' . $token; }
    public static function verifyUrl(string $code): string { return rtrim(APP_URL, '/') . '/podpis/weryfikacja?kod=' . rawurlencode($code); }

    // ── Strona podpisującego ────────────────────────────────────────────────────

    /** Czy teraz kolej tej osoby (koperta w toku, jej grupa jest najniższą niepodpisaną). */
    public static function isTurn(array $env, array $signer): bool
    {
        if ($env['status'] !== 'w_toku' || in_array($signer['status'], ['podpisal', 'odrzucil', 'czeka'], true)) return false;
        return self::orderReached((int)$env['id'], $signer);
    }

    /** Czy wszyscy z niższym numerem kolejności już podpisali. */
    private static function orderReached(int $envId, array $signer): bool
    {
        foreach (self::signers($envId) as $s) {
            if ($s['status'] !== 'podpisal' && (int)$s['ord'] < (int)$signer['ord']) return false;
        }
        return true;
    }

    public static function markOpened(array $signer): void
    {
        if ($signer['status'] !== 'zaproszony') return;
        db_exec("UPDATE esign_signers SET status = 'otworzyl', opened_at = ? WHERE id = ?", [self::now(), (int)$signer['id']]);
        self::event((int)$signer['envelope_id'], (int)$signer['id'], 'otwarto', []);
    }

    /** Wysyła kod jednorazowy. Zwraca opis kanału do pokazania („SMS na numer ***123”). */
    /**
     * Wysyła kod jednorazowy. Zwraca opis kanału do pokazania („SMS na numer ***123”).
     * $viaEmail — podpisujący prosi o kod e-mailem, bo SMS nie dochodzi: kanał zmienia się na e-mail na stałe (wpis w dzienniku,
     * karta podpisów pokaże „kod e-mail”), bez czekania na ponowienie. Gdy wysyłka SMS się nie uda, kod idzie e-mailem sam.
     */
    public static function sendOtp(array $env, array $signer, bool $viaEmail = false): string
    {
        if (!self::isTurn($env, $signer)) throw new RuntimeException('Teraz nie można podpisać tego dokumentu.');
        if ((int)($signer['otp_fails_total'] ?? 0) >= self::OTP_MAX_FAILS || (int)($signer['otp_issued'] ?? 0) >= self::OTP_MAX_ISSUED) throw new RuntimeException(self::lockedMsg());
        if ($signer['auth'] === 'sms' && !self::smsEnabled() && filter_var((string)$signer['email'], FILTER_VALIDATE_EMAIL)) self::switchToEmail($env, $signer, 'kody SMS są chwilowo wyłączone');
        $switch = $viaEmail && $signer['auth'] === 'sms';
        if ($switch && !filter_var((string)$signer['email'], FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Nie mamy Twojego adresu e-mail. Skontaktuj się z osobą, która wysłała dokument.');
        $since = time() - (int)($signer['otp_sent_at'] ?? 0);
        if (!$switch && $since < self::OTP_RESEND_AFTER) throw new RuntimeException('Kod został wysłany przed chwilą. Nowy możesz zamówić za ' . (self::OTP_RESEND_AFTER - $since) . ' s.');
        if ($switch) self::switchToEmail($env, $signer, 'na prośbę podpisującego: SMS nie dochodzi');
        $code = (string)random_int(100000, 999999);
        // limit kodów na osobę (nie zeruje się przy ponownym wysłaniu kodu) — chroni przed zgadywaniem kodu przez kogoś z samym linkiem
        $st = db()->prepare("UPDATE esign_signers SET otp_hash = ?, otp_expires = ?, otp_tries = 0, otp_sent_at = ?, otp_issued = otp_issued + 1
                             WHERE id = ? AND otp_issued < ? AND otp_fails_total < ?");
        $st->execute([self::otpHash((int)$signer['id'], $code), time() + self::OTP_TTL, time(), (int)$signer['id'], self::OTP_MAX_ISSUED, self::OTP_MAX_FAILS]);
        if ($st->rowCount() !== 1) {
            self::event((int)$env['id'], (int)$signer['id'], 'link_zablokowany', ['powod' => 'limit kodów']);
            throw new RuntimeException(self::lockedMsg());
        }
        $txt = 'Kod do podpisania dokumentu „' . mb_strimwidth((string)$env['title'], 0, 40, '…') . '”: ' . $code . '. Ważny 10 min. Nie przekazuj go nikomu.';
        $prefix = '';
        if ($signer['auth'] === 'sms' && !$switch) {
            try {
                sms_send((string)$signer['phone'], $txt, 'esign_code');
                self::event((int)$env['id'], (int)$signer['id'], 'kod_wyslany', ['kanal' => $where = 'SMS na numer ' . self::maskPhone((string)$signer['phone'])]);
                return $where;
            } catch (\Throwable $ex) {
                if (!filter_var((string)$signer['email'], FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Nie udało się wysłać SMS. Spróbuj za chwilę albo skontaktuj się z osobą, która wysłała dokument.');
                self::switchToEmail($env, $signer, 'wysyłka SMS nieudana: ' . mb_substr($ex->getMessage(), 0, 200));
                $prefix = 'SMS nie wyszedł, więc wysłaliśmy ';
            }
        }
        $html = '<p>Kod do podpisania dokumentu „' . h($env['title']) . '”:</p><p style="font-size:24px;font-weight:bold;letter-spacing:4px">' . $code . '</p><p>Kod jest ważny 10 minut. Nie przekazuj go nikomu.</p>';
        mail_queue_add((string)$signer['email'], (string)$signer['name'], 'Kod do podpisania dokumentu', $html, strip_tags(str_replace('</p>', "\n", $html)), 'esign', (int)$env['id'], '', true);
        $where = 'e-mail na adres ' . self::maskEmail((string)$signer['email']);
        self::event((int)$env['id'], (int)$signer['id'], 'kod_wyslany', ['kanal' => $where]);
        return $prefix . $where;
    }

    /** Kanał kodu SMS → e-mail dla tego podpisującego (zostaje na kolejne kody), z wpisem w dzienniku. */
    private static function switchToEmail(array $env, array &$signer, string $why): void
    {
        db_exec("UPDATE esign_signers SET auth = 'email' WHERE id = ?", [(int)$signer['id']]);
        $signer['auth'] = 'email';
        self::event((int)$env['id'], (int)$signer['id'], 'zmiana_kanalu', ['z' => 'sms', 'na' => 'e-mail', 'powod' => $why]);
    }

    /** Sprawdza kod i składa podpis. Zwraca true, gdy po tym podpisie dokument jest kompletny. */
    /** $formAck — osoba potwierdziła w okienku przed podpisem, że rozumie, czym jest forma dokumentowa (zapis w dzienniku zdarzenia „podpisano”). */
    public static function sign(array $env, array $signer, string $code, bool $readConfirmed, bool $formAck = true): bool
    {
        if (!self::isTurn($env, $signer)) throw new RuntimeException('Teraz nie można podpisać tego dokumentu.');
        if (!$readConfirmed) throw new InvalidArgumentException('Zaznacz, że zapoznałeś się z treścią dokumentu.');
        if (!$formAck) throw new InvalidArgumentException('Przed podpisem potwierdź, że rozumiesz, czym jest podpis w formie dokumentowej.');
        $s = db_one("SELECT * FROM esign_signers WHERE id = ?", [(int)$signer['id']]);
        if ((int)($s['otp_fails_total'] ?? 0) >= self::OTP_MAX_FAILS) throw new RuntimeException(self::lockedMsg());
        if (empty($s['otp_hash'])) throw new RuntimeException('Najpierw wyślij kod.');
        if ((int)$s['otp_expires'] < time()) throw new RuntimeException('Kod wygasł. Wyślij nowy.');
        // próba rezerwowana atomowo (licznik rośnie, zanim porównamy kod) — równoległe żądania nie dają więcej prób niż limit
        $st = db()->prepare("UPDATE esign_signers SET otp_tries = otp_tries + 1 WHERE id = ? AND otp_hash = ? AND otp_tries < ? AND otp_fails_total < ?");
        $st->execute([(int)$s['id'], (string)$s['otp_hash'], self::OTP_MAX_TRIES, self::OTP_MAX_FAILS]);
        if ($st->rowCount() !== 1) throw new RuntimeException('Zbyt wiele błędnych prób. Wyślij nowy kod.');
        $code = preg_replace('/\D/', '', $code);
        if (!hash_equals((string)$s['otp_hash'], self::otpHash((int)$s['id'], $code))) {
            db_exec("UPDATE esign_signers SET otp_fails_total = otp_fails_total + 1 WHERE id = ?", [(int)$s['id']]);
            self::event((int)$env['id'], (int)$s['id'], 'kod_bledny', []);
            $fresh = db_one("SELECT otp_tries, otp_fails_total FROM esign_signers WHERE id = ?", [(int)$s['id']]);
            if ((int)$fresh['otp_fails_total'] >= self::OTP_MAX_FAILS) { self::event((int)$env['id'], (int)$s['id'], 'link_zablokowany', ['powod' => 'błędne kody']); throw new RuntimeException(self::lockedMsg()); }
            $left = self::OTP_MAX_TRIES - (int)$fresh['otp_tries'];
            throw new RuntimeException('Nieprawidłowy kod.' . ($left > 0 ? " Pozostało prób: {$left}." : ' Wyślij nowy kod.'));
        }
        // podpis dotyczy dokładnie bieżącej wersji pliku — czytamy kopertę od nowa (korekta mogła ją zmienić w trakcie)
        $cur = db_one("SELECT * FROM esign_envelopes WHERE id = ?", [(int)$env['id']]);
        if (!$cur || $cur['status'] !== 'w_toku') throw new RuntimeException('Dokument nie jest już w trakcie podpisywania. Odśwież stronę.');
        $docHash = hash_file('sha256', self::path((string)$cur['original_path']));
        if (!hash_equals((string)$cur['original_sha256'], (string)$docHash)) throw new RuntimeException('Plik dokumentu nie zgadza się ze skrótem z chwili wysłania. Podpis wstrzymany — skontaktuj się z nadawcą.');
        $now = self::now(); $ip = self::ip(); $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
        $signHash = hash('sha256', json_encode([$cur['public_code'], (int)$s['id'], $s['name'], $s['email'], $s['phone'], $s['auth'], $docHash, $now, $ip, $ua], JSON_UNESCAPED_UNICODE));
        // zapis warunkowy: ten sam kod (jednorazowy), osoba jeszcze nie podpisała, koperta wciąż ta sama wersja — inaczej nic nie zapisujemy
        $st = db()->prepare("UPDATE esign_signers SET status = 'podpisal', signed_at = ?, ip = ?, user_agent = ?, doc_sha256 = ?, sign_hash = ?, otp_hash = NULL
                             WHERE id = ? AND otp_hash = ? AND status IN ('zaproszony', 'otworzyl')
                               AND EXISTS (SELECT 1 FROM esign_envelopes WHERE id = ? AND status = 'w_toku' AND original_sha256 = ?)");
        $st->execute([$now, $ip, $ua, $docHash, $signHash, (int)$s['id'], (string)$s['otp_hash'], (int)$cur['id'], $docHash]);
        if ($st->rowCount() !== 1) throw new RuntimeException('Podpis nie został zapisany: dokument zmienił się w międzyczasie albo kod był już użyty. Odśwież stronę.');
        self::event((int)$env['id'], (int)$s['id'], 'podpisano', ['sha256' => $docHash, 'kanal' => $s['auth'], 'podpis' => $signHash, 'pouczenie_forma_dokumentowa' => 'potwierdzone']);
        self::advance((int)$env['id']);
        $after = self::envelope((int)$env['id']);
        return $after && $after['status'] === 'podpisana';
    }

    public static function decline(array $env, array $signer, string $reason): void
    {
        if (!self::isTurn($env, $signer)) throw new RuntimeException('Teraz nie można odrzucić tego dokumentu.');
        $reason = trim($reason);
        if ($reason === '') throw new InvalidArgumentException('Napisz krótko, dlaczego odrzucasz dokument.');
        $now = self::now();
        db_exec("UPDATE esign_signers SET status = 'odrzucil', declined_at = ?, decline_reason = ?, ip = ?, user_agent = ? WHERE id = ?",
            [$now, mb_substr($reason, 0, 2000), self::ip(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400), (int)$signer['id']]);
        db_exec("UPDATE esign_envelopes SET status = 'odrzucona', updated_at = ? WHERE id = ?", [$now, (int)$env['id']]);
        self::event((int)$env['id'], (int)$signer['id'], 'odrzucono', ['powod' => $reason, 'tozsamosc' => 'link do podpisu, bez kodu jednorazowego']);
        self::syncRegistry((int)$env['id'], 'odrzucona');
        self::notifyOwner($env, 'Dokument odrzucony: ' . $env['title'], $signer['name'] . ' odrzucił(a) dokument „' . $env['title'] . '”. Powód: ' . $reason);
    }

    public static function cancel(int $envId, array $by, string $reason = ''): void
    {
        $e = self::envelope($envId);
        if (!$e || $e['status'] !== 'w_toku') throw new RuntimeException('Można anulować tylko dokument w trakcie podpisywania.');
        db_exec("UPDATE esign_envelopes SET status = 'anulowana', updated_at = ? WHERE id = ?", [self::now(), $envId]);
        db_exec("UPDATE esign_signers SET token_hash = NULL, otp_hash = NULL WHERE envelope_id = ? AND status <> 'podpisal'", [$envId]);
        self::event($envId, null, 'anulowano', ['przez' => (string)($by['name'] ?? ''), 'powod' => $reason]);
        self::syncRegistry($envId, 'anulowana');
    }

    // ── Finalizacja: karta podpisów + pieczęć systemowa ─────────────────────────

    public static function finalize(int $envId): void
    {
        $e = self::envelope($envId);
        if (!$e || $e['status'] !== 'w_toku') return;
        // blokada przed podwójną finalizacją przy równoległych podpisach
        $st = db()->prepare("UPDATE esign_envelopes SET status = 'podpisana', completed_at = ?, updated_at = ? WHERE id = ? AND status = 'w_toku'");
        $st->execute([self::now(), self::now(), $envId]);
        if ($st->rowCount() !== 1) return;
        self::event($envId, null, 'wszyscy_podpisali', []);
        try {
            self::produceFinal($envId);
        } catch (\Throwable $ex) {
            // podpisy są złożone (status „podpisana”), ale pliku końcowego nie ma — nadawca i administrator muszą o tym wiedzieć
            error_log('[esign] finalizacja #' . $envId . ': ' . $ex->getMessage());
            self::event($envId, null, 'finalizacja_blad', ['blad' => $ex->getMessage()]);
            $e = self::envelope($envId);
            self::notifyOwner($e, 'Błąd składania podpisanego dokumentu: ' . $e['title'],
                'Wszystkie osoby podpisały dokument „' . $e['title'] . '”, ale system nie złożył pliku końcowego (' . mb_substr($ex->getMessage(), 0, 200) . '). Podpisane egzemplarze NIE zostały wysłane. Administrator może użyć „Złóż ponownie” w szczegółach dokumentu.', true, true);
        }
    }

    /**
     * Plik końcowy: oryginał + certyfikat podpisów, pieczęć elektroniczna, zapis, wysyłka egzemplarzy, zdarzenia po zawarciu.
     * Gdy pieczęć się nie uda, składamy plik jeszcze raz z certyfikatem, który mówi, że pieczęci nie ma (bez fałszywych twierdzeń),
     * i powiadamiamy nadawcę. Rzuca wyjątek, gdy nie da się złożyć pliku.
     */
    private static function produceFinal(int $envId): void
    {
        $e = db_one("SELECT * FROM esign_envelopes WHERE id = ?", [$envId]);
        $signers = self::signers($envId);
        $seal = '';
        try {
            [$pdf, $seal] = self::seal(self::buildFinal($e, $signers, true), $e);
        } catch (\Throwable $ex) {
            error_log('[esign] pieczęć systemowa: ' . $ex->getMessage());
            self::event($envId, null, 'pieczec_blad', ['blad' => $ex->getMessage()]);
            $pdf = self::buildFinal($e, $signers, false);
            self::notifyOwner($e, 'Dokument bez pieczęci: ' . $e['title'], 'Dokument „' . $e['title'] . '” podpisały wszystkie osoby, ale nie udało się opatrzyć go pieczęcią elektroniczną (' . mb_substr($ex->getMessage(), 0, 200) . '). Egzemplarze wysłano bez pieczęci; certyfikat podpisów to opisuje.', true, true);
        }
        $rel = self::DIR . $envId . '/podpisany_' . bin2hex(random_bytes(6)) . '.pdf';
        self::write($rel, $pdf);
        $sha = hash('sha256', $pdf);
        db_exec("UPDATE esign_envelopes SET final_path = ?, final_sha256 = ?, seal_info = ? WHERE id = ?", [$rel, $sha, $seal, $envId]);
        self::event($envId, null, 'dokument_koncowy', ['sha256' => $sha, 'pieczec' => $seal !== '' ? 'tak' : 'nie']);
        self::sendFinal(array_merge($e, ['final_path' => $rel, 'final_sha256' => $sha]), $signers, $seal !== '');
        self::onCompleted($e);
    }

    /**
     * Ponowne złożenie pliku końcowego — tylko gdy go brak (błąd finalizacji) albo nie ma pieczęci (błąd pieczęci). Zawsze przy
     * statusie „podpisana”: bez przełączania statusu (nie wygasa po terminie) i bez zmiany daty zakończenia. Gotowego, opieczętowanego
     * dokumentu nie składamy drugi raz, bo egzemplarze stron przestałyby się zgadzać z systemem.
     */
    public static function rebuildFinal(int $envId): void
    {
        $e = db_one("SELECT * FROM esign_envelopes WHERE id = ?", [$envId]);
        if (!$e || $e['status'] !== 'podpisana') throw new RuntimeException('Dokument nie jest podpisany przez wszystkich.');
        if (!empty($e['final_path']) && !empty($e['seal_info'])) throw new RuntimeException('Dokument końcowy z pieczęcią już istnieje i został doręczony stronom — nie składamy go ponownie.');
        self::event($envId, null, 'odbudowa', ['powod' => empty($e['final_path']) ? 'brak pliku końcowego' : 'brak pieczęci']);
        self::produceFinal($envId);
    }

    /** Oryginał + certyfikat podpisów (mPDF z importem stron oryginału, z zachowaniem orientacji każdej strony). */
    public static function buildFinal(array $e, array $signers, bool $sealed = true): string
    {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $tmp = UPLOAD_DIR . 'mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavusans', 'tempDir' => $tmp,
                             'margin_left' => 18, 'margin_right' => 18, 'margin_top' => 16, 'margin_bottom' => 18]);
        $m->SetTitle($e['title']);
        $m->SetCreator('SZO — podpis w formie dokumentowej');
        $n = $m->setSourceFile(self::path((string)$e['original_path']));
        for ($i = 1; $i <= $n; $i++) {
            $tpl = $m->importPage($i);
            $size = $m->getTemplateSize($tpl);
            // mPDF: 'sheet-size' w układzie pionowym [krótszy, dłuższy], orientację wybiera 'orientation' (inaczej strona pozioma jest przycinana)
            $w = (float)$size['width']; $hh = (float)$size['height'];
            $m->AddPageByArray(['orientation' => $w > $hh ? 'L' : 'P', 'sheet-size' => [min($w, $hh), max($w, $hh)],
                                'margin-left' => 0, 'margin-right' => 0, 'margin-top' => 0, 'margin-bottom' => 0]);
            $m->useTemplate($tpl, 0, 0, $w, $hh);
        }
        $m->AddPageByArray(['sheet-size' => 'A4', 'orientation' => 'P', 'margin-left' => 16, 'margin-right' => 16, 'margin-top' => 14, 'margin-bottom' => 22, 'margin-footer' => 6]);
        // kody rejestru tylko na kartach (stopkę mPDF pisze przy zamknięciu strony, więc ustawiona po AddPage nie trafia na strony oryginału)
        require_once dirname(__DIR__, 2) . '/doc_registry/lib/MpdfCodesFooter.php';
        MpdfCodesFooter::apply($m, DocPurpose::with('ezd', fn() => DocRegistry::printCodes('esign', (string)$e['public_code'], 'Podpis w formie dokumentowej: ' . $e['title'], '/podpis/panel/' . (int)$e['id'])),
            'Certyfikat podpisów · nr ' . $e['public_code']);
        $m->WriteHTML(self::evidenceHtml($e, $signers, $n, $sealed));
        $m->AddPage();
        $m->WriteHTML(self::journalHtml($e, $signers));
        return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    /** Treść oświadczenia, które każda osoba zaznacza przed podpisem (strona podpisu i karta podpisów). */
    public const DECLARATION = 'Zapoznałem(-am) się z treścią dokumentu i składam pod nim oświadczenie woli w formie dokumentowej.';
    /** Pouczenie potwierdzane w okienku przed podpisem (skrót do karty podpisów). */
    public const FORM_NOTICE = 'Rozumiem, czym jest podpis w formie dokumentowej: wpisanie kodu jest moim podpisem i wiąże mnie treścią dokumentu; nie jest to kwalifikowany podpis elektroniczny.';

    public const EVENT_LABELS = [
        'utworzono' => 'Dokument przygotowany do podpisu', 'zaproszenie' => 'Wysłano zaproszenie do podpisu', 'przypomnienie' => 'Wysłano przypomnienie',
        'link_dla_zalogowanego' => 'Otwarto podpis z panelu SZO', 'otwarto' => 'Otwarto dokument', 'kod_wyslany' => 'Wysłano kod jednorazowy',
        'kod_bledny' => 'Wpisano błędny kod', 'podpisano' => 'Złożono podpis', 'odrzucono' => 'Odrzucono dokument', 'wszyscy_podpisali' => 'Podpisały wszystkie osoby',
        'termin_nadawca' => 'Ostrzeżenie nadawcy przed terminem', 'zmiana_danych_osoby' => 'Zmiana imienia i nazwiska osoby (korekta)', 'link_po_korekcie' => 'Nowy link po korekcie danych', 'link_zablokowany' => 'Link wstrzymany (limit kodów)',
        'anulowano' => 'Anulowano', 'wygasla' => 'Upłynął termin podpisu', 'zmiana_kanalu' => 'Kod przełączony na e-mail', 'nowa_wersja' => 'Korekta danych — nowa wersja dokumentu',
        'podpis_uniewazniony' => 'Podpis unieważniony (nowa wersja)', 'dokument_koncowy' => 'Złożono dokument końcowy z pieczęcią',
    ];

    /** Informacja o przetwarzaniu danych przy podpisie (art. 13 RODO) — strona podpisu i karta podpisów. @return list<string> */
    public static function privacyNotice(): array
    {
        $org = defined('ORG_NAME') ? ORG_NAME : 'Fundacja Edukacji Empatii Rozwoju „FEER”';
        $mail = function_exists('org_setting') ? (trim(org_setting('org_email')) ?: 'kontakt@feer.pl') : 'kontakt@feer.pl';
        return [
            'Administratorem danych jest ' . $org . ', kontakt: ' . $mail . '.',
            'Przy podpisie przetwarzamy: imię i nazwisko, adres e-mail, numer telefonu (gdy kod idzie SMS-em), adres IP, informacje o przeglądarce, czas czynności i skrót dokumentu.',
            'Cel i podstawa: zawarcie i wykonanie umowy (art. 6 ust. 1 lit. b RODO) oraz wykazanie, kto i kiedy złożył oświadczenie, i obrona przed roszczeniami — prawnie uzasadniony interes administratora (art. 6 ust. 1 lit. f RODO).',
            'Dane przechowujemy razem z dokumentem: przez okres jego przechowywania wynikający z przepisów, nie krócej niż do upływu terminu przedawnienia roszczeń.',
            'Odbiorcy: dostawcy usług poczty elektronicznej, SMS i hostingu działający na zlecenie administratora; pozostałe osoby podpisujące ten dokument otrzymują certyfikat podpisów.',
            'Masz prawo dostępu do danych, ich sprostowania, ograniczenia przetwarzania, sprzeciwu oraz skargi do Prezesa Urzędu Ochrony Danych Osobowych.',
        ];
    }

    /** Czas z oznaczeniem strefy właściwym dla tej chwili (CET zimą, CEST latem). */
    private static function tzTime($d): string
    {
        if (!$d) return '—';
        $t = (int)strtotime((string)$d);
        return date('d.m.Y, H:i:s', $t) . ' ' . date('T', $t);
    }

    /** Fakty o podpisie danej osoby z dziennika: kanał linku (e-mail / panel / po korekcie) i czy zapisano pouczenie. */
    private static function signerFacts(int $envId, int $signerId): array
    {
        $link = 'email'; $ack = false;
        foreach (self::events($envId) as $ev) {
            if ((int)$ev['signer_id'] !== $signerId) continue;
            if (in_array($ev['event'], ['zaproszenie', 'przypomnienie'], true)) $link = 'email';
            elseif ($ev['event'] === 'link_dla_zalogowanego') $link = 'panel';
            elseif ($ev['event'] === 'link_po_korekcie') $link = 'korekta';
            elseif ($ev['event'] === 'podpisano') { $d = json_decode((string)$ev['details'], true) ?: []; $ack = ($d['pouczenie_forma_dokumentowa'] ?? '') === 'potwierdzone'; }
        }
        return ['link' => $link, 'ack' => $ack];
    }

    private const CERT_CSS = '<style>
        body{font-family:dejavusans;font-size:8.2pt;color:#1b1f24;line-height:1.3}
        .hd td{vertical-align:top}
        .org{font-size:7pt;letter-spacing:1.4pt;text-transform:uppercase;color:#4a5260}
        h1{font-size:15pt;margin:1mm 0 0.5mm;color:#0B2A5B;font-weight:bold}
        .sub{font-size:8.5pt;color:#4a5260}
        .rule{border-top:0.8mm solid #0B2A5B;margin:2.5mm 0 3mm}
        .st{font-weight:bold;color:#1f5f38;font-size:9pt}
        .st.warn{color:#8a5a00}
        h2{font-size:8.5pt;color:#0B2A5B;text-transform:uppercase;letter-spacing:0.9pt;margin:3.5mm 0 1.5mm}
        table.kv{border-collapse:collapse;width:100%} table.kv th{width:34mm;text-align:left;font-weight:normal;color:#4a5260;padding:0.9mm 2mm 0.9mm 0;vertical-align:top}
        table.kv td{padding:0.9mm 0;vertical-align:top}
        table.sg{border-collapse:collapse;width:100%} table.sg th{background:#0B2A5B;color:#fff;text-align:left;font-size:7.4pt;padding:1.2mm 1.5mm;font-weight:bold}
        table.sg td{font-size:7.6pt;padding:1.4mm 1.5mm;border-bottom:0.25mm solid #cfd4dc;vertical-align:top}
        .mono{font-family:dejavusansmono;font-size:6.6pt;color:#333}
        .muted{color:#4a5260;font-size:7.3pt}
        .law{font-size:7.3pt;color:#30363d} .law div{padding-bottom:1mm}
        table.log{border-collapse:collapse;width:100%} table.log th{background:#eef2f7;text-align:left;font-size:7.2pt;padding:0.9mm 1.4mm;border-bottom:0.3mm solid #b9c2cf}
        table.log td{font-size:7.2pt;padding:0.7mm 1.4mm;border-bottom:0.2mm solid #e1e5eb;vertical-align:top}
    </style>';

    /**
     * Certyfikat podpisów (jedna strona A4): numer i QR, dokument i jego skrót, tabela osób (osoba, e-mail, czas, IP, sposób
     * potwierdzenia), krótka podstawa prawna (art. 77² i 77³ k.c., pieczęć z eIDAS — tylko gdy plik ją ma). Twierdzenia wynikają
     * z zapisów w dzienniku (kanał linku, pouczenie), nie z założeń. Dziennik zdarzeń i informacja RODO: journalHtml().
     */
    public static function evidenceHtml(array $e, array $signers, int $pages, bool $sealed = true): string
    {
        $org = defined('ORG_NAME') ? ORG_NAME : 'Fundacja Edukacji Empatii Rozwoju „FEER”';
        $verify = self::verifyUrl((string)$e['public_code']);
        $mono = fn(string $v, int $w = 32) => '<span class="mono">' . h(trim(chunk_split($v, $w, ' '))) . '</span>';
        $ua = function (string $u): string {
            $b = preg_match('/(Edg|OPR|Firefox|Chrome|Safari)\/([\d.]+)/', $u, $m) ? str_replace(['Edg', 'OPR'], ['Edge', 'Opera'], $m[1]) . ' ' . strtok($m[2], '.') : '';
            $o = preg_match('/Windows NT|Mac OS X|Android|iPhone|iPad|Linux/', $u, $m2) ? strtr($m2[0], ['Windows NT' => 'Windows', 'Mac OS X' => 'macOS']) : '';
            return trim($b . ($o !== '' ? ', ' . $o : '')) ?: mb_strimwidth($u, 0, 40, '…');
        };
        $linkTxt = ['email' => 'imienny link e-mailem', 'panel' => 'link z panelu SZO po zalogowaniu', 'korekta' => 'nowy link po korekcie danych'];
        $allAck = true;

        $h = self::CERT_CSS . '<table class="hd" width="100%"><tr><td>'
           . '<div class="org">' . h($org) . '</div><h1>Certyfikat podpisów</h1>'
           . '<div class="sub">Oświadczenia złożone w formie dokumentowej (art. 77<sup>2</sup> Kodeksu cywilnego)</div></td>'
           . '<td style="width:30mm;text-align:right"><barcode code="' . h($verify) . '" type="QR" size="0.75" error="M" disableborder="1" /></td></tr></table>'
           . '<div class="rule"></div>'
           . '<div class="st">✔ Dokument podpisały wszystkie osoby (' . count($signers) . ') · zakończono ' . h(self::tzTime($e['completed_at'])) . '</div>';

        $h .= '<h2>Dokument</h2><table class="kv">'
            . '<tr><th>Tytuł</th><td><b>' . h($e['title']) . '</b></td></tr>'
            . '<tr><th>Numer weryfikacyjny</th><td><b>' . h($e['public_code']) . '</b> · ' . h($verify) . '</td></tr>'
            . '<tr><th>Treść podpisana</th><td>strony 1–' . $pages . ' tego pliku; plik oryginalny „' . h((string)$e['original_name']) . '” (załączony do wiadomości z egzemplarzem)</td></tr>'
            . '<tr><th>SHA-256 oryginału</th><td>' . $mono((string)$e['original_sha256']) . '</td></tr>'
            . '<tr><th>Nadawca</th><td>' . h(($e['created_by_name'] !== '' ? $e['created_by_name'] . ', ' : '') . $org) . ' · wysłano ' . h(self::tzTime($e['created_at'])) . '</td></tr>'
            . '</table>';

        $h .= '<h2>Osoby podpisujące</h2><table class="sg"><tr><th style="width:5mm">#</th><th>Osoba</th><th style="width:33mm">Podpisano</th><th style="width:38mm">Potwierdzenie</th><th style="width:30mm">IP · przeglądarka</th></tr>';
        foreach ($signers as $i => $s) {
            $f = self::signerFacts((int)$e['id'], (int)$s['id']);
            $allAck = $allAck && $f['ack'];
            $code = $s['auth'] === 'sms' ? 'kod SMS (' . self::maskPhone((string)$s['phone']) . ')' : 'kod e-mailem';
            $ok = hash_equals((string)$e['original_sha256'], (string)$s['doc_sha256']);
            $h .= '<tr><td>' . ($i + 1) . '</td><td><b>' . h($s['name']) . '</b>' . ($s['role_label'] !== '' ? '<br><span class="muted">' . h($s['role_label']) . '</span>' : '')
                . '<br>' . h((string)$s['email']) . '</td>'
                . '<td><b>' . h(self::tzTime($s['signed_at'])) . '</b></td>'
                . '<td>' . h($linkTxt[$f['link']] ?? $linkTxt['email']) . ' + ' . h($code) . '<br><span class="muted">' . ($f['ack'] ? 'pouczenie o formie dokumentowej przyjęte' : 'pouczenie nie zarejestrowane') . ($ok ? ' · treść zgodna' : ' · <b>treść niezgodna</b>') . '</span></td>'
                . '<td>' . h((string)$s['ip']) . '<br><span class="muted">' . h($ua((string)$s['user_agent'])) . '</span></td></tr>'
                . '<tr><td></td><td colspan="4" class="muted">identyfikator podpisu ' . $mono((string)$s['sign_hash'], 64) . '</td></tr>';
        }
        $h .= '</table>';

        $h .= '<h2>Podstawa prawna</h2><div class="law">'
            . '<div><b>Forma dokumentowa.</b> Do zachowania formy dokumentowej wystarcza złożenie oświadczenia woli w postaci dokumentu w sposób umożliwiający ustalenie osoby składającej oświadczenie (art. 77<sup>2</sup> k.c.); dokumentem jest nośnik informacji umożliwiający zapoznanie się z jej treścią (art. 77<sup>3</sup> k.c.).</div>'
            . '<div><b>Ustalenie osoby.</b> Każda osoba otworzyła dokument z przypisanego jej linku i potwierdziła oświadczenie „' . h(self::DECLARATION) . '” jednorazowym kodem wysłanym na jej adres e-mail albo numer telefonu (kod ważny 10 minut, przypisany tej osobie i tej wersji dokumentu).'
            . ($allAck ? ' Przed podpisem każda osoba przyjęła pouczenie: „' . h(self::FORM_NOTICE) . '”' : '') . '</div>'
            . ($sealed
                ? '<div><b>Integralność.</b> Plik opatrzono pieczęcią elektroniczną ' . h($org) . ' (art. 3 pkt 25 rozporządzenia eIDAS nr 910/2014); pieczęci nie można odmówić skutku prawnego ani dopuszczalności jako dowodu tylko dlatego, że nie jest kwalifikowana (art. 35 ust. 1 eIDAS). Każdą zmianę pliku pokaże czytnik PDF w panelu podpisów.</div>'
                : '<div><b>Integralność.</b> Pliku nie opatrzono pieczęcią elektroniczną (błąd techniczny przy jej składaniu). Zgodność egzemplarza potwierdzisz, porównując jego skrót SHA-256 na stronie weryfikacji.</div>')
            . '<div><b>Ograniczenia.</b> To nie jest kwalifikowany podpis elektroniczny ani podpis zaufany; nie zastępuje formy pisemnej, gdy przepisy jej wymagają. Każda osoba otrzymała ten plik e-mailem (trwały nośnik).</div>'
            . '</div><div class="muted" style="margin-top:2mm">Dziennik zdarzeń i informacja o ochronie danych — na następnej stronie. Sprawdzenie: zeskanuj kod QR albo wpisz numer <b>' . h($e['public_code']) . '</b> na stronie weryfikacji.</div>';
        return $h;
    }

    /** Dziennik zdarzeń (łańcuch skrótów) i informacja RODO — strona po certyfikacie. */
    public static function journalHtml(array $e, array $signers): string
    {
        $names = []; foreach ($signers as $s) $names[(int)$s['id']] = $s['name'];
        $h = self::CERT_CSS . '<div class="org">Certyfikat podpisów · nr ' . h($e['public_code']) . '</div><h1 style="font-size:12pt">Dziennik zdarzeń</h1><div class="rule"></div>'
           . '<table class="log"><tr><th style="width:38mm">Czas</th><th>Zdarzenie</th><th style="width:40mm">Osoba</th><th style="width:26mm">Adres IP</th></tr>';
        foreach (self::events((int)$e['id']) as $ev) {
            if (in_array($ev['event'], ['dokument_koncowy', 'wyslano_egzemplarze', 'pieczec_blad', 'finalizacja_blad', 'hak_blad', 'umowa_blad', 'odbudowa'], true)) continue;
            $h .= '<tr><td>' . h(self::tzTime($ev['at'])) . '</td><td>' . h(self::EVENT_LABELS[$ev['event']] ?? $ev['event']) . '</td><td>'
                . h($names[(int)$ev['signer_id']] ?? ($ev['event'] === 'utworzono' ? (string)$e['created_by_name'] : '—')) . '</td><td>' . h($ev['ip'] === 'cli' ? 'system' : (string)$ev['ip']) . '</td></tr>';
        }
        $last = (string)(db_one("SELECT hash FROM esign_events WHERE envelope_id = ? ORDER BY id DESC LIMIT 1", [(int)$e['id']])['hash'] ?? '');
        $h .= '</table><div class="muted" style="margin-top:1.5mm">Każdy wpis zawiera skrót wpisu poprzedniego (łańcuch SHA-256), więc zmianę dowolnego wpisu w systemie da się wykryć. Ostatni skrót w chwili złożenia dokumentu: <span class="mono">' . h($last) . '</span></div>';
        $h .= '<h2>Ochrona danych przy podpisie</h2><div class="law">' . implode('', array_map(fn($p) => '<div>' . h($p) . '</div>', self::privacyNotice())) . '</div>';
        return $h;
    }

    /** Pieczęć systemowa. Certyfikat: certs/esign-seal.crt/.key (np. pieczęć kwalifikowana), inaczej certyfikat instalacyjny aplikacji. */
    public static function seal(string $pdf, array $e): array
    {
        $dir = dirname(__DIR__, 3) . '/certs/';
        [$crt, $key] = is_file($dir . 'esign-seal.crt') && is_file($dir . 'esign-seal.key') ? [$dir . 'esign-seal.crt', $dir . 'esign-seal.key'] : [$dir . 'app.crt', $dir . 'app.key'];
        if (!is_file($crt) || !is_file($key)) throw new RuntimeException('Brak certyfikatu do pieczęci (certs/app.crt).');
        $pass = (string)(db_one("SELECT value FROM settings WHERE key_ = 'esign_seal_key_pass'")['value'] ?? '');
        $chain = is_file($dir . 'esign-seal-chain.pem') ? (string)file_get_contents($dir . 'esign-seal-chain.pem') : '';
        $certPem = (string)file_get_contents($crt);
        $org = defined('ORG_NAME') ? ORG_NAME : 'FEER';
        $out = PdfSealer::sign($pdf, $certPem, (string)file_get_contents($key), $pass,
            ['name' => $org . ' - SZO', 'reason' => 'Pieczęć systemowa: dokument podpisany w formie dokumentowej, nr ' . $e['public_code'], 'location' => 'SZO', 'contact' => rtrim(APP_URL, '/')], $chain);
        $x = openssl_x509_parse($certPem) ?: [];
        $info = json_encode(['cn' => $x['subject']['CN'] ?? '', 'serial' => $x['serialNumberHex'] ?? '', 'valid_to' => isset($x['validTo_time_t']) ? date('Y-m-d', $x['validTo_time_t']) : '',
                             'plik' => basename($crt), 'at' => self::now()], JSON_UNESCAPED_UNICODE);
        return [$out, (string)$info];
    }

    private static function sendFinal(array $e, array $signers, bool $sealed = true): void
    {
        $att = [['path' => $e['final_path'], 'name' => self::fileName($e['title']) . '_podpisany.pdf', 'mime' => 'application/pdf', 'size' => (int)@filesize(self::path($e['final_path']))]];
        // oryginał, na który złożono podpisy — strony mogą same sprawdzić jego skrót SHA-256 z certyfikatu
        if (!empty($e['original_path']) && is_file(self::path((string)$e['original_path']))) {
            $att[] = ['path' => $e['original_path'], 'name' => self::fileName($e['title']) . '_oryginal.pdf', 'mime' => 'application/pdf', 'size' => (int)filesize(self::path((string)$e['original_path']))];
        }
        $to = [];
        foreach ($signers as $s) $to[strtolower($s['email'])] = $s['name'];
        if (!empty($e['created_by'])) {
            $u = db_one("SELECT email, name FROM users WHERE id = ?", [(int)$e['created_by']]);
            if ($u && !empty($u['email'])) $to[strtolower($u['email'])] ??= (string)$u['name'];
        }
        $html = '<p>Dokument „' . h($e['title']) . '” został podpisany przez wszystkie osoby.</p>'
            . '<p>W załączniku: podpisany plik PDF z certyfikatem podpisów' . ($sealed ? ' i pieczęcią elektroniczną' : '') . ' oraz plik oryginalny, na który złożono podpisy (jego skrót SHA-256 jest w certyfikacie). '
            . 'Numer weryfikacyjny: <b>' . h($e['public_code']) . '</b>, sprawdzenie: <a href="' . h(self::verifyUrl($e['public_code'])) . '">' . h(self::verifyUrl($e['public_code'])) . '</a>.</p><p>Zachowaj te pliki — to Twój egzemplarz.</p>';
        foreach ($to as $mail => $name) {
            mail_queue_add($mail, $name, 'Podpisany dokument: ' . $e['title'], $html, strip_tags(str_replace('</p>', "\n\n", $html)), 'esign', (int)$e['id'], '', false, $att);
        }
        self::event((int)$e['id'], null, 'wyslano_egzemplarze', ['adresatow' => count($to)]);
    }

    /** Po podpisaniu: status źródła (dokument generatora → „Podpisany”). */
    private static function onCompleted(array $e): void
    {
        self::syncRegistry((int)$e['id'], 'podpisana');
        if ($e['source_type'] === 'gen_doc' && !empty($e['source_id'])) {
            try { db_exec("UPDATE gen_documents SET status = 'podpisany' WHERE id = ?", [(int)$e['source_id']]); } catch (\Throwable $ex) {}
        }
        if (str_starts_with((string)$e['source_type'], 'contract_') && !empty($e['source_id'])) {   // umowa z modułu Umowy → plik potwierdzenia
            try { require_once __DIR__ . '/ESignContracts.php'; ESignContracts::onSigned($e); }
            catch (\Throwable $ex) { error_log('[esign] umowa: ' . $ex->getMessage()); self::event((int)$e['id'], null, 'umowa_blad', ['blad' => $ex->getMessage()]); }
        }
        self::notifyOwner($e, 'Dokument podpisany: ' . $e['title'], 'Wszystkie osoby podpisały dokument „' . $e['title'] . '”.', false);
    }

    /**
     * Status umowy w Rejestrze Umów dla typów z własnych modułów (CONTRACT_REGISTRY_EXTRA z 'esign_col', includes/functions.php):
     * podpisana → „podpisana”, odrzucona/anulowana → „anulowana”, wygasła → „wygasła”.
     * 'esign_hook' => [plik względem modules/, klasa] — Klasa::onEsign($envId, $envStatus) po zmianie statusu każdej koperty
     * (np. zestawienie po zawarciu umowy, upoważnienia); błąd haka nie przerywa podpisu.
     */
    public static function syncRegistry(int $envId, string $envStatus): void
    {
        if (!defined('CONTRACT_REGISTRY_EXTRA')) return;
        $map = ['podpisana' => 'podpisana', 'odrzucona' => 'anulowana', 'anulowana' => 'anulowana', 'wygasla' => 'wygasła'];
        if (!isset($map[$envStatus])) return;
        foreach (CONTRACT_REGISTRY_EXTRA as $x) {
            if (empty($x['esign_col'])) continue;
            try {
                db_exec("UPDATE {$x['table']} SET status = ?, updated_at = ? WHERE {$x['esign_col']} = ?", [$map[$envStatus], self::now(), $envId]);
            } catch (\Throwable $ex) {}
            if (!empty($x['esign_hook'])) {
                try {
                    require_once dirname(__DIR__, 2) . '/' . $x['esign_hook'][0];
                    $x['esign_hook'][1]::onEsign($envId, $envStatus);
                } catch (\Throwable $ex) {
                    error_log('[esign] hak ' . $x['esign_hook'][1] . ': ' . $ex->getMessage());
                    self::event($envId, null, 'hak_blad', ['blad' => $ex->getMessage()]);
                }
            }
        }
    }

    /** $admins — także do aktywnych administratorów (błędy wymagające działania: brak pliku końcowego, brak pieczęci). */
    private static function notifyOwner(array $e, string $subject, string $text, bool $mail = true, bool $admins = false): void
    {
        if (!$mail) return;
        $to = [];
        if (!empty($e['created_by'])) {
            $u = db_one("SELECT email, name FROM users WHERE id = ?", [(int)$e['created_by']]);
            if ($u && !empty($u['email'])) $to[strtolower((string)$u['email'])] = (string)$u['name'];
        }
        if ($admins) {
            try { foreach (db_all("SELECT email, name FROM users WHERE role = 'admin' AND is_active = 1 AND email <> ''") as $a) $to[strtolower((string)$a['email'])] ??= (string)$a['name']; } catch (\Throwable $ex) {}
        }
        $link = rtrim(APP_URL, '/') . '/podpis/panel/' . (int)$e['id'];
        foreach ($to as $mailTo => $name) {
            mail_queue_add($mailTo, $name, $subject, '<p>' . h($text) . '</p><p><a href="' . h($link) . '">Szczegóły w SZO</a></p>', $text . "\n\n" . $link, 'esign', (int)$e['id']);
        }
    }

    // ── Pomocnicze ──────────────────────────────────────────────────────────────

    /** Wygasa kopertę po terminie. */
    private static function expireIfDue(array $e): array
    {
        if ($e['status'] === 'w_toku' && !empty($e['expires_at']) && strtotime((string)$e['expires_at']) < time()) {
            db_exec("UPDATE esign_envelopes SET status = 'wygasla', updated_at = ? WHERE id = ? AND status = 'w_toku'", [self::now(), (int)$e['id']]);
            self::event((int)$e['id'], null, 'wygasla', []);
            self::syncRegistry((int)$e['id'], 'wygasla');
            $e['status'] = 'wygasla';
        }
        return $e;
    }

    /** Zdarzenie w dzienniku z łańcuchem skrótów (każde zdarzenie zawiera skrót poprzedniego). */
    public static function event(int $envId, ?int $signerId, string $event, array $details): void
    {
        // odczyt poprzedniego skrótu i zapis w jednej transakcji zapisu — równoległe żądania nie rozwidlają łańcucha
        $own = !db()->inTransaction();
        if ($own) { DB_TYPE === 'sqlite' ? db()->exec('BEGIN IMMEDIATE') : db()->beginTransaction(); }
        try {
            self::eventInsert($envId, $signerId, $event, $details);
            if ($own) { DB_TYPE === 'sqlite' ? db()->exec('COMMIT') : db()->commit(); }
        } catch (\Throwable $ex) {
            if ($own) { try { DB_TYPE === 'sqlite' ? db()->exec('ROLLBACK') : db()->rollBack(); } catch (\Throwable $e2) {} }
            throw $ex;
        }
    }

    private static function eventInsert(int $envId, ?int $signerId, string $event, array $details): void
    {
        $prev = db_one("SELECT hash FROM esign_events WHERE envelope_id = ? ORDER BY id DESC LIMIT 1" . (DB_TYPE === 'sqlite' ? '' : ' FOR UPDATE'), [$envId])['hash'] ?? '';
        $at = self::now(); $ip = PHP_SAPI === 'cli' ? 'cli' : self::ip(); $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
        $det = json_encode($details, JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $prev . '|' . $envId . '|' . (int)$signerId . '|' . $event . '|' . $det . '|' . $at . '|' . $ip . '|' . $ua);
        db_insert('esign_events', ['envelope_id' => $envId, 'signer_id' => $signerId, 'event' => $event, 'details' => $det, 'ip' => $ip, 'user_agent' => $ua, 'at' => $at, 'prev_hash' => $prev ?: null, 'hash' => $hash]);
    }

    /** Sprawdza ciągłość łańcucha zdarzeń. */
    public static function chainOk(int $envId): bool
    {
        $prev = '';
        foreach (self::events($envId) as $ev) {
            $h = hash('sha256', $prev . '|' . $envId . '|' . (int)$ev['signer_id'] . '|' . $ev['event'] . '|' . $ev['details'] . '|' . $ev['at'] . '|' . $ev['ip'] . '|' . $ev['user_agent']);
            if (!hash_equals($h, (string)$ev['hash']) || (string)($ev['prev_hash'] ?? '') !== $prev) return false;
            $prev = $h;
        }
        return true;
    }

    private static function lockedMsg(): string
    {
        return 'Ze względów bezpieczeństwa podpis z tego linku jest wstrzymany (zbyt wiele kodów albo błędnych prób). Poproś osobę, która wysłała dokument, o ponowne wysłanie zaproszenia.';
    }

    private static function otpHash(int $signerId, string $code): string
    {
        return hash_hmac('sha256', $signerId . ':' . $code, defined('APP_KEY') ? (string)APP_KEY : 'esign');
    }

    private static function newCode(): string
    {
        $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $c = '';
            for ($i = 0; $i < 10; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)];
            $c = substr($c, 0, 5) . '-' . substr($c, 5);
        } while (db_one("SELECT 1 FROM esign_envelopes WHERE public_code = ?", [$c]));
        return $c;
    }

    private static function write(string $rel, string $bytes): void
    {
        $f = self::path($rel);
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0750, true);
        if (file_put_contents($f, $bytes) !== strlen($bytes)) throw new RuntimeException('Nie udało się zapisać pliku dokumentu.');
    }

    public static function fileName(string $title): string
    {
        $t = trim((string)preg_replace('/[^A-Za-z0-9]+/', '_', (string)(iconv('UTF-8', 'ASCII//TRANSLIT', $title) ?: 'dokument')), '_');
        return mb_substr($t ?: 'dokument', 0, 80);
    }

    public static function maskPhone(string $p): string
    {
        $d = preg_replace('/\D/', '', $p);
        return $d === '' ? '' : '••• ••• ' . substr($d, -3);
    }

    public static function maskEmail(string $m): string
    {
        if (!str_contains($m, '@')) return $m;
        [$u, $d] = explode('@', $m, 2);
        return mb_substr($u, 0, 2) . str_repeat('•', max(1, min(6, mb_strlen($u) - 2))) . '@' . $d;
    }

    public static function ip(): string { return mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64); }
    public static function now(): string { return date('Y-m-d H:i:s'); }

    private static function mailInvite(array $e, array $s, string $link, bool $reminder = false): array
    {
        $org = defined('ORG_NAME') ? ORG_NAME : 'Fundacja FEER';
        $msg = trim((string)$e['message']);
        $when = date('d.m.Y', (int)strtotime((string)$e['expires_at']));
        $lead = $reminder
            ? 'przypominamy, że dokument <b>„' . h($e['title']) . '”</b> od ' . h($e['created_by_name'] ?: $org) . ' wciąż czeka na Twój podpis w formie dokumentowej. Ten link zastępuje poprzedni.'
            : h($e['created_by_name'] ?: $org) . ' prosi o podpisanie dokumentu <b>„' . h($e['title']) . '”</b> w formie dokumentowej.';
        $html = '<p>' . h($s['name']) . ',</p>'
            . '<p>' . $lead . '</p>'
            . ($msg !== '' ? '<blockquote style="border-left:3px solid #1E6DFF;margin:0 0 12px;padding:4px 12px;color:#333">' . nl2br(h($msg)) . '</blockquote>' : '')
            . '<p><a href="' . h($link) . '" style="display:inline-block;background:#1E6DFF;color:#fff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:bold">Przeczytaj i podpisz</a></p>'
            . '<p>Podpis potwierdzisz kodem ' . ($s['auth'] === 'sms' ? 'SMS wysłanym na numer ' . h(self::maskPhone($s['phone'])) : 'wysłanym na ten adres e-mail') . '. Nie potrzebujesz konta ani instalowania programów. Link jest ważny do ' . $when . '.</p>'
            . '<p style="color:#555;font-size:13px">Jeśli link się nie otwiera, skopiuj go do przeglądarki:<br>' . h($link) . '</p>'
            . '<p style="color:#555;font-size:13px">Nie spodziewasz się tej wiadomości? Zignoruj ją — bez kodu nikt nie podpisze dokumentu w Twoim imieniu.</p>';
        $text = $s['name'] . ",\n\n" . ($reminder ? 'przypominamy, że dokument „' . $e['title'] . "” wciąż czeka na Twój podpis w formie dokumentowej. Ten link zastępuje poprzedni.\n\n"
                                               : ($e['created_by_name'] ?: $org) . ' prosi o podpisanie dokumentu „' . $e['title'] . "” w formie dokumentowej.\n\n")
            . ($msg !== '' ? $msg . "\n\n" : '') . "Przeczytaj i podpisz: {$link}\n\nPodpis potwierdzisz kodem " . ($s['auth'] === 'sms' ? 'SMS.' : 'e-mail.') . " Link jest ważny do {$when}.";
        return ['html' => $html, 'text' => $text];
    }
}
