<?php
declare(strict_types=1);

/**
 * modules/umowyWeryfikacja/lib/WeryfikacjaAccess.php — po zawarciu umowy „Weryfikacja ulg i uprawnień”:
 *
 *  • Zestawienie dostępów i danych z umowy (PDF z pieczęcią systemową): numer, RU, strony, Beneficjent, oferta, dostępy techniczne
 *    (adres @stud / alias @edu z Załącznika nr 1), kontakty, numer weryfikacyjny podpisu i osoby upoważnione. Wystawiane automatycznie
 *    po podpisaniu umowy i po każdej zmianie upoważnień; wysyłane e-mailem Stronie Umowy.
 *  • Upoważnienia: Strona Umowy może upoważnić inną osobę w sprawach umowy (zakres do wyboru). Upoważnienie to dokument PDF, który
 *    Strona podpisuje w formie dokumentowej (link + kod SMS/e-mail, modules/eSign); po podpisie jest aktywne. Odwołanie — na prośbę Strony.
 *
 * Wywołania z ESign: WeryfikacjaRegistry::onEsign() (CONTRACT_REGISTRY_EXTRA['weryfikacja']['esign_hook']).
 */
require_once __DIR__ . '/WeryfikacjaRegistry.php';
require_once dirname(__DIR__, 2) . '/eSign/logic/ESign.php';

final class WeryfikacjaAccess
{
    public const TABLE = 'umowy_weryfikacja_upowaznienia';
    public const DIR = 'umowy_weryfikacja/';
    public const SCOPES = [
        'kontakt'     => 'kontakt z Fundacją w sprawach Umowy i weryfikacji uprawnienia',
        'wynik'       => 'otrzymywanie wyniku weryfikacji oraz komunikatów Partnera lub Dostawcy dotyczących weryfikacji',
        'dokumenty'   => 'przekazywanie Fundacji danych i dokumentów wymaganych do weryfikacji (Załącznik nr 1)',
        'oswiadczenia' => 'składanie i przyjmowanie w imieniu Strony oświadczeń dotyczących Umowy, w tym akceptacji warunków oferty w formie dokumentowej',
    ];
    public const STATUSES = ['do podpisu' => 'Czeka na podpis Strony', 'aktywne' => 'Aktywne', 'odwolane' => 'Odwołane', 'anulowane' => 'Niepodpisane'];

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        WeryfikacjaRegistry::migrate();
        if (function_exists('szo_schema_current') && szo_schema_current('umowy_weryfikacja_access_migrate', __FILE__)) return;
        $pk = DB_TYPE === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
        db()->exec("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
            id {$pk}, umowa_id INTEGER NOT NULL, imie_nazwisko VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL DEFAULT '',
            telefon VARCHAR(40) NOT NULL DEFAULT '', zakres TEXT NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'do podpisu',
            esign_id INTEGER, created_by_name VARCHAR(190) NOT NULL DEFAULT '', created_at VARCHAR(19), active_from VARCHAR(19),
            revoked_at VARCHAR(19), revoke_note TEXT
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_uwu_umowa ON " . self::TABLE . "(umowa_id)");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_uwu_esign ON " . self::TABLE . "(esign_id)");
        foreach (['zestawienie_path VARCHAR(255)', 'zestawienie_at VARCHAR(19)'] as $col) {
            try { db()->exec("ALTER TABLE " . WeryfikacjaRegistry::TABLE . " ADD COLUMN {$col}"); } catch (\Throwable $e) {}
        }
    }

    public static function authorizations(int $umowaId): array
    {
        self::migrate();
        return db_all("SELECT * FROM " . self::TABLE . " WHERE umowa_id = ? ORDER BY id", [$umowaId]);
    }

    // ── Zestawienie ─────────────────────────────────────────────────────────────

    /** Składa zestawienie (PDF z pieczęcią), zapisuje i — gdy $mail — wysyła Stronie Umowy. Zwraca ścieżkę względną w UPLOAD_DIR. */
    public static function issueSummary(int $umowaId, bool $mail = true): string
    {
        self::migrate();
        $row = WeryfikacjaRegistry::find($umowaId);
        if (!$row) throw new RuntimeException('Nie ma takiej umowy.');
        if ($row['status'] !== 'podpisana') throw new RuntimeException('Zestawienie wystawiamy po zawarciu umowy (status „Podpisana”).');
        $vals = [];
        if ($row['gen_doc_id']) { $d = DocGenStore::document((int)$row['gen_doc_id']); $vals = $d['values'] ?? []; }
        $env = $row['esign_id'] ? ESign::envelope((int)$row['esign_id']) : null;
        $auth = array_values(array_filter(self::authorizations($umowaId), fn($a) => $a['status'] === 'aktywne'));

        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $tmp = UPLOAD_DIR . 'mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavusans', 'tempDir' => $tmp,
                             'margin_left' => 18, 'margin_right' => 18, 'margin_top' => 16, 'margin_bottom' => 24, 'margin_footer' => 6]);
        $m->SetTitle('Zestawienie dostępów i danych — umowa ' . $row['numer_umowy']);
        require_once dirname(__DIR__, 2) . '/doc_registry/lib/MpdfCodesFooter.php';
        MpdfCodesFooter::apply($m, DocRegistry::printCodes('wu_zestawienie', (string)$row['id'] . '-' . date('YmdHis'), 'Zestawienie dostępów i danych — umowa ' . $row['numer_umowy'], '/umowy-weryfikacja/' . (int)$row['id']),
            'Zestawienie do umowy ' . $row['numer_umowy'] . ' · stan na ' . date('d.m.Y H:i'));
        $m->WriteHTML(self::summaryHtml($row, $vals, $env, $auth));
        $pdf = $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        try { [$pdf] = ESign::seal($pdf, ['public_code' => (string)$row['numer_umowy']]); }
        catch (\Throwable $e) { error_log('[umowy_weryfikacja] pieczęć zestawienia: ' . $e->getMessage()); }

        $rel = self::DIR . $umowaId . '/zestawienie_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.pdf';
        $f = UPLOAD_DIR . $rel;
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0750, true);
        if (file_put_contents($f, $pdf) !== strlen($pdf)) throw new RuntimeException('Nie udało się zapisać zestawienia.');
        db_exec("UPDATE " . WeryfikacjaRegistry::TABLE . " SET zestawienie_path = ?, zestawienie_at = ? WHERE id = ?", [$rel, date('Y-m-d H:i:s'), $umowaId]);

        if ($mail && filter_var((string)$row['email'], FILTER_VALIDATE_EMAIL)) {
            $html = '<p>' . h($row['strona_umowy']) . ',</p><p>w załączniku przesyłamy zestawienie dostępów i danych z umowy <b>' . h($row['numer_umowy'])
                . '</b> o weryfikację uprawnienia i dostęp do ofert zniżkowych na oprogramowanie (stan na ' . date('d.m.Y') . ').</p>'
                . '<p>Zestawienie zawiera dane umowy, dane oferty, dostępy techniczne oraz osoby upoważnione przez Ciebie w sprawach umowy. '
                . 'Jeżeli chcesz kogoś upoważnić albo odwołać upoważnienie, napisz na kontakt@feer.pl — upoważnienie potwierdzisz kodem SMS.</p>';
            mail_queue_add((string)$row['email'], (string)$row['strona_umowy'], 'Zestawienie dostępów i danych z umowy ' . $row['numer_umowy'], $html,
                strip_tags(str_replace('</p>', "\n\n", $html)), 'umowy_weryfikacja', $umowaId, '', false,
                [['path' => $rel, 'name' => 'zestawienie_' . ESign::fileName((string)$row['numer_umowy']) . '.pdf', 'mime' => 'application/pdf', 'size' => strlen($pdf)]]);
        }
        return $rel;
    }

    public static function summaryHtml(array $row, array $v, ?array $env, array $auth): string
    {
        $val = fn(string $k) => trim((string)($v[$k] ?? ''));
        $or = fn(string $s) => $s !== '' ? nl2br(h($s)) : '<span style="color:#777">nie określono w umowie</span>';
        $fmtD = fn($d) => $d ? date('d.m.Y', (int)strtotime((string)$d)) : '—';
        $fmtT = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '—';
        $tr = fn(string $k, string $html) => '<tr><th>' . h($k) . '</th><td>' . $html . '</td></tr>';
        $B = $row['wariant'] === 'B';

        $h = '<style>body{font-size:9.5pt;color:#111} h1{font-size:14pt;margin:0 0 1mm} h2{font-size:11pt;margin:5mm 0 2mm;color:#0F4FD1}'
           . ' table.t{border-collapse:collapse;width:100%} table.t th,table.t td{border:0.3mm solid #aab;padding:1.6mm;vertical-align:top;text-align:left}'
           . ' table.t th{background:#eef2f7;width:52mm;font-weight:bold} .muted{color:#555;font-size:8.5pt}</style>'
           . '<h1>Zestawienie dostępów i danych z umowy</h1>'
           . '<p class="muted">Umowa o weryfikację uprawnienia i dostęp do ofert zniżkowych na oprogramowanie · stan na ' . date('d.m.Y H:i') . '</p>';

        $h .= '<h2>1. Umowa</h2><table class="t">'
            . $tr('Numer umowy', '<b>' . h($row['numer_umowy']) . '</b>')
            . $tr('Numer w Rejestrze Umów', h((string)$row['nr_rejestru']))
            . $tr('Data zawarcia', h($fmtD($row['data_zawarcia'])) . ($env && $env['completed_at'] ? ' (ostatni podpis: ' . h($fmtT($env['completed_at'])) . ')' : ''))
            . $tr('Forma zawarcia', $env ? 'forma dokumentowa — podpisy kodem SMS/e-mail, pieczęć systemowa; numer weryfikacyjny <b>' . h($env['public_code']) . '</b>, sprawdzenie: ' . h(ESign::verifyUrl((string)$env['public_code'])) : 'forma pisemna / poza systemem')
            . $tr('Czas trwania', 'nieoznaczony; wypowiedzenie w formie dokumentowej (np. e-mailem) — § 5')
            . $tr('Opiekun umowy w Fundacji', h($row['opiekun']))
            . '</table>';

        $h .= '<h2>2. Strony i Beneficjent</h2><table class="t">'
            . $tr('Fundacja', 'Fundacja Edukacji Empatii Rozwoju „FEER”, ul. Zamknięta 10/1.5, 30-554 Kraków, KRS 0000779281, NIP 7343570539; reprezentant: ' . h($val('reprezentant')) . '; e-mail: kontakt@feer.pl')
            . $tr('Strona Umowy (wariant ' . $row['wariant'] . ')', h($row['strona_umowy']) . ($B ? ' — rodzic albo opiekun prawny' : ' — pełnoletni Beneficjent')
                . '<br>adres: ' . h($val('strona_adres')) . '<br>e-mail: ' . h($row['email']) . ', tel.: ' . h($row['telefon']) . ($B && $val('umocowanie') !== '' ? '<br>umocowanie: ' . h($val('umocowanie')) : ''))
            . $tr('Beneficjent', h($row['beneficjent']) . ($val('benef_ur') !== '' ? ', ur. ' . h($fmtD($val('benef_ur'))) : '') . ($B && $val('benef_adres') !== '' ? '<br>adres: ' . h($val('benef_adres')) : ''))
            . '</table>';

        $h .= '<h2>3. Oferta (Załącznik nr 1)</h2><table class="t">'
            . $tr('Program / oferta', $or($val('program')))
            . $tr('Oprogramowanie i Dostawca', $or($val('oprogramowanie')))
            . $tr('Partner weryfikujący', $or($val('partner')))
            . $tr('Zniżka, okres, aktywacja', $or($val('warunki_oferty')))
            . $tr('Wymagane dane i dokumenty', $or($val('dane_weryfikacja')))
            . $tr('Koszt i płatnik', $or(trim($val('koszt') . ($val('platnik') !== '' ? "\nPłatnik: " . $val('platnik') : ''))))
            . $tr('Okres próbny, odnowienie, rezygnacja', $or($val('okres_probny')))
            . $tr('Warunki licencji Dostawcy', $or($val('warunki_licencji')))
            . $tr('Koszty po stronie Fundacji', 'podstawowa weryfikacja nieodpłatna; ponowna weryfikacja z winy Beneficjenta — zwrot faktycznych kosztów: 50 zł administracyjne + 200 zł czynności pośredniczące (§ 4 ust. 2)')
            . '</table>';

        $tech = $val('adres_techniczny');
        $h .= '<h2>4. Dostępy</h2><table class="t">'
            . $tr('Adres techniczny i alias', $tech !== '' && mb_strtolower($tech) !== 'nie dotyczy' ? nl2br(h($tech)) . '<br><span class="muted">identyfikator techniczny wyłącznie do zgłoszenia i weryfikacji (§ 1 ust. 5); konto, licencję i korespondencję z Dostawcą Beneficjent obsługuje sam</span>' : 'nie przydzielono (nie był wymagany do weryfikacji)')
            . $tr('Konto i licencja u Dostawcy', 'zakłada i obsługuje Beneficjent albo rodzic/Opiekun bezpośrednio u Dostawcy; Fundacja nie administruje kontem, nie zna haseł i nie odzyskuje kluczy licencyjnych')
            . $tr('Sprawy techniczne oprogramowania', 'błędy, awarie, instalacja, dostęp, wsparcie — wyłącznie do Dostawcy, jego kanałem zgłoszeń')
            . $tr('Sprawy umowy i weryfikacji', 'Fundacja: kontakt@feer.pl, ul. Zamknięta 10/1.5, 30-554 Kraków; reklamacje — odpowiedź w 14 dni (§ 6 ust. 3)')
            . $tr('Dane osobowe', 'Załącznik nr 2 do umowy; administrator: ' . h($val('rodo_admin') ?: 'Fundacja FEER, kontakt@feer.pl'))
            . '</table>';

        $h .= '<h2>5. Osoby upoważnione przez Stronę Umowy</h2>';
        if (!$auth) {
            $h .= '<p>Brak. Strona Umowy może upoważnić inną osobę w sprawach umowy — zgłoszenie na kontakt@feer.pl; upoważnienie Strona podpisuje kodem SMS albo e-mail.</p>';
        } else {
            $h .= '<table class="t"><tr><th style="width:45mm">Osoba</th><th>Zakres upoważnienia</th><th style="width:30mm">Od</th></tr>';
            foreach ($auth as $a) {
                $sc = array_map(fn($k) => self::SCOPES[$k] ?? $k, json_decode((string)$a['zakres'], true) ?: []);
                $h .= '<tr><td>' . h($a['imie_nazwisko']) . '<br><span class="muted">' . h($a['email']) . ($a['telefon'] !== '' ? ', ' . h($a['telefon']) : '') . '</span></td><td>'
                    . implode('<br>', array_map(fn($s) => '• ' . h($s), $sc)) . '</td><td>' . h($fmtT($a['active_from'])) . '</td></tr>';
            }
            $h .= '</table><p class="muted">Upoważnienie nie czyni osoby upoważnionej Stroną Umowy. Odwołanie: wiadomość Strony Umowy na kontakt@feer.pl.</p>';
        }
        $h .= '<p class="muted" style="margin-top:5mm">Zestawienie ma charakter informacyjny i nie zmienia umowy. W razie rozbieżności rozstrzyga treść podpisanej umowy z załącznikami. Plik opatrzony pieczęcią systemową Fundacji.</p>';
        return $h;
    }

    // ── Upoważnienia ────────────────────────────────────────────────────────────

    /**
     * Nowe upoważnienie: PDF dokumentu i koperta podpisu dla Strony Umowy (kod SMS, gdy jest telefon, inaczej e-mail).
     * $in: imie_nazwisko, email, telefon, zakres[] (klucze SCOPES). Zwraca id upoważnienia.
     */
    public static function createAuthorization(int $umowaId, array $in, array $by): int
    {
        self::migrate();
        $row = WeryfikacjaRegistry::find($umowaId);
        if (!$row) throw new RuntimeException('Nie ma takiej umowy.');
        if ($row['status'] !== 'podpisana') throw new RuntimeException('Upoważnienie można wystawić do zawartej umowy (status „Podpisana”).');
        $name = trim((string)($in['imie_nazwisko'] ?? ''));
        $email = trim((string)($in['email'] ?? ''));
        $tel = trim((string)($in['telefon'] ?? ''));
        $scope = array_values(array_intersect(array_keys(self::SCOPES), (array)($in['zakres'] ?? [])));
        $err = [];
        if ($name === '') $err[] = 'Podaj imię i nazwisko osoby upoważnionej.';
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $err[] = 'Adres e-mail osoby upoważnionej jest nieprawidłowy.';
        if ($email === '' && $tel === '') $err[] = 'Podaj e-mail albo telefon osoby upoważnionej — Fundacja musi móc się z nią kontaktować.';
        if (!$scope) $err[] = 'Zaznacz co najmniej jeden zakres upoważnienia.';
        if (!filter_var((string)$row['email'], FILTER_VALIDATE_EMAIL)) $err[] = 'Strona Umowy nie ma poprawnego adresu e-mail — nie wyślemy upoważnienia do podpisu.';
        if ($err) throw new InvalidArgumentException(implode(' ', $err));

        $id = db_insert(self::TABLE, ['umowa_id' => $umowaId, 'imie_nazwisko' => mb_substr($name, 0, 190), 'email' => mb_substr($email, 0, 190),
            'telefon' => mb_substr($tel, 0, 40), 'zakres' => json_encode($scope), 'status' => 'do podpisu', 'created_by_name' => (string)($by['name'] ?? ''),
            'created_at' => date('Y-m-d H:i:s')]);
        $a = db_one("SELECT * FROM " . self::TABLE . " WHERE id = ?", [$id]);
        $title = 'Upoważnienie do umowy ' . $row['numer_umowy'] . ' — ' . $name;
        try {
            $envId = ESign::create(['title' => $title, 'message' => 'Prosimy o potwierdzenie upoważnienia osoby wskazanej w dokumencie do działania w sprawach umowy ' . $row['numer_umowy'] . '.',
                                    'source_type' => 'wu_upowaznienie', 'source_id' => $id, 'expires_days' => 14, 'original_name' => 'upowaznienie.pdf'],
                self::authorizationPdf($row, $a),
                [['name' => $row['strona_umowy'], 'email' => $row['email'], 'phone' => $row['telefon'], 'auth' => ESign::smsEnabled() && preg_replace('/\D/', '', (string)$row['telefon']) !== '' ? 'sms' : 'email',
                  'ord' => 1, 'role_label' => 'Strona Umowy']], $by);
        } catch (\Throwable $e) {
            db_exec("DELETE FROM " . self::TABLE . " WHERE id = ?", [$id]);
            throw $e;
        }
        db_exec("UPDATE " . self::TABLE . " SET esign_id = ? WHERE id = ?", [$envId, $id]);
        return $id;
    }

    public static function revoke(int $umowaId, int $authId, string $note, array $by): void
    {
        self::migrate();
        $a = db_one("SELECT * FROM " . self::TABLE . " WHERE id = ? AND umowa_id = ?", [$authId, $umowaId]);
        if (!$a) throw new RuntimeException('Nie ma takiego upoważnienia.');
        if ($a['status'] === 'do podpisu' && $a['esign_id']) {
            try { ESign::cancel((int)$a['esign_id'], $by, 'Wycofano upoważnienie przed podpisem.'); } catch (\Throwable $e) {}
            db_exec("UPDATE " . self::TABLE . " SET status = 'anulowane', revoked_at = ?, revoke_note = ? WHERE id = ?", [date('Y-m-d H:i:s'), $note, $authId]);
            return;
        }
        if ($a['status'] !== 'aktywne') throw new RuntimeException('To upoważnienie nie jest aktywne.');
        if (trim($note) === '') throw new InvalidArgumentException('Wpisz, kiedy i jak Strona Umowy odwołała upoważnienie (np. „e-mail z 2.12.2026”).');
        db_exec("UPDATE " . self::TABLE . " SET status = 'odwolane', revoked_at = ?, revoke_note = ? WHERE id = ?", [date('Y-m-d H:i:s'), mb_substr($note, 0, 1000), $authId]);
        if (function_exists('audit_log')) { try { audit_log('umowy_weryfikacja.upowaznienie_odwolane', ['umowa' => $umowaId, 'id' => $authId, 'note' => $note]); } catch (\Throwable $e) {} }
        self::issueSummary($umowaId);
    }

    /** Status koperty upoważnienia (z ESign). */
    public static function onAuthorizationEsign(int $envId, string $envStatus): void
    {
        self::migrate();
        $a = db_one("SELECT * FROM " . self::TABLE . " WHERE esign_id = ?", [$envId]);
        if (!$a || $a['status'] !== 'do podpisu') return;
        if ($envStatus === 'podpisana') {
            db_exec("UPDATE " . self::TABLE . " SET status = 'aktywne', active_from = ? WHERE id = ?", [date('Y-m-d H:i:s'), (int)$a['id']]);
            try { self::issueSummary((int)$a['umowa_id']); } catch (\Throwable $e) { error_log('[umowy_weryfikacja] zestawienie po upoważnieniu: ' . $e->getMessage()); }
        } elseif (in_array($envStatus, ['odrzucona', 'anulowana', 'wygasla'], true)) {
            db_exec("UPDATE " . self::TABLE . " SET status = 'anulowane' WHERE id = ?", [(int)$a['id']]);
        }
    }

    private static function authorizationPdf(array $row, array $a): string
    {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $tmp = UPLOAD_DIR . 'mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavuserif', 'tempDir' => $tmp,
                             'margin_left' => 22, 'margin_right' => 22, 'margin_top' => 20, 'margin_bottom' => 24, 'margin_footer' => 6]);
        $m->SetTitle('Upoważnienie do umowy ' . $row['numer_umowy']);
        require_once dirname(__DIR__, 2) . '/doc_registry/lib/MpdfCodesFooter.php';
        MpdfCodesFooter::apply($m, DocRegistry::printCodes('wu_upowaznienie', (string)$a['id'], 'Upoważnienie do umowy ' . $row['numer_umowy'] . ' — ' . $a['imie_nazwisko'], '/umowy-weryfikacja/' . (int)$row['id']),
            'Upoważnienie do umowy ' . $row['numer_umowy']);
        $scope = json_decode((string)$a['zakres'], true) ?: [];
        $items = '';
        foreach (self::SCOPES as $k => $l) $items .= '<p style="margin:0 0 2mm 6mm"><span style="font-family:dejavusans">' . (in_array($k, $scope, true) ? '☒' : '☐') . '</span>&nbsp; ' . h($l) . '</p>';
        $html = '<style>body{font-size:11pt;line-height:1.4} h1{font-size:14pt;text-align:center;margin:6mm 0 1mm} p{text-align:justify;margin:0 0 3mm}</style>'
            . '<p style="text-align:right">Kraków, dnia ' . date('d.m.Y') . ' r.</p>'
            . '<h1>UPOWAŻNIENIE</h1><p style="text-align:center;margin-bottom:6mm">do Umowy o weryfikację uprawnienia i dostęp do ofert zniżkowych na oprogramowanie nr <b>' . h($row['numer_umowy']) . '</b>'
            . ($row['data_zawarcia'] ? ' z dnia ' . h(date('d.m.Y', (int)strtotime((string)$row['data_zawarcia']))) . ' r.' : '') . '</p>'
            . '<p>Ja, <b>' . h($row['strona_umowy']) . '</b>, Strona Umowy' . ($row['wariant'] === 'B' ? ' (rodzic albo opiekun prawny Beneficjenta ' . h($row['beneficjent']) . ')' : '')
            . ', upoważniam:</p>'
            . '<p style="margin-left:6mm"><b>' . h($a['imie_nazwisko']) . '</b>' . ($a['email'] !== '' ? ', e-mail: ' . h($a['email']) : '') . ($a['telefon'] !== '' ? ', tel.: ' . h($a['telefon']) : '') . ',</p>'
            . '<p>do działania wobec Fundacji Edukacji Empatii Rozwoju „FEER” w sprawach tej Umowy w zakresie:</p>' . $items
            . '<p>Upoważnienie nie obejmuje zawarcia, zmiany, wypowiedzenia ani rozwiązania Umowy, chyba że zaznaczono zakres oświadczeń, i nie czyni osoby upoważnionej Stroną Umowy. '
            . 'Nie obejmuje kont, licencji ani płatności u Partnera lub Dostawcy. Upoważnienie obowiązuje do odwołania; odwołanie składam Fundacji w formie dokumentowej (np. e-mailem na kontakt@feer.pl).</p>'
            . '<p>Przyjmuję do wiadomości, że Fundacja przetwarza dane osoby upoważnionej (imię i nazwisko, dane kontaktowe) w celu wykonania Umowy i kontaktu w zakresie upoważnienia — na podstawie art. 6 ust. 1 lit. f RODO; informację o przetwarzaniu przekażę osobie upoważnionej albo przekaże ją Fundacja.</p>'
            . '<p style="margin-top:12mm;text-align:right">' . h($row['strona_umowy']) . '<br><span style="font-size:9pt">podpis w formie dokumentowej — karta podpisów na końcu dokumentu</span></p>';
        $m->WriteHTML($html);
        return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }
}
