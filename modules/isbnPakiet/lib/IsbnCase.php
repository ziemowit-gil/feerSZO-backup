<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/lib/IsbnCase.php — obsługa wniosku z Rejestru (isbn_wnioski): statusy, historia, prywatne wiadomości.
 *
 * Statusy (Słownik Centralny `isbn_statusy`, zapas STATUSES):
 *   nowy → weryfikacja → nadano_isbn → zakonczone → dokumentacja („Dokumentacja w systemie (zweryfikowana)”: skany do EZD + udostępnienie samych plików, lib/IsbnDokumentacja.php)
 *                      ↘ odrzucony („Weryfikacja negatywna / wniosek odrzucony”)
 * Wnioskodawca widzi swój wniosek pod prywatnym linkiem /isbn/wniosek/{token} (token z e-maila) albo — zalogowany —
 * na liście „Moje wnioski”. Fundacja: /isbn/rejestr (rola admin). Każda zmiana statusu i każda wiadomość Fundacji
 * idzie e-mailem do wnioskodawcy; odpowiedź wnioskodawcy — e-mailem do IsbnController::TO.
 */
require_once __DIR__ . '/IsbnRegistry.php';

final class IsbnCase
{
    /** kod => [etykieta, kolor Bootstrap, opis dla wnioskodawcy]. */
    public const STATUSES = [
        'nowy'        => ['Nowy', 'secondary', 'Wniosek dotarł do Fundacji i czeka na sprawdzenie.'],
        'weryfikacja' => ['Weryfikacja', 'info', 'Sprawdzamy dokumenty i dane publikacji.'],
        'nadano_isbn' => ['Nadano ISBN', 'success', 'Biblioteka Narodowa nadała numery ISBN.'],
        'zakonczone'  => ['Zakończone', 'dark', 'Sprawa jest zakończona.'],
        'dokumentacja' => ['Dokumentacja w systemie (zweryfikowana)', 'primary', 'Sprawa jest zakończona, a jej dokumentacja jest kompletna i zweryfikowana.'],
        'odrzucony'   => ['Weryfikacja negatywna / wniosek odrzucony', 'danger', 'Nie możemy wystąpić o ISBN dla tego wniosku. Szczegóły są w wiadomości od Fundacji.'],
    ];

    /** Dozwolone przejścia: z => [do, …]. */
    public const FLOW = [
        'nowy'        => ['weryfikacja'],
        'weryfikacja' => ['nadano_isbn', 'odrzucony'],
        'nadano_isbn' => ['zakonczone'],
        'zakonczone'  => ['dokumentacja'],
        'dokumentacja' => [],
        'odrzucony'   => [],
    ];

    public static function migrate(): void
    {
        IsbnRegistry::migrate();
        if (function_exists('szo_schema_current') && szo_schema_current('isbn_case_migrate', __FILE__)) return;
        foreach (["ALTER TABLE isbn_wnioski ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'nowy'",
                  "ALTER TABLE isbn_wnioski ADD COLUMN token VARCHAR(64)",
                  "ALTER TABLE isbn_wnioski ADD COLUMN isbn_numery TEXT NOT NULL DEFAULT ''",
                  "ALTER TABLE isbn_wnioski ADD COLUMN updated_at DATETIME",
                  "ALTER TABLE isbn_wnioski ADD COLUMN upz_file VARCHAR(200) NOT NULL DEFAULT ''",
                  "ALTER TABLE isbn_wnioski ADD COLUMN upz_sha VARCHAR(64) NOT NULL DEFAULT ''"] as $sql) { try { db()->exec($sql); } catch (\Throwable $e) {} }
        try { db()->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_isbn_wnioski_token ON isbn_wnioski(token)"); } catch (\Throwable $e) {}
        db()->exec("CREATE TABLE IF NOT EXISTS isbn_wnioski_historia (
            id INTEGER PRIMARY KEY AUTOINCREMENT, wniosek_id INTEGER NOT NULL, status VARCHAR(20) NOT NULL, uwaga TEXT NOT NULL DEFAULT '',
            user_id INTEGER, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
        db()->exec("CREATE TABLE IF NOT EXISTS isbn_wiadomosci (
            id INTEGER PRIMARY KEY AUTOINCREMENT, wniosek_id INTEGER NOT NULL, od VARCHAR(12) NOT NULL, user_id INTEGER,
            tresc TEXT NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, read_at DATETIME)");
        try { db()->exec("CREATE INDEX IF NOT EXISTS idx_isbn_wiad_wniosek ON isbn_wiadomosci(wniosek_id, id)"); } catch (\Throwable $e) {}
        // wpisy sprzed statusów: token + historia „nowy”
        foreach (db_all("SELECT id FROM isbn_wnioski WHERE token IS NULL OR token = ''") as $r) {
            db()->prepare("UPDATE isbn_wnioski SET token = ? WHERE id = ?")->execute([bin2hex(random_bytes(20)), (int)$r['id']]);
        }
    }

    /** Etykiety statusów: Słownik Centralny (isbn_statusy), zapas STATUSES. */
    public static function labels(): array
    {
        $fallback = array_map(fn($s) => $s[0], self::STATUSES);
        try { require_once dirname(__DIR__, 2) . '/dictionary/lib/dictionaryApi.php'; $o = dictOptions('isbn_statusy', $fallback); }
        catch (\Throwable $e) { $o = $fallback; }
        return array_intersect_key($o + $fallback, self::STATUSES) + $fallback;
    }

    public static function label(string $status): string { return self::labels()[$status] ?? $status; }

    public static function badge(string $status): string
    {
        $c = self::STATUSES[$status][1] ?? 'secondary';
        return '<span class="badge text-bg-' . $c . '">' . h(self::label($status)) . '</span>';
    }

    /** Nowy wniosek: token i pierwszy wpis historii. Zwraca token. */
    public static function start(int $id, ?int $userId): string
    {
        self::migrate();
        $token = bin2hex(random_bytes(20));
        db()->prepare("UPDATE isbn_wnioski SET status = 'nowy', token = ?, updated_at = ? WHERE id = ?")->execute([$token, date('Y-m-d H:i:s'), $id]);
        db()->prepare("INSERT INTO isbn_wnioski_historia (wniosek_id, status, uwaga, user_id) VALUES (?,?,?,?)")
            ->execute([$id, 'nowy', 'Wpłynął skan podpisanych dokumentów.', $userId]);
        return $token;
    }

    public static function get(int $id): ?array { self::migrate(); return db_one("SELECT * FROM isbn_wnioski WHERE id = ?", [$id]) ?: null; }

    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) return null;
        self::migrate();
        return db_one("SELECT * FROM isbn_wnioski WHERE token = ?", [$token]) ?: null;
    }

    public static function all(string $status = '', string $q = ''): array
    {
        self::migrate();
        $w = []; $p = [];
        if ($status !== '' && isset(self::STATUSES[$status])) { $w[] = 'w.status = ?'; $p[] = $status; }
        if ($q !== '') { $w[] = '(w.nr LIKE ? OR w.kro LIKE ? OR w.autor LIKE ? OR w.tytul LIKE ? OR w.email LIKE ? OR w.ezd_znak LIKE ?)'; array_push($p, ...array_fill(0, 6, '%' . $q . '%')); }
        return db_all("SELECT w.*, (SELECT COUNT(*) FROM isbn_wiadomosci m WHERE m.wniosek_id = w.id AND m.od = 'wnioskodawca' AND m.read_at IS NULL) AS nieprzeczytane
                       FROM isbn_wnioski w" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY w.rok DESC, w.seq DESC", $p);
    }

    public static function forUser(int $userId, string $email): array
    {
        self::migrate();
        return db_all("SELECT * FROM isbn_wnioski WHERE user_id = ? OR (? <> '' AND lower(email) = lower(?)) ORDER BY rok DESC, seq DESC", [$userId, $email, $email]);
    }

    public static function counts(): array
    {
        self::migrate();
        $out = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach (db_all("SELECT status, COUNT(*) c FROM isbn_wnioski GROUP BY status") as $r) $out[$r['status']] = (int)$r['c'];
        return $out;
    }

    public static function history(int $id): array
    {
        return db_all("SELECT h.*, u.name AS user_name FROM isbn_wnioski_historia h LEFT JOIN users u ON u.id = h.user_id WHERE h.wniosek_id = ? ORDER BY h.id", [$id]);
    }

    public static function messages(int $id): array
    {
        return db_all("SELECT m.*, u.name AS user_name FROM isbn_wiadomosci m LEFT JOIN users u ON u.id = m.user_id WHERE m.wniosek_id = ? ORDER BY m.id", [$id]);
    }

    /** Statusy bez zwykłego e-maila o zmianie (dokumentacja: wnioskodawca dostaje e-mail z udostępnieniem plików z EZD). */
    public const QUIET = ['dokumentacja'];

    /** Zmiana statusu przez Fundację (tylko dozwolone przejścia). Powiadamia wnioskodawcę. */
    public static function setStatus(int $id, string $to, string $note, string $isbn, int $userId): void
    {
        $w = self::get($id);
        if (!$w) throw new \RuntimeException('Nie ma takiego wniosku.');
        if (!in_array($to, self::FLOW[$w['status']] ?? [], true)) throw new \RuntimeException('Z ' . self::label($w['status']) . ' nie można przejść do ' . self::label($to) . '.');
        if ($to === 'nadano_isbn' && trim($isbn) === '') throw new \RuntimeException('Wpisz nadane numery ISBN.');
        if ($to === 'odrzucony' && trim($note) === '') throw new \RuntimeException('Napisz wnioskodawcy, dlaczego wniosek został odrzucony.');
        $isbn = trim(mb_substr($isbn, 0, 1000));
        db()->prepare("UPDATE isbn_wnioski SET status = ?, isbn_numery = CASE WHEN ? <> '' THEN ? ELSE isbn_numery END, updated_at = ? WHERE id = ?")
            ->execute([$to, $isbn, $isbn, date('Y-m-d H:i:s'), $id]);
        db()->prepare("INSERT INTO isbn_wnioski_historia (wniosek_id, status, uwaga, user_id) VALUES (?,?,?,?)")->execute([$id, $to, mb_substr(trim($note), 0, 2000), $userId]);
        self::ezdNote($w, 'Status wniosku ' . $w['nr'] . ': ' . self::label($to) . ($isbn !== '' ? ' (ISBN: ' . $isbn . ')' : ''), $userId);
        if (in_array($to, self::QUIET, true)) return;
        self::notifyApplicant(self::get($id) ?? $w, 'Zmiana statusu wniosku: ' . self::label($to),
            '<p>Status Twojego wniosku zmienił się na <b>' . h(self::label($to)) . '</b>.</p><p>' . h(self::STATUSES[$to][2]) . '</p>'
            . ($isbn !== '' ? '<p>Nadane numery ISBN:<br><b style="font-family:monospace;font-size:15px">' . nl2br(h($isbn)) . '</b></p>' : '')
            . (trim($note) !== '' ? '<p>Wiadomość od Fundacji:</p><blockquote style="border-left:4px solid #0F4FD1;margin:0;padding:6px 12px;background:#f4f6f8">' . nl2br(h(trim($note))) . '</blockquote>' : ''));
    }

    /** Wiadomość w wątku wniosku. $from: 'fundacja' | 'wnioskodawca'. */
    public static function addMessage(int $id, string $from, string $text, ?int $userId): void
    {
        $text = trim(str_replace("\r", '', $text));
        if ($text === '') throw new \RuntimeException('Napisz treść wiadomości.');
        if (mb_strlen($text) > 5000) throw new \RuntimeException('Wiadomość jest za długa (maks. 5000 znaków).');
        $w = self::get($id);
        if (!$w) throw new \RuntimeException('Nie ma takiego wniosku.');
        if ($from === 'wnioskodawca') {   // ochrona przed zalewem: najwyżej 20 wiadomości wnioskodawcy na dobę
            $n = (int)(db_one("SELECT COUNT(*) c FROM isbn_wiadomosci WHERE wniosek_id = ? AND od = 'wnioskodawca' AND created_at > datetime('now','-1 day')", [$id])['c'] ?? 0);
            if ($n >= 20) throw new \RuntimeException('Wysłano już dużo wiadomości. Spróbuj jutro.');
        }
        db()->prepare("INSERT INTO isbn_wiadomosci (wniosek_id, od, user_id, tresc) VALUES (?,?,?,?)")->execute([$id, $from, $userId, $text]);
        db()->prepare("UPDATE isbn_wnioski SET updated_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $id]);
        if ($from === 'fundacja') {
            db()->prepare("UPDATE isbn_wiadomosci SET read_at = ? WHERE wniosek_id = ? AND od = 'wnioskodawca' AND read_at IS NULL")->execute([date('Y-m-d H:i:s'), $id]);
            self::notifyApplicant($w, 'Nowa wiadomość od Fundacji w sprawie wniosku',
                '<p>Fundacja napisała do Ciebie w sprawie wniosku:</p><blockquote style="border-left:4px solid #0F4FD1;margin:0;padding:6px 12px;background:#f4f6f8">' . nl2br(h($text)) . '</blockquote>');
        } else {
            self::notifyFoundation($w, $text);
        }
    }

    public static function markRead(int $id): void
    {
        db()->prepare("UPDATE isbn_wiadomosci SET read_at = ? WHERE wniosek_id = ? AND od = 'wnioskodawca' AND read_at IS NULL")->execute([date('Y-m-d H:i:s'), $id]);
    }

    public static function applicantUrl(array $w): string { return rtrim(APP_URL, '/') . '/isbn/wniosek/' . $w['token']; }

    public static function adminUrl(array $w): string { return rtrim(APP_URL, '/') . '/isbn/rejestr/' . (int)$w['id']; }

    private static function notifyApplicant(array $w, string $subject, string $body): void
    {
        if (trim((string)$w['email']) === '') return;
        try {
            require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
            $html = '<p>Dzień dobry,</p>' . $body
                . '<p>Wniosek: <b>' . h($w['nr']) . '</b>' . ($w['tytul'] !== '' ? ', „' . h($w['tytul']) . '”' : '') . '.</p>'
                . '<p><a href="' . h(self::applicantUrl($w)) . '" style="background:#0F4FD1;color:#fff;padding:10px 20px;text-decoration:none;border-radius:4px;display:inline-block">Zobacz wniosek i odpowiedz</a></p>'
                . '<p style="color:#555;font-size:13px">Link jest prywatny, nie przekazuj go innym osobom.</p><p>Pozdrawiamy<br>Fundacja FEER</p>';
            mail_queue_add((string)$w['email'], (string)$w['autor'], $subject . ' ' . $w['nr'], $html, '', 'isbn_pakiet', (int)$w['id'], '', true);
        } catch (\Throwable $e) { error_log('[isbn] powiadomienie wnioskodawcy: ' . $e->getMessage()); }
    }

    private static function notifyFoundation(array $w, string $text): void
    {
        try {
            require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
            require_once dirname(__DIR__) . '/logic/IsbnController.php';
            $html = '<p>' . h($w['autor']) . ' odpisał(a) w sprawie wniosku <b>' . h($w['nr']) . '</b>' . ($w['tytul'] !== '' ? ' („' . h($w['tytul']) . '”)' : '') . ':</p>'
                . '<blockquote style="border-left:4px solid #0F4FD1;margin:0;padding:6px 12px;background:#f4f6f8">' . nl2br(h($text)) . '</blockquote>'
                . '<p><a href="' . h(self::adminUrl($w)) . '">Otwórz wniosek w Rejestrze</a></p>';
            mail_queue_add(IsbnController::TO, '', 'ISBN — wiadomość od wnioskodawcy: ' . $w['nr'], $html, '', 'isbn_pakiet', (int)$w['id'], '', true,
                [], '', [], [], ['Reply-To' => (string)$w['email']]);
        } catch (\Throwable $e) { error_log('[isbn] powiadomienie Fundacji: ' . $e->getMessage()); }
    }

    /** Ślad w dzienniku EZD sprawy (jeśli jest). */
    private static function ezdNote(array $w, string $text, int $userId): void
    {
        if (empty($w['ezd_sprawa_id'])) return;
        try { require_once dirname(__DIR__, 3) . '/includes/ezd.php'; ezd_log(null, (int)$w['ezd_sprawa_id'], null, null, $userId, 'isbn_status', $text); }
        catch (\Throwable $e) { error_log('[isbn] EZD log: ' . $e->getMessage()); }
    }

    /** Seed słownika statusów (dołączany do IsbnController::dictionarySeed). */
    public static function dictionaryEntries(): array
    {
        $out = []; $i = 0;
        foreach (self::STATUSES as $c => [$label, $color, $desc]) $out[] = ['code' => $c, 'label' => $label, 'parent_code' => null, 'sort_order' => (++$i) * 10,
            'is_active' => true, 'description' => $desc, 'attributes' => ['kolor' => $color]];
        return $out;
    }
}
