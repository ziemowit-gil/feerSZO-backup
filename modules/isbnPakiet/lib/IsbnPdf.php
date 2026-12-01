<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/lib/IsbnPdf.php — PDF „Pakiet dokumentów w sprawie nadania ISBN” (mPDF) z danych formularza /isbn.
 * Treść według wzoru Fundacji: Część I oświadczenie autora o prawach, Część II prośba do Fundacji o wystąpienie o ISBN,
 * Część III wniosek Fundacji do Biblioteki Narodowej (e-ISBN). Dane Fundacji (KRS, e-mail, telefon) z Ustawień organizacji;
 * czego brak, zostaje kropkowana linia do ręcznego uzupełnienia.
 */
final class IsbnPdf
{
    private const DOTS = '..............................';

    /** Znak (kod rejestru dokumentów) ostatnio zbudowanego PDF albo ''. */
    public static string $lastCode = '';

    public static function build(array $v): string
    {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $tmp = UPLOAD_DIR . 'mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavuserif', 'tempDir' => $tmp,
                             'margin_left' => 20, 'margin_right' => 20, 'margin_top' => 16, 'margin_bottom' => 20, 'margin_footer' => 6]);
        $m->SetTitle('Pakiet dokumentów ISBN — ' . $v['tytul']);
        $m->SetCreator('SZO — formularz ISBN');
        // kod rejestru dokumentów (kod kreskowy + QR weryfikacji w stopce, jak w EZD): każdy pobrany pakiet ma własny kod;
        // w rejestrze tylko tytuł publikacji, bez danych osobowych autora
        require_once dirname(__DIR__, 2) . '/doc_registry/lib/MpdfCodesFooter.php';
        $codes = DocRegistry::printCodes('isbn_pakiet', date('YmdHis') . '-' . bin2hex(random_bytes(4)), 'Pakiet ISBN — „' . mb_substr($v['tytul'], 0, 200) . '”');
        self::$lastCode = (string)($codes['code'] ?? '');
        MpdfCodesFooter::apply($m, $codes, 'Pakiet dokumentów ISBN');
        $m->WriteHTML(self::gender(self::html($v), (string)($v['plec'] ?? '')));
        return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    public static function html(array $v): string
    {
        $f = fn(string $k) => trim((string)($v[$k] ?? '')) !== '' ? '<b>' . self::e($v[$k]) . '</b>' : self::DOTS;
        $org = self::org();
        $o = fn(string $k) => $org[$k] !== '' ? self::e($org[$k]) : self::DOTS;
        $fundName = 'Fundacja Edukacji Empatii Rozwoju „FEER”';
        $fundAddr = 'ul. Zamknięta 10/1.5, 30-554 Kraków';
        $fundAcc = 'Fundację Edukacji Empatii Rozwoju „FEER”';
        $fundGen = 'Fundacji Edukacji Empatii Rozwoju „FEER”';
        $date = '<p class="r">' . $f('miejscowosc') . ', dnia ' . date('d.m.Y') . ' r.</p>';
        $title = '<b>' . self::e($v['tytul']) . '</b>';
        $tp = self::e($v['tytul']) . ($v['podtytul'] !== '' ? '. ' . self::e($v['podtytul']) : '');
        $autorzy = $v['imie_nazwisko'] . ($v['autorzy'] !== '' ? ', ' . $v['autorzy'] : '');
        $post = self::lines($v['postacie']);
        $postTxt = '<b>' . self::e(implode('; ', $post)) . '</b>';
        // podpis; $here = true → żółty znacznik z łapką „Tu podpisz” wskazujący linię (podpisy autora), $note = dopisek zamiast znacznika
        $sig = fn(string $who, bool $here = false, string $note = '') => '<table class="sig" autosize="1" style="page-break-inside:avoid">'
            . '<tr><td class="sigl">' . ($here ? '<span class="here"><span style="font-size:17pt">&#9758;</span>&nbsp;TU PODPISZ</span>'
                : ($note !== '' ? '<span class="nothere">' . $note . '</span>' : '')) . '</td><td class="sigline">&nbsp;</td></tr>'
            . '<tr><td></td><td class="sigwho">' . $who . '</td></tr></table>';

        $h = '<style>' . self::css() . '</style>';
        $h .= '<h1>PAKIET DOKUMENTÓW W SPRAWIE NADANIA ISBN</h1>';

        // ── Część I
        $h .= '<h2>CZĘŚĆ I — OŚWIADCZENIE AUTORA/AUTORKI (OSOBY FIZYCZNEJ) O PRAWACH DO PUBLIKACJI</h2>' . $date;
        $h .= '<p class="j">Oświadczający/a — autor/autorka (osoba fizyczna): ' . $f('imie_nazwisko') . ', adres: ' . $f('adres') . ', e-mail: ' . $f('email') . ', telefon: ' . $f('telefon') . '.</p>';
        $h .= '<p class="j">Wydawca: ' . $fundName . ', ' . $fundAddr . ', KRS: ' . $o('krs') . '.</p>';
        $h .= '<p class="j">W związku z planowanym wydaniem przez ' . $fundAcc . ' publikacji „' . $title . '” (podtytuł: ' . $f('podtytul') . ') oświadczam jako autor/autorka, że:</p>';
        $items = [
            'Jestem osobą fizyczną i autorem/autorką publikacji wskazanej w niniejszym oświadczeniu. ' . $fundName . ' jest wskazywana jako wydawca, odrębnie od mojego statusu autora/autorki.',
            'Moje uprawnienie do zezwolenia na wydanie i zgłoszenie publikacji w opisanej niżej postaci wynika z: ' . $f('podstawa') . '. Zakres tego uprawnienia obejmuje: ' . $f('zakres') . '. Wskazanie Fundacji jako wydawcy nie przesądza samo przez się o przeniesieniu na nią autorskich praw majątkowych.',
            'Jeżeli jestem twórcą/twórczynią publikacji, przysługują mi autorskie prawa osobiste w zakresie przewidzianym prawem. Niniejsze oświadczenie nie oznacza zrzeczenia się ani przeniesienia autorskich praw osobistych.',
            'Według mojej najlepszej wiedzy publikacja i wykorzystane w niej materiały nie naruszają praw autorskich, praw pokrewnych ani dóbr osobistych osób trzecich, z wyjątkiem okoliczności ujawnionych tutaj: ' . $f('wyjatki') . '. W przypadku wykorzystania cudzych materiałów podstawę ich wykorzystania stanowią: ' . $f('cudze') . '.',
            'Publikacja w poniższej postaci edytorskiej: ' . $postTxt . '. Według mojej wiedzy nie ubiegano się o nadanie numeru ISBN dla tej samej edycji i postaci publikacji za pośrednictwem innego wydawcy, z zastrzeżeniem: ' . $f('zastrzezenie') . '.',
            'Wyrażam zgodę na wskazanie ' . $fundGen . ' jako wydawcy publikacji w jej metryczce oraz w zgłoszeniu w systemie e-ISBN. Niniejsza zgoda na wskazanie wydawcy sama przez się nie stanowi przeniesienia autorskich praw majątkowych; podstawę i zakres korzystania z utworu określa uprawnienie wskazane powyżej lub odrębna umowa.',
        ];
        foreach ($items as $i => $t) $h .= '<p class="n">' . ($i + 1) . '.&nbsp;&nbsp;' . $t . '</p>';
        $h .= '<p class="n">7.&nbsp;&nbsp;Potwierdzam, że poniższe dane publikacji są prawidłowe według mojej wiedzy:</p><ul>'
            . '<li>Autorzy: <b>' . self::e($autorzy) . '</b></li><li>Tytuł i podtytuł: <b>' . $tp . '</b></li>'
            . '<li>Wydanie i postać edytorska/format: <b>' . self::e($v['wydanie']) . '</b>; ' . $postTxt . '</li>'
            . '<li>Język: ' . $f('jezyk') . '</li><li>Planowany rok wydania: ' . $f('rok') . '</li><li>Sposób udostępniania lub dystrybucji: ' . $f('dystrybucja') . '</li></ul>';
        $h .= '<p class="j">Zobowiązuję się poinformować Wydawcę o ujawnieniu okoliczności mogących podważyć prawdziwość powyższych oświadczeń lub zakres mojego uprawnienia.</p>';
        $h .= $sig('czytelny podpis Oświadczającego/ej<br>' . self::e($v['imie_nazwisko']), true);

        // ── Część II
        $h .= '<pagebreak /><h2>CZĘŚĆ II — PROŚBA AUTORA/AUTORKI DO FUNDACJI O WYSTĄPIENIE O ISBN</h2>' . $date;
        $h .= '<p>Do:<br><b>' . $fundName . '</b><br>ul. Zamknięta 10/1.5<br>30-554 Kraków</p>';
        $h .= '<p class="c"><b>Prośba o wystąpienie o nadanie numeru ISBN</b></p>';
        $h .= '<p class="j">Ja, ' . $f('imie_nazwisko') . ', zamieszkały/a pod adresem ' . $f('adres') . ', zwracam się z prośbą o podjęcie przez ' . $fundAcc
            . ', jako planowanego wydawcę, czynności zmierzających do uzyskania numeru ISBN dla publikacji mojego autorstwa, której dane wskazuję poniżej.</p>';
        $h .= '<p class="n">1.&nbsp;&nbsp;Tytuł i podtytuł: <b>' . $tp . '</b></p><p class="n">2.&nbsp;&nbsp;Wydanie: ' . $f('wydanie') . '</p>'
            . '<p class="n">3.&nbsp;&nbsp;Planowana postać lub format publikacji: ' . $postTxt . '</p><p class="n">4.&nbsp;&nbsp;Język i planowany rok wydania: ' . $f('jezyk') . '; ' . $f('rok') . '</p>';
        $h .= '<p class="j">Proszę o poinformowanie mnie o podjęciu sprawy, ewentualnych brakach wymagających uzupełnienia oraz numerze lub numerach ISBN uzyskanych dla zgłoszonych postaci publikacji.</p>';
        $h .= '<p class="j">W załączeniu przekazuję oświadczenie o prawach do publikacji zamieszczone w Części I' . ($v['zalacznik'] !== '' ? ' oraz <b>' . self::e($v['zalacznik']) . '</b>' : '') . '.</p>';
        $h .= '<p class="j">Niniejsza prośba nie przenosi na Fundację autorskich praw majątkowych ani nie zastępuje odrębnego uzgodnienia podstawy i zakresu uprawnienia Fundacji do wydania publikacji.</p>';
        $h .= $sig('podpis autora/autorki<br>' . self::e($v['imie_nazwisko']), true);

        // ── Część III
        $h .= '<pagebreak /><h2>CZĘŚĆ III — WNIOSEK O NADANIE NUMERU ISBN</h2><p class="r">Kraków, dnia ' . self::DOTS . '</p>';
        $h .= '<p>Do:<br><b>Biblioteka Narodowa — system e-ISBN</b></p>';
        $h .= '<p>Wnioskodawca / wydawca (odrębny od autora):<br><b>' . $fundName . '</b><br>' . $fundAddr . '<br>KRS: ' . $o('krs') . '<br>E-mail: ' . $o('email') . '<br>Telefon: ' . $o('tel') . '</p>';
        $h .= '<p class="c"><b>WNIOSEK O NADANIE NUMERU ISBN</b></p>';
        $h .= '<p class="j">Zwracam się z wnioskiem o nadanie numeru lub numerów ISBN dla publikacji, której autorem/autorką jest osoba fizyczna wskazana poniżej, a którą do wydania zgłasza wskazana wyżej Fundacja jako Wydawca. Dane publikacji:</p>';
        $h .= '<p class="n">1.&nbsp;&nbsp;Tytuł: ' . $title . '; podtytuł: ' . $f('podtytul') . '</p>'
            . '<p class="n">2.&nbsp;&nbsp;Autor/autorka (osoba fizyczna, odrębna od Wydawcy): <b>' . self::e($autorzy) . '</b></p>'
            . '<p class="n">3.&nbsp;&nbsp;Numer i opis wydania: ' . $f('wydanie') . '</p><p class="n">4.&nbsp;&nbsp;Język publikacji: ' . $f('jezyk') . '</p>'
            . '<p class="n">5.&nbsp;&nbsp;Planowany rok i miejsce wydania: ' . $f('rok') . '; ' . $f('miejsce') . '</p>'
            . '<p class="n">6.&nbsp;&nbsp;Planowany sposób udostępniania lub dystrybucji: ' . $f('dystrybucja') . '</p>'
            . '<p class="n">7.&nbsp;&nbsp;Zgłaszane postacie edytorskie/formaty publikacji:</p><ul>';
        foreach ($post as $p) $h .= '<li><b>' . self::e($p) . '</b></li>';
        $h .= '</ul><p class="n">8.&nbsp;&nbsp;Wnioskowana liczba numerów ISBN: <b>' . count($post) . '</b> (po jednym dla każdej postaci)</p>';
        $h .= '<p class="j">Oświadczam, że dane podane we wniosku są zgodne z informacjami posiadanymi przez Wnioskodawcę na dzień jego złożenia. Proszę o przekazanie informacji o nadanych numerach ISBN lub o brakach wymagających uzupełnienia na wskazany wyżej adres e-mail.</p>';
        $h .= '<p>Załączniki:</p><p class="n">1.&nbsp;&nbsp;Oświadczenie o prawach do publikacji — Część I niniejszego dokumentu.</p>'
            . '<p class="n">2.&nbsp;&nbsp;Prośba autora/autorki o wystąpienie o ISBN — Część II niniejszego dokumentu.</p>';
        $h .= $sig('podpis osoby lub osób uprawnionych do reprezentacji Wnioskodawcy/Wydawcy zgodnie z aktualnym sposobem reprezentacji', false, 'Tu podpisuje Fundacja — autor nie podpisuje');
        return $h;
    }

    /** Formy „autor/autorka” → jedna, zgodnie z wyborem Pani (K) / Pan (M). Bez wyboru zostają obie. */
    public static function gender(string $html, string $plec): string
    {
        if ($plec !== 'K' && $plec !== 'M') return $html;
        $pairs = ['Oświadczającego/ej' => ['Oświadczającego', 'Oświadczającej'], 'Oświadczający/a' => ['Oświadczający', 'Oświadczająca'],
                  'AUTORA/AUTORKI' => ['AUTORA', 'AUTORKI'], 'Autor/autorka' => ['Autor', 'Autorka'], 'autor/autorka' => ['autor', 'autorka'],
                  'autorem/autorką' => ['autorem', 'autorką'], 'autora/autorki' => ['autora', 'autorki'], 'twórcą/twórczynią' => ['twórcą', 'twórczynią'],
                  'zamieszkały/a' => ['zamieszkały', 'zamieszkała']];
        $i = $plec === 'K' ? 1 : 0;
        return strtr($html, array_map(fn($p) => $p[$i], $pairs));
    }

    /** Postacie edytorskie: jedna w wierszu (albo po średniku). */
    public static function lines(string $s): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\n;]+/', $s) ?: []), 'strlen'));
    }

    public static function filename(array $v): string
    {
        $s = trim((string)preg_replace('/[^A-Za-z0-9]+/', '_', (string)(iconv('UTF-8', 'ASCII//TRANSLIT', (string)$v['imie_nazwisko']) ?: '')), '_');
        return 'pakiet_ISBN' . ($s !== '' ? '_' . $s : '') . '.pdf';
    }

    private static function org(): array
    {
        $g = fn(string ...$keys) => (function () use ($keys) {
            if (!function_exists('org_setting')) return '';
            foreach ($keys as $k) { $x = trim((string)org_setting($k)); if ($x !== '') return $x; }
            return '';
        })();
        return ['krs' => $g('org_krs'), 'email' => $g('org_email'), 'tel' => $g('org_telefon', 'org_tel')];
    }

    private static function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

    private static function css(): string
    {
        return 'body{font-size:10pt;line-height:1.4;color:#111}h1{font-size:13pt;text-align:center;margin:0 0 4mm}'
            . 'h2{font-size:11pt;text-align:center;margin:2mm 0 3mm}.c{text-align:center;margin:3mm 0}.r{text-align:right;margin:0 0 3mm}'
            . '.j{text-align:justify;margin:0 0 2.4mm}.n{text-align:justify;margin:0 0 2.4mm 7mm;text-indent:-7mm}ul{margin:0 0 2.4mm 10mm}'
            . 'table.sig{width:100%;margin-top:12mm;border-collapse:collapse;page-break-inside:avoid}table.sig td{text-align:center;vertical-align:top;font-size:8.5pt}'
            . '.line{border-top:0.3mm solid #000;margin:0 0 1.5mm}'
            . 'td.sigl{width:45%;text-align:right;vertical-align:top;padding:11mm 3mm 0 0}'
            . 'td.sigline{height:16mm;border-bottom:0.3mm solid #000}td.sigwho{text-align:center;vertical-align:top;font-size:8.5pt;padding-top:1.5mm}'
            . '.here{font-family:dejavusans;font-size:11pt;font-weight:bold;color:#111;background-color:#ffd60a;border:0.5mm solid #b38f00;padding:1.5mm 3mm}'
            . '.nothere{font-family:dejavusans;font-size:8pt;font-style:italic;color:#555}';
    }
}
