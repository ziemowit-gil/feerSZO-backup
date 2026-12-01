<?php
declare(strict_types=1);

/**
 * modules/dostep/logic/DostepLink.php — jednorazowy link do /dostep wydawany z CLI (polecenie 2026-12-02: „zrób z CLI inicjację
 * procesu, jak ktoś nie ma możliwości odbioru SMS”).
 *
 * Administrator potwierdza tożsamość inną drogą (telefon, osobiście), uruchamia `php cli/dostep_link.php <adres>` i przekazuje link
 * (albo skrypt wysyła go na adres e-mail wskazany przez administratora). Link zastępuje dane i kod: otwiera /dostep od razu na
 * kroku „Konto” dla tej jednej osoby. Dalej obowiązują te same zasady (odblokowanie tylko po Mietku, hasło inne niż do poczty).
 *
 * Tabela `dostep_links`: w bazie tylko SHA-256 tokenu; link jednorazowy, ważny domyślnie 24 h (najwyżej 72 h). Nowy link dla tej samej
 * osoby unieważnia poprzednie. Nieudane próby otwarcia: limit 10 / IP / h. Dziennik: audit_log dostep.link_issued|link_used|link_bad.
 */
require_once __DIR__ . '/DostepAuth.php';

final class DostepLink
{
    public const DEFAULT_HOURS = 24;
    public const MAX_HOURS = 72;
    private const BAD_PER_HOUR = 10;

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        db()->exec("CREATE TABLE IF NOT EXISTS dostep_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token_hash TEXT NOT NULL UNIQUE,
            address TEXT NOT NULL,
            person TEXT NOT NULL,
            created_by TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            used_at TEXT NULL,
            used_ip TEXT NOT NULL DEFAULT '')");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_dostep_links_address ON dostep_links(address)");
        $done = true;
    }

    /**
     * Osoba dla adresu (adres służbowy, e-mail konta SZO albo zapasowy) bez sprawdzania danych — tożsamość potwierdził administrator.
     * Gdy osoba nie ma konta SZO, a jest umowa: $ident (PESEL albo prywatny e-mail) i zwykłe dopasowanie DostepAuth::find.
     */
    public static function personFor(string $address, string $ident = ''): ?array
    {
        $address = strtolower(trim($address));
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Podaj poprawny adres e-mail.');
        if ($ident !== '') {
            $digits = (string)preg_replace('/\D/', '', $ident);
            $isPesel = !str_contains($ident, '@') && strlen($digits) === 11;
            $p = DostepAuth::find($ident, $address, $isPesel, $digits);
        } else {
            $u = db_one("SELECT id, name, email, alt_email, phone_number, is_active, m365_login FROM users
                          WHERE merged_into_id IS NULL AND (LOWER(TRIM(COALESCE(m365_login,'')))=? OR LOWER(TRIM(email))=? OR LOWER(TRIM(COALESCE(alt_email,'')))=?)
                          ORDER BY is_active DESC, id LIMIT 1", [$address, $address, $address]);
            if (!$u) return null;
            $org = '';
            foreach ([(string)$u['m365_login'], (string)$u['email'], $address] as $a) {
                $a = strtolower(trim($a));
                if ($a !== '' && DhostingConfig::mailboxFor($a) !== null) { $org = $a; break; }
            }
            $p = NoweHasloAuth::person((int)$u['id'], (string)$u['name'], (string)$u['email'], $org,
                                       [(string)($u['phone_number'] ?? '')], [(string)($u['alt_email'] ?? ''), (string)$u['email']], 'link');
            $p['szo_active'] = (int)$u['is_active'] === 1;
            $p['contract'] = null;
        }
        if ($p) $p['via'] = 'link';
        return $p;
    }

    /** Wydaje link. Zwraca ['url', 'expires' => 'Y-m-d H:i']. Poprzednie niewykorzystane linki tej osoby przestają działać. */
    public static function issue(array $p, string $by, int $hours = self::DEFAULT_HOURS): array
    {
        self::migrate();
        $hours = max(1, min(self::MAX_HOURS, $hours));
        $key = (string)$p['key'];
        $token = bin2hex(random_bytes(24));
        $now = date('Y-m-d H:i:s');
        $exp = date('Y-m-d H:i:s', time() + $hours * 3600);
        db()->prepare("UPDATE dostep_links SET expires_at=? WHERE address=? AND used_at IS NULL AND expires_at>?")->execute([$now, $key, $now]);
        db()->prepare("INSERT INTO dostep_links (token_hash, address, person, created_by, created_at, expires_at) VALUES (?,?,?,?,?,?)")
            ->execute([hash('sha256', $token), $key, json_encode($p, JSON_UNESCAPED_UNICODE), mb_substr($by, 0, 190), $now, $exp]);
        DostepAuth::audit('dostep.link_issued', ['key' => $key, 'user_id' => (int)($p['user_id'] ?? 0), 'by' => $by, 'hours' => $hours]);
        return ['url' => rtrim(APP_URL, '/') . '/dostep/link/' . $token, 'expires' => substr($exp, 0, 16)];
    }

    /** Wysyła link e-mailem na adres podany przez administratora. */
    public static function mail(string $to, array $p, array $link): bool
    {
        $name = (string)($p['name'] ?? '');
        $u = htmlspecialchars($link['url'], ENT_QUOTES);
        $html = '<p>Dzień dobry' . ($name !== '' ? ', ' . htmlspecialchars($name, ENT_QUOTES) : '') . ',</p>'
              . '<p>na Twoją prośbę Helpdesk IT przygotował link do odzyskania dostępu do konta Fundacji. Odblokujesz nim konto albo ustawisz hasło:</p>'
              . '<p><a href="' . $u . '">' . $u . '</a></p>'
              . '<p>Link działa raz, do ' . htmlspecialchars($link['expires'], ENT_QUOTES) . '. Jeśli to nie Ty prosiłeś(-aś) o link, nie otwieraj go i odpisz Helpdeskowi IT.</p>';
        $text = "Link do odzyskania dostępu do konta Fundacji (działa raz, do {$link['expires']}):\n{$link['url']}\n\nJeśli to nie Ty prosiłeś(-aś) o link, nie otwieraj go i odpisz Helpdeskowi IT.";
        $send = DostepAuth::$sendMail ?? (function (string $t, string $nm, string $s, string $h, string $x): bool {
            require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
            return (bool)mail_queue_add($t, $nm, $s, $h, $x, 'dostep_link', null, '', true);
        });
        return (bool)$send($to, $name, 'Odzyskanie dostępu do konta', $html, $text);
    }

    /** Otwiera link: zakłada potwierdzoną sesję /dostep dla osoby. Wyjątek = link zły, użyty albo wygasły (jeden komunikat). */
    public static function open(string $token): void
    {
        self::migrate();
        $ip = NoweHasloLimit::ip();
        if (NoweHasloLimit::count('dostep:link:' . $ip, 3600) >= self::BAD_PER_HOUR) throw new RuntimeException('Za dużo prób. Spróbuj za godzinę.');
        $bad = 'Ten link nie działa: jest nieprawidłowy, został już użyty albo wygasł. Poproś Helpdesk IT o nowy.';
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) { NoweHasloLimit::hit('dostep:link:' . $ip); throw new RuntimeException($bad); }
        $row = db_one("SELECT * FROM dostep_links WHERE token_hash=?", [hash('sha256', $token)]);
        if (!$row || $row['used_at'] !== null || (string)$row['expires_at'] <= date('Y-m-d H:i:s')) {
            NoweHasloLimit::hit('dostep:link:' . $ip);
            DostepAuth::audit('dostep.link_bad', ['id' => $row['id'] ?? null]);
            throw new RuntimeException($bad);
        }
        $upd = db()->prepare("UPDATE dostep_links SET used_at=?, used_ip=? WHERE id=? AND used_at IS NULL");
        $upd->execute([date('Y-m-d H:i:s'), $ip, (int)$row['id']]);
        if ($upd->rowCount() !== 1) throw new RuntimeException($bad);   // równoległe otwarcie
        $p = json_decode((string)$row['person'], true);
        DostepAuth::confirmByLink(is_array($p) ? $p : null, (string)$row['address'], 'link jednorazowy z CLI (wydał: ' . $row['created_by'] . ')');
        DostepAuth::audit('dostep.link_used', ['key' => $row['address'], 'id' => (int)$row['id']]);
    }
}
