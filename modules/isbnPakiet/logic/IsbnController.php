<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/logic/IsbnController.php — publiczny formularz pakietu ISBN (bez logowania).
 * Krok 1: autor wpisuje dane, dostaje PDF do podpisu (danych nie zapisujemy). Krok 2: wgrywa skan podpisanego
 * pakietu, który idzie e-mailem (mail_queue, załącznik w uploads/crm_attachments) na adres TO.
 */
require_once dirname(__DIR__) . '/lib/IsbnPdf.php';

final class IsbnController
{
    public const TO = 'ziemowit.gil@feer.org.pl';
    private const VIEW = __DIR__ . '/../view/';
    private const MAX_FILES = 5;
    private const MAX_BYTES = 15 * 1024 * 1024;
    private const EXT = ['pdf', 'jpg', 'jpeg', 'png'];

    /** Pola: klucz => [etykieta, wymagane, sekcja]. */
    public const FIELDS = [
        'imie_nazwisko' => ['Imię i nazwisko autora/autorki', true, 'autor'],
        'adres'         => ['Adres zamieszkania', true, 'autor'],
        'email'         => ['E-mail', true, 'autor'],
        'telefon'       => ['Telefon', true, 'autor'],
        'miejscowosc'   => ['Miejscowość podpisania', true, 'autor'],
        'tytul'         => ['Tytuł publikacji', true, 'pub'],
        'podtytul'      => ['Podtytuł', false, 'pub'],
        'autorzy'       => ['Autorzy (wszyscy)', false, 'pub'],
        'wydanie'       => ['Wydanie', true, 'pub'],
        'postacie'      => ['Postacie edytorskie / formaty', true, 'pub'],
        'jezyk'         => ['Język publikacji', true, 'pub'],
        'rok'           => ['Planowany rok wydania', true, 'pub'],
        'miejsce'       => ['Planowane miejsce wydania', true, 'pub'],
        'dystrybucja'   => ['Sposób udostępniania lub dystrybucji', true, 'pub'],
        'podstawa'      => ['Z czego wynika uprawnienie do zezwolenia na wydanie', true, 'prawa'],
        'zakres'        => ['Zakres uprawnienia', true, 'prawa'],
        'wyjatki'       => ['Okoliczności mogące naruszać prawa osób trzecich', false, 'prawa'],
        'cudze'         => ['Podstawa wykorzystania cudzych materiałów', false, 'prawa'],
        'zastrzezenie'  => ['Zastrzeżenie dot. wcześniejszego ISBN', false, 'prawa'],
        'zalacznik'     => ['Dodatkowe załączniki', false, 'prawa'],
    ];

    public const DEFAULTS = [
        'jezyk' => 'polski', 'miejsce' => 'Kraków', 'miejscowosc' => 'Kraków', 'wydanie' => 'Wydanie I',
        'podstawa' => 'mojego autorstwa (jestem jedynym twórcą utworu)', 'zakres' => 'wydanie i rozpowszechnianie publikacji w postaciach wskazanych w pkt 5',
        'wyjatki' => 'brak', 'cudze' => 'nie dotyczy', 'zastrzezenie' => 'brak',
    ];

    public function form(): string
    {
        $this->noIndex();
        $v = self::DEFAULTS + ['rok' => date('Y')];
        return Router::view(self::VIEW . 'form.php', ['v' => $v, 'errors' => [], 'sent' => isset($_GET['wyslano']), 'sendErr' => '']);
    }

    public function pdf(): ?string
    {
        $this->noIndex();
        $v = self::input();
        $errors = self::validate($v);
        if ($errors) {
            http_response_code(422);
            return Router::view(self::VIEW . 'form.php', ['v' => $v, 'errors' => $errors, 'sent' => false, 'sendErr' => '']);
        }
        $pdf = IsbnPdf::build($v);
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
        $fail = function (string $m) {
            http_response_code(422);
            return Router::view(self::VIEW . 'form.php', ['v' => self::DEFAULTS + ['rok' => date('Y')], 'errors' => [], 'sent' => false, 'sendErr' => $m,
                'sv' => ['s_imie' => $_POST['s_imie'] ?? '', 's_email' => $_POST['s_email'] ?? '', 's_tytul' => $_POST['s_tytul'] ?? '', 's_uwagi' => $_POST['s_uwagi'] ?? '']]);
        };
        if (trim((string)($_POST['s_www'] ?? '')) !== '') return $fail('Nie udało się wysłać.');   // pułapka na boty
        if ($name === '' || mb_strlen($name) > 200) return $fail('Wpisz imię i nazwisko.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return $fail('Wpisz adres e-mail w postaci nazwa@domena.pl.');
        if (mb_strlen($title) > 300 || mb_strlen($note) > 2000) return $fail('Za długi tekst.');

        $files = self::uploadedFiles();
        if (!$files) return $fail('Dodaj skan podpisanych dokumentów (PDF, JPG albo PNG).');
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
        $subject = 'ISBN — podpisany pakiet dokumentów: ' . $name . ($title !== '' ? ' — „' . $title . '”' : '');
        $rows = [['Autor/autorka', $name], ['E-mail', $email], ['Tytuł publikacji', $title ?: '—'], ['Uwagi', $note ?: '—'],
                 ['Pliki', implode(', ', array_column($att, 'name'))], ['Wysłano', date('d.m.Y H:i')]];
        $html = '<p>Przez formularz <a href="' . h(rtrim(APP_URL, '/') . '/isbn') . '">/isbn</a> przyszedł skan podpisanego pakietu dokumentów w sprawie nadania ISBN.</p><table cellpadding="4" style="border-collapse:collapse">';
        foreach ($rows as [$k, $x]) $html .= '<tr><th align="left" style="border:1px solid #ccc">' . h($k) . '</th><td style="border:1px solid #ccc">' . nl2br(h($x)) . '</td></tr>';
        $html .= '</table>';
        try {
            mail_queue_add(self::TO, '', $subject, $html, '', 'isbn_pakiet', null, '', true, $att, '', [], [], ['Reply-To' => $email]);
            email_log(self::TO, $subject, 'isbn_pakiet', null, 'queued');
        } catch (\Throwable $e) {
            error_log('[isbn] ' . $e->getMessage());
            return $fail('Nie udało się wysłać. Spróbuj ponownie albo wyślij skan e-mailem na ' . self::TO . '.');
        }
        header('Location: ' . route('isbn.form') . '?wyslano=1#wyslij', true, 303);
        return null;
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

    public static function input(): array
    {
        $v = [];
        foreach (self::FIELDS as $k => $_) $v[$k] = trim(str_replace("\r", '', (string)($_POST[$k] ?? '')));
        return $v;
    }

    /** Błędy przy polach: klucz => komunikat. */
    public static function validate(array $v): array
    {
        $e = [];
        foreach (self::FIELDS as $k => [$label, $req]) {
            if ($req && $v[$k] === '') $e[$k] = 'Wpisz: ' . mb_strtolower($label) . '.';
            elseif (mb_strlen($v[$k]) > ($k === 'postacie' ? 600 : 300)) $e[$k] = 'Za długi tekst (maks. ' . ($k === 'postacie' ? 600 : 300) . ' znaków).';
        }
        if (!isset($e['imie_nazwisko']) && !preg_match('/\S+\s+\S+/u', $v['imie_nazwisko'])) $e['imie_nazwisko'] = 'Wpisz imię i nazwisko (dwa wyrazy).';
        if (!isset($e['email']) && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'Wpisz adres e-mail w postaci nazwa@domena.pl.';
        if (!isset($e['telefon']) && strlen(preg_replace('/\D/', '', $v['telefon'])) < 9) $e['telefon'] = 'Numer telefonu ma co najmniej 9 cyfr.';
        if (!isset($e['rok']) && !preg_match('/^20\d\d$/', $v['rok'])) $e['rok'] = 'Wpisz rok w postaci 2027.';
        if (!isset($e['postacie']) && count(IsbnPdf::lines($v['postacie'])) > 10) $e['postacie'] = 'Najwyżej 10 postaci.';
        return $e;
    }

    private function noIndex(): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: same-origin');
    }
}
