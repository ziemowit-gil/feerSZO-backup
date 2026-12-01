<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/logic/IsbnController.php — publiczny kreator pakietu ISBN (bez logowania).
 * Kroki: Ty → Publikacja → Prawa → Podsumowanie (PDF do podpisu, danych nie zapisujemy) → Wyślij skan
 * (mail_queue z załącznikami w uploads/crm_attachments na adres TO).
 *
 * Listy wyboru pochodzą ze Słownika Centralnego (słowniki isbn_*; seed: dictionarySeed() przez selfrepairDB
 * „2026-12_dictionary_isbn”). Brak słownika → lista zapasowa z DICTS. Formularz wysyła KOD wpisu, do PDF trafia etykieta;
 * każda lista ma też „Inne” z polem tekstowym ({pole}_inne).
 */
require_once dirname(__DIR__) . '/lib/IsbnPdf.php';
require_once dirname(__DIR__) . '/lib/IsbnRpw.php';
require_once dirname(__DIR__) . '/lib/IsbnRegistry.php';
require_once dirname(__DIR__) . '/lib/IsbnCase.php';
require_once dirname(__DIR__) . '/lib/IsbnUpz.php';

final class IsbnController
{
    public const TO = 'ziemowit.gil@feer.org.pl';
    public const OTHER = '__inne';
    private const VIEW = __DIR__ . '/../view/';
    private const MAX_FILES = 5;
    private const MAX_BYTES = 15 * 1024 * 1024;
    private const EXT = ['pdf', 'jpg', 'jpeg', 'png'];

    /** Kroki kreatora: id => nagłówek. */
    public const STEPS = ['ty' => 'Twoje dane', 'pub' => 'Publikacja', 'prawa' => 'Prawa autorskie', 'pdf' => 'Pobierz i podpisz', 'wyslij' => 'Odeślij skan'];

    /** Pola: klucz => [etykieta, wymagane, krok]. */
    public const FIELDS = [
        'plec'          => ['Jak mamy się do Ciebie zwracać w dokumentach?', true, 'ty'],
        'imie_nazwisko' => ['Imię i nazwisko', true, 'ty'],
        'adres'         => ['Adres zamieszkania', true, 'ty'],
        'email'         => ['E-mail', true, 'ty'],
        'telefon'       => ['Telefon', true, 'ty'],
        'miejscowosc'   => ['Gdzie podpiszesz dokumenty', true, 'ty'],
        'tytul'         => ['Tytuł publikacji', true, 'pub'],
        'podtytul'      => ['Podtytuł', false, 'pub'],
        'autorzy'       => ['Współautorzy', false, 'pub'],
        'wydanie'       => ['Wydanie', true, 'pub'],
        'postacie'      => ['W jakiej postaci ukaże się publikacja?', true, 'pub'],
        'jezyk'         => ['Język publikacji', true, 'pub'],
        'rok'           => ['Rok wydania', true, 'pub'],
        'miejsce'       => ['Miejsce wydania', true, 'pub'],
        'dystrybucja'   => ['Jak publikacja trafi do czytelników?', true, 'pub'],
        'podstawa'      => ['Skąd masz prawo zgodzić się na wydanie?', true, 'prawa'],
        'zakres'        => ['Na co się zgadzasz?', true, 'prawa'],
        'wyjatki'       => ['Czy coś w publikacji może naruszać prawa innych osób?', true, 'prawa'],
        'cudze'         => ['Czy korzystasz z cudzych materiałów (zdjęć, cytatów, ilustracji)?', true, 'prawa'],
        'zastrzezenie'  => ['Czy ta edycja ma już ISBN od innego wydawcy?', true, 'prawa'],
        'zalacznik'     => ['Inne dokumenty, które dołączasz', false, 'prawa'],
    ];

    /**
     * Pola wyboru: klucz => [kod słownika, nazwa słownika, typ (radio|select|checks), lista zapasowa kod => etykieta].
     * Typ checks = wiele wartości (postacie: każda w osobnym wierszu PDF, dystrybucja: po przecinku).
     */
    public const DICTS = [
        'wydanie' => ['isbn_wydania', 'Wydania', 'select', [
            'w1' => 'Wydanie I', 'w2' => 'Wydanie II', 'w3' => 'Wydanie III', 'w1_popr' => 'Wydanie I poprawione', 'w2_popr' => 'Wydanie II poprawione i uzupełnione']],
        'jezyk' => ['isbn_jezyki', 'Języki publikacji', 'select', [
            'pl' => 'polski', 'en' => 'angielski', 'uk' => 'ukraiński', 'de' => 'niemiecki', 'pl_en' => 'polski i angielski', 'pjm' => 'polski język migowy (PJM)']],
        'postacie' => ['isbn_postacie', 'Postacie edytorskie i formaty', 'checks', [
            'druk_miekka' => 'książka drukowana, oprawa miękka', 'druk_twarda' => 'książka drukowana, oprawa twarda', 'pdf' => 'e-book PDF',
            'epub' => 'e-book EPUB', 'mobi' => 'e-book MOBI', 'audio' => 'audiobook MP3', 'daisy' => 'książka dostępna DAISY', 'braille' => 'druk brajlowski']],
        'dystrybucja' => ['isbn_dystrybucja', 'Sposoby udostępniania i dystrybucji', 'checks', [
            'ksiegarnie' => 'sprzedaż w księgarniach', 'online' => 'sprzedaż internetowa', 'bezplatnie_online' => 'bezpłatne udostępnianie online',
            'bezplatnie_druk' => 'bezpłatne przekazywanie egzemplarzy drukowanych', 'biblioteki' => 'przekazanie do bibliotek', 'projekt' => 'dystrybucja w ramach projektu Fundacji']],
        'podstawa' => ['isbn_podstawy_uprawnienia', 'Podstawy uprawnienia autora', 'radio', [
            'jedyny_autor' => 'mojego autorstwa (jestem jedynym twórcą utworu)',
            'wspolautor' => 'mojego współautorstwa i zgody pozostałych współautorów',
            'licencja' => 'umowy licencyjnej zawartej z twórcą',
            'przeniesienie' => 'umowy o przeniesienie autorskich praw majątkowych']],
        'zakres' => ['isbn_zakresy_uprawnienia', 'Zakresy uprawnienia', 'radio', [
            'wszystkie' => 'wydanie i rozpowszechnianie publikacji we wszystkich postaciach wskazanych w pkt 5',
            'druk' => 'wydanie i rozpowszechnianie publikacji w postaci drukowanej',
            'elektr' => 'wydanie i rozpowszechnianie publikacji w postaci elektronicznej']],
        'wyjatki' => ['isbn_naruszenia', 'Okoliczności mogące naruszać prawa osób trzecich', 'radio', ['brak' => 'brak']],
        'cudze' => ['isbn_cudze_materialy', 'Podstawy wykorzystania cudzych materiałów', 'radio', [
            'nie_dotyczy' => 'nie dotyczy (wszystkie materiały są moje)', 'cytat' => 'prawo cytatu (art. 29 ustawy o prawie autorskim)',
            'cc' => 'wolne licencje (np. Creative Commons) zgodnie z ich warunkami', 'zgody' => 'pisemne zgody lub licencje twórców', 'domena' => 'domena publiczna']],
        'zastrzezenie' => ['isbn_zastrzezenia', 'Zastrzeżenia dot. wcześniejszego ISBN', 'radio', ['brak' => 'brak']],
    ];

    /** Wartości startowe (kody wpisów). */
    public const DEFAULTS = ['plec' => 'K', 'miejscowosc' => 'Kraków', 'miejsce' => 'Kraków', 'wydanie' => 'w1', 'jezyk' => 'pl', 'podstawa' => 'jedyny_autor',
                             'zakres' => 'wszystkie', 'wyjatki' => 'brak', 'cudze' => 'nie_dotyczy', 'zastrzezenie' => 'brak', 'postacie' => [], 'dystrybucja' => []];

    public function form(): string
    {
        $this->noIndex();
        $info = isset($_GET['wyslano']) ? (array)($_SESSION['isbn_sent'] ?? []) : [];
        $u = [];
        foreach (['nr', 'reg', 'kro'] as $k) $u[$k] = mb_substr((string)($_GET[$k] ?? ''), 0, 60);
        if (isset($_GET['wyslano']) && $u['reg'] !== '' && hash_equals(self::sig($u['nr'] . '|' . $u['reg'] . '|' . $u['kro']), (string)($_GET['sig'] ?? ''))
            && ($info['reg'] ?? '') !== $u['reg'])
            $info = $u;   // sesja innego zgłoszenia albo brak sesji — numery z podpisanego adresu
        $acc = self::account();
        $sv = $acc ? ['s_imie' => $acc['imie_nazwisko'], 's_email' => $acc['email']] : [];
        return $this->view(self::DEFAULTS + ['rok' => date('Y')] + ($acc ?? []), [], isset($_GET['wyslano']) ? 'wyslij' : 'ty',
            ['sent' => isset($_GET['wyslano']), 'rpwNr' => (string)($info['nr'] ?? ''), 'sentInfo' => $info, 'sv' => $sv]);
    }

    /** Podpis numeru w adresie powrotu (HMAC z APP_KEY). */
    private static function sig(string $nr): string
    {
        return substr(hash_hmac('sha256', 'isbn-nr|' . $nr, APP_KEY), 0, 24);
    }

    /** Adres logowania SZO z powrotem do kreatora. */
    public static function loginUrl(): string
    {
        return rtrim(APP_URL, '/') . '/auth/login.php?redirect=' . urlencode(rtrim(APP_URL, '/') . '/isbn');
    }

    /**
     * Zalogowany współpracownik: dane do kreatora z konta SZO (imię i nazwisko, e-mail, telefon) i adres z umowy
     * współpracy (umowy_wolontariat, jak panel współpracownika). null = bez logowania.
     */
    public static function account(): ?array
    {
        $u = function_exists('current_user') ? current_user() : null;
        if (!$u || empty($u['id'])) return null;
        $row = db_one("SELECT id, name, first_name, last_name, email, phone_number FROM users WHERE id = ?", [(int)$u['id']]) ?: $u;
        $name = trim(trim((string)($row['first_name'] ?? '')) . ' ' . trim((string)($row['last_name'] ?? ''))) ?: trim((string)($row['name'] ?? ''));
        $out = ['id' => (int)$row['id'], 'imie_nazwisko' => $name, 'email' => (string)($row['email'] ?? ''), 'telefon' => (string)($row['phone_number'] ?? ''), 'adres' => ''];
        try {
            require_once dirname(__DIR__, 3) . '/includes/dyspozycyjnosc.php';
            $c = dyspo_contract_for_user($row + $u);
            if ($c) {
                $lines = trim(implode(', ', array_filter([trim((string)($c['adres_linia1'] ?? '')), trim((string)($c['adres_linia2'] ?? '')),
                    trim(trim((string)($c['adres_kod_pocztowy'] ?? '')) . ' ' . trim((string)($c['adres_miasto'] ?? '')))])));
                $out['adres'] = $lines !== '' ? $lines : trim((string)($c['adres'] ?? ''));
                if ($out['telefon'] === '') $out['telefon'] = trim((string)($c['telefon'] ?? ''));
                if ($out['imie_nazwisko'] === '') $out['imie_nazwisko'] = trim((string)($c['imie_nazwisko'] ?? ''));
            }
        } catch (\Throwable $e) { error_log('[isbn] dane konta: ' . $e->getMessage()); }
        return $out;
    }

    public function pdf(): ?string
    {
        $this->noIndex();
        [$v, $raw] = self::input();
        $errors = self::validate($v);
        if ($errors) {
            http_response_code(422);
            return $this->view($raw, $errors, self::FIELDS[array_key_first($errors)][2] ?? 'ty');
        }
        $pdf = IsbnPdf::build($v);
        if (session_status() === PHP_SESSION_ACTIVE && IsbnPdf::$lastCode !== '') $_SESSION['isbn_znak'] = IsbnPdf::$lastCode;   // podpowiedź znaku w kroku „Wyślij skan”
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        header('Content-Disposition: attachment; filename="' . IsbnPdf::filename($v) . '"');
        header('X-Content-Type-Options: nosniff');
        echo $pdf;
        return null;
    }

    public function send(): ?string
    {
        $this->noIndex();
        $name  = trim((string)($_POST['s_imie'] ?? ''));
        $email = trim((string)($_POST['s_email'] ?? ''));
        $title = trim((string)($_POST['s_tytul'] ?? ''));
        $note  = trim(str_replace("\r", '', (string)($_POST['s_uwagi'] ?? '')));
        $znak  = mb_substr(trim((string)($_POST['s_znak'] ?? '')), 0, 60);
        $dane  = mb_substr(trim(str_replace("\r", '', (string)($_POST['s_dane'] ?? ''))), 0, 6000);   // podsumowanie z kreatora (dane do e-ISBN)
        $fail = function (string $m) {
            http_response_code(422);
            $sv = [];
            foreach (['s_imie', 's_email', 's_tytul', 's_znak', 's_uwagi'] as $k) $sv[$k] = (string)($_POST[$k] ?? '');
            return $this->view(self::DEFAULTS + ['rok' => date('Y')], [], 'wyslij', ['sendErr' => $m, 'sv' => $sv]);
        };
        if (trim((string)($_POST['s_www'] ?? '')) !== '') return $fail('Nie udało się wysłać.');   // pułapka na boty
        if ($name === '' || mb_strlen($name) > 200) return $fail('Wpisz imię i nazwisko.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return $fail('Wpisz adres e-mail w postaci nazwa@domena.pl.');
        if (mb_strlen($title) > 300 || mb_strlen($note) > 2000) return $fail('Za długi tekst.');

        $files = self::uploadedFiles();
        if (!$files) return $fail('Dodaj skan albo zdjęcia podpisanych stron (PDF, JPG lub PNG).');
        if (count($files) > self::MAX_FILES) return $fail('Możesz dodać najwyżej ' . self::MAX_FILES . ' pliki.');
        $total = 0;
        foreach ($files as $f) {
            if ($f['error'] !== UPLOAD_ERR_OK) return $fail('Nie udało się wgrać pliku „' . $f['name'] . '”. Spróbuj ponownie.');
            $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, self::EXT, true)) return $fail('Plik „' . $f['name'] . '” ma nieobsługiwany format. Dozwolone: PDF, JPG, PNG.');
            $mime = (string)(mime_content_type($f['tmp_name']) ?: '');
            if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) return $fail('Plik „' . $f['name'] . '” nie jest PDF ani obrazem JPG/PNG.');
            $total += (int)$f['size'];
        }
        if ($total > self::MAX_BYTES) return $fail('Pliki razem mają więcej niż 15 MB. Zmniejsz rozdzielczość skanu.');

        require_once dirname(__DIR__, 3) . '/includes/approval.php';
        require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
        if (!email_rate_limit_ok(self::TO, 30)) return $fail('Dziś przyjęliśmy już wiele zgłoszeń. Spróbuj jutro albo wyślij skan e-mailem na ' . self::TO . '.');

        $att = [];
        foreach ($files as $f) {
            $a = mail_queue_save_attachment($f);
            if (!$a) return $fail('Nie udało się zapisać pliku „' . $f['name'] . '”.');
            $att[] = $a;
        }
        // 2 i 3: numer w Rejestrze wniosków (ISBNWn/xxxx/rrrr) i numer KRO — przed EZD, żeby trafiły do przesyłki
        $acc = self::account();
        try { $reg = IsbnRegistry::create($name, $email, $title, $znak, $acc['id'] ?? null); }
        catch (\Throwable $e) { error_log('[isbn] rejestr: ' . $e->getMessage()); $reg = ['id' => 0, 'nr' => '', 'kro' => '']; }
        $refs = trim(($reg['nr'] !== '' ? 'Rejestr: ' . $reg['nr'] . '. ' : '') . ($reg['kro'] !== '' ? 'KRO: ' . $reg['kro'] . '.' : ''));
        // 1: EZD — przesyłka wpływająca ze skanem i sprawa
        $rpw = IsbnRpw::register($name, $email, $title, $znak, trim($refs . ' ' . $note), $att, $acc);
        $link = '';
        $upz = null;
        if ($reg['id']) {
            try { IsbnRegistry::linkEzd((int)$reg['id'], $rpw); } catch (\Throwable $e) { error_log('[isbn] rejestr↔EZD: ' . $e->getMessage()); }
            try { $link = IsbnCase::applicantUrl(['token' => IsbnCase::start((int)$reg['id'], $acc['id'] ?? null)]); }   // status „Nowy” + prywatny link
            catch (\Throwable $e) { error_log('[isbn] status: ' . $e->getMessage()); }
            $upz = IsbnUpz::issue((int)$reg['id'], $att, $rpw, $acc);   // UPZ: plik + załącznik sprawy EZD (do maila poniżej)
        }
        $rpwNr = $rpw ? (string)$rpw['label'] : '';
        $sprawa = $rpw ? (string)$rpw['znak'] : '';
        // numer dla składającego — ZAWSZE jakiś: znak sprawy, bez sprawy numer RPW, bez EZD znak pakietu z PDF, a w ostateczności własny
        $nr = $sprawa !== '' ? $sprawa : ($rpwNr !== '' ? $rpwNr : ($znak !== '' ? $znak : 'ISBN/' . date('Ymd') . '/' . strtoupper(bin2hex(random_bytes(3)))));
        $nums = ['nr' => $nr, 'reg' => $reg['nr'], 'kro' => $reg['kro']];
        $subject = 'ISBN — podpisany pakiet dokumentów: ' . $name . ($title !== '' ? ' — „' . $title . '”' : '') . ' (' . implode(', ', array_filter([$reg['nr'], $nr])) . ')';
        $rows = [['Nr w rejestrze', $reg['nr'] ?: '—'], ['Nr KRO', $reg['kro'] ?: '—'], ['Autor/autorka', $name], ['E-mail', $email], ['Tytuł publikacji', $title ?: '—'], ['Znak pakietu', $znak ?: '—'],
                 ['EZD', $rpw ? ($sprawa !== '' ? 'sprawa ' . $sprawa . ' (' . $rpwNr . ') — ' . rtrim(APP_URL, '/') . '/ezd/sprawy/view.php?id=' . (int)$rpw['sprawa_id']
                                  : $rpwNr . ', bez sprawy — zadekretuj ręcznie: ' . rtrim(APP_URL, '/') . '/ezd/rpw/view.php?id=' . (int)$rpw['id'])
                        : 'nie zarejestrowano (EZD wyłączone albo błąd) — zarejestruj ręcznie'], ['Uwagi', $note ?: '—'],
                 ['Pliki', implode(', ', array_column($att, 'name'))], ['Wysłano', date('d.m.Y H:i')]];
        $html = '<p>Przez kreator <a href="' . h(rtrim(APP_URL, '/') . '/isbn') . '">/isbn</a> przyszedł skan podpisanego pakietu dokumentów w sprawie nadania ISBN.</p><table cellpadding="4" style="border-collapse:collapse">';
        foreach ($rows as [$k, $x]) $html .= '<tr><th align="left" style="border:1px solid #ccc">' . h($k) . '</th><td style="border:1px solid #ccc">' . nl2br(h($x)) . '</td></tr>';
        $html .= '</table>';
        if ($dane !== '') $html .= '<h3 style="font-size:15px;margin:18px 0 6px">Dane z kreatora (do zgłoszenia w e-ISBN)</h3><pre style="font-family:inherit;white-space:pre-wrap;background:#f4f6f8;padding:10px;border:1px solid #ddd">' . h($dane) . '</pre>';
        try {
            mail_queue_add(self::TO, '', $subject, $html, '', 'isbn_pakiet', null, '', true, $att, '', [], [], ['Reply-To' => $email]);
            email_log(self::TO, $subject, 'isbn_pakiet', null, 'queued');
        } catch (\Throwable $e) {
            error_log('[isbn] ' . $e->getMessage());
            return $fail('Nie udało się wysłać. Spróbuj ponownie albo wyślij skan e-mailem na ' . self::TO . '.');
        }
        try { self::confirm($name, $email, $title, $nums + ['link' => $link, 'upz' => $upz], count($att)); } catch (\Throwable $e) { error_log('[isbn] potwierdzenie: ' . $e->getMessage()); }
        if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['isbn_sent'] = $nums + ['link' => $link, 'upz' => $upz ? $link . '/upz' : '', 'rpw' => $rpwNr, 'jrwa' => $rpw['jrwa'] ?? null, 'email' => $email];
        // numery także w adresie (podpisane), żeby pokazały się nawet bez sesji (inna karta, zablokowane ciasteczka)
        header('Location: ' . route('isbn.form') . '?wyslano=1&' . http_build_query($nums, '', '&', PHP_QUERY_RFC3986)
            . '&sig=' . self::sig($nums['nr'] . '|' . $nums['reg'] . '|' . $nums['kro']) . '#s-wyslij', true, 303);
        return null;
    }

    /** Adres do wysyłki oryginałów (kreator, potwierdzenie e-mailem). */
    public const POST_ADDRESS = ['Fundacja Edukacji Empatii Rozwoju „FEER”', 'ul. Zamknięta 10/1.5', '30-554 Kraków'];

    /** Potwierdzenie dla składającego: numer sprawy, co dalej, adres na oryginały. */
    private static function confirm(string $name, string $email, string $title, array $nums, int $files): void
    {
        $nr = (string)($nums['reg'] ?: $nums['nr']);
        $subject = 'Otrzymaliśmy Twoje dokumenty do ISBN' . ($nr !== '' ? ' — ' . $nr : '') . (!empty($nums['upz']) ? ' (UPZ w załączniku)' : '');
        $list = '';
        foreach ([['Numer sprawy w EZD', $nums['nr']], ['Numer w Rejestrze wniosków', $nums['reg']], ['Numer KRO', $nums['kro']]] as [$l, $x])
            if ((string)$x !== '') $list .= '<tr><td style="padding:3px 14px 3px 0;color:#555">' . h($l) . '</td><td style="font-family:monospace;font-size:15px"><b>' . h((string)$x) . '</b></td></tr>';
        $html = '<p>Dzień dobry,</p><p>dziękujemy, skan podpisanych dokumentów' . ($title !== '' ? ' do publikacji <b>„' . h($title) . '”</b>' : '') . ' dotarł do Fundacji'
            . ' (plików: ' . $files . ').</p>' . ($list !== '' ? '<p>Twoje zgłoszenie ma numery:</p><table style="border-collapse:collapse;margin:0 0 12px">' . $list . '</table><p>Podawaj numer w Rejestrze wniosków, gdy będziesz do nas pisać.</p>' : '')
            . '<p><b>Ważne: wyślij też oryginały pocztą.</b> Skan pozwala nam zacząć od razu, ale podpisane dokumenty na papierze musimy mieć w archiwum. Adres:</p>'
            . '<p style="padding:10px 14px;border-left:4px solid #0F4FD1;background:#f4f6f8">' . implode('<br>', array_map('h', self::POST_ADDRESS)) . '</p>'
            . '<p>Co dalej: sprawdzimy dokumenty i złożymy wniosek w systemie e-ISBN Biblioteki Narodowej. Gdy dostaniemy numery ISBN albo czegoś zabraknie, napiszemy na ten adres.</p>'
            . (!empty($nums['link']) ? '<p><a href="' . h($nums['link']) . '" style="background:#0F4FD1;color:#fff;padding:10px 20px;text-decoration:none;border-radius:4px;display:inline-block">Sprawdź status i napisz do Fundacji</a></p>'
               . '<p style="color:#555;font-size:13px">Link jest prywatny, nie przekazuj go innym osobom.</p>' : '')
            . '<p>Pozdrawiamy<br>Fundacja FEER</p>';
        $att = [];
        if (!empty($nums['upz']) && is_file(UPLOAD_DIR . $nums['upz'])) {
            $att[] = ['path' => $nums['upz'], 'name' => basename((string)$nums['upz']), 'mime' => 'application/pdf', 'size' => (int)filesize(UPLOAD_DIR . $nums['upz'])];
            $html = str_replace('<p>Twoje zgłoszenie ma numery:</p>', '<p>W załączniku potwierdzenie złożenia (UPZ) z numerami i sumami kontrolnymi przesłanych plików. Twoje zgłoszenie ma numery:</p>', $html);
        }
        mail_queue_add($email, $name, $subject, $html, '', 'isbn_pakiet', null, '', true, $att);
    }

    private function view(array $raw, array $errors, string $start, array $extra = []): string
    {
        return Router::view(self::VIEW . 'form.php', $extra + ['raw' => $raw, 'errors' => $errors, 'start' => $start, 'sent' => false, 'sendErr' => '', 'sv' => [], 'rpwNr' => '', 'account' => self::account(),
            'znak' => (string)($_SESSION['isbn_znak'] ?? '')]);
    }

    /** Opcje pola wyboru: kod => etykieta (Słownik Centralny, zapasowo DICTS). */
    public static function options(string $k): array
    {
        if ($k === 'rok') { $y = (int)date('Y'); $o = []; for ($i = 0; $i <= 3; $i++) $o[(string)($y + $i)] = (string)($y + $i); return $o; }
        if ($k === 'plec') return ['K' => 'Pani', 'M' => 'Pan'];
        [$code, , , $fallback] = self::DICTS[$k];
        require_once dirname(__DIR__, 2) . '/dictionary/lib/dictionaryApi.php';
        $o = dictOptions($code, $fallback);
        return $o ?: $fallback;
    }

    /** Typ pola: radio | select | checks | text. */
    public static function type(string $k): string
    {
        return match ($k) { 'plec' => 'radio', 'rok' => 'select', default => self::DICTS[$k][2] ?? 'text' };
    }

    /** [$v (etykiety do PDF), $raw (kody do ponownego wyświetlenia)]. */
    public static function input(): array
    {
        $v = $raw = [];
        foreach (self::FIELDS as $k => $_) {
            $type = self::type($k);
            if ($type === 'text') { $v[$k] = $raw[$k] = trim(str_replace("\r", '', (string)($_POST[$k] ?? ''))); continue; }
            $opts = self::options($k);
            $other = in_array($k, ['plec', 'rok'], true) ? '' : mb_substr(trim(str_replace("\r", '', (string)($_POST[$k . '_inne'] ?? ''))), 0, 600);
            $raw[$k . '_inne'] = $other;
            if ($type === 'checks') {
                $sel = array_values(array_filter(array_map('strval', (array)($_POST[$k] ?? [])), fn($c) => isset($opts[$c]) || $c === self::OTHER));
                $raw[$k] = $sel;
                $parts = [];
                foreach ($sel as $c) if ($c !== self::OTHER) $parts[] = $opts[$c];
                if (in_array(self::OTHER, $sel, true) && $other !== '') foreach (IsbnPdf::lines($other) as $l) $parts[] = $l;
                $v[$k] = implode($k === 'postacie' ? "\n" : ', ', $parts);
                continue;
            }
            $c = (string)($_POST[$k] ?? '');
            $raw[$k] = $c;
            $v[$k] = $c === self::OTHER ? $other : ($opts[$c] ?? '');
            if ($k === 'plec') $v[$k] = isset($opts[$c]) ? $c : '';
        }
        return [$v, $raw];
    }

    /** Błędy przy polach: klucz => komunikat. */
    public static function validate(array $v): array
    {
        $e = [];
        foreach (self::FIELDS as $k => [$label, $req]) {
            $choice = self::type($k) !== 'text';
            if ($req && $v[$k] === '') $e[$k] = $choice ? 'Wybierz odpowiedź albo wpisz własną.' : 'Uzupełnij to pole.';
            elseif (mb_strlen($v[$k]) > 600) $e[$k] = 'Za długi tekst (maks. 600 znaków).';
        }
        if (!isset($e['imie_nazwisko']) && !preg_match('/\S+\s+\S+/u', $v['imie_nazwisko'])) $e['imie_nazwisko'] = 'Wpisz imię i nazwisko (dwa wyrazy).';
        if (!isset($e['email']) && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'Wpisz adres e-mail w postaci nazwa@domena.pl.';
        if (!isset($e['telefon']) && strlen(preg_replace('/\D/', '', $v['telefon'])) < 9) $e['telefon'] = 'Numer telefonu ma co najmniej 9 cyfr.';
        if (!isset($e['postacie']) && count(IsbnPdf::lines($v['postacie'])) > 10) $e['postacie'] = 'Najwyżej 10 postaci.';
        // kolejność jak w kreatorze
        return array_intersect_key(array_replace(array_fill_keys(array_keys(self::FIELDS), null), $e), $e);
    }

    /** Seed Słownika Centralnego (JSON szo-dictionary): kategoria „ISBN” + słownik na każde pole wyboru. */
    public static function dictionarySeed(): string
    {
        $dicts = [['code' => 'isbn', 'name' => 'ISBN — wydawanie publikacji', 'kind' => 'business', 'parent_code' => null, 'is_protected' => false, 'sort_order' => 80,
                   'description' => 'Listy wyboru kreatora pakietu dokumentów ISBN (/isbn).', 'entries' => []]];
        $i = 0;
        foreach (self::DICTS as $field => [$code, $name, , $opts]) {
            $entries = [];
            $j = 0;
            foreach ($opts as $c => $label) $entries[] = ['code' => $c, 'label' => $label, 'parent_code' => null, 'sort_order' => (++$j) * 10, 'is_active' => true, 'description' => null];
            $dicts[] = ['code' => $code, 'name' => $name, 'kind' => 'business', 'parent_code' => 'isbn', 'is_protected' => false, 'sort_order' => ++$i,
                        'description' => 'Kreator /isbn, pole „' . self::FIELDS[$field][0] . '”. Do PDF trafia etykieta wpisu; w kreatorze jest też „Inne” z własnym tekstem.',
                        'entries' => $entries];
        }
        $dicts[] = ['code' => 'isbn_statusy', 'name' => 'Statusy wniosków', 'kind' => 'system', 'parent_code' => 'isbn', 'is_protected' => false, 'sort_order' => ++$i,
                    'description' => 'Statusy w Rejestrze wniosków o wsparcie działalności wydawniczej. Kody są używane w kodzie (przejścia: nowy → weryfikacja → nadano_isbn → zakonczone albo odrzucony) — zmieniaj tylko etykiety.',
                    'entries' => IsbnCase::dictionaryEntries()];
        return json_encode(['format' => 'szo-dictionary', 'version' => 1, 'dictionaries' => $dicts], JSON_UNESCAPED_UNICODE);
    }

    /** $_FILES['skan'] (multiple) → lista plików; puste pola pomija. */
    private static function uploadedFiles(): array
    {
        $u = $_FILES['skan'] ?? null;
        if (!$u || !is_array($u['name'])) return [];
        $out = [];
        foreach ($u['name'] as $i => $n) {
            if ((int)$u['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
            $out[] = ['name' => (string)$n, 'type' => (string)$u['type'][$i], 'tmp_name' => (string)$u['tmp_name'][$i], 'error' => (int)$u['error'][$i], 'size' => (int)$u['size'][$i]];
        }
        return $out;
    }

    private function noIndex(): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: same-origin');
    }
}
