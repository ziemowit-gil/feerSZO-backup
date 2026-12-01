<?php
declare(strict_types=1);

/**
 * modules/tiSzkWizard/lib/SzkWizardPdf.php — PDF „Umowy o świadczenie usług szkoleniowych” (SZK) z danych wpisanych
 * przez uczestnika w publicznym kreatorze. Treść, odmiana i warianty finansowania pochodzą z TiTrainingContract
 * (modules/ti_training_contract) — ta sama umowa, co DOCX w panelu kadry, tu składana w mPDF.
 *
 * Pola Fundacji (numer, data, program szkolenia, kwoty, reprezentant…): wartość z systemu, jeżeli jest (defaults()
 * i orgDefaults()), inaczej miejsce do uzupełnienia na szarym tle z dopiskiem „wypełnia Fundacja”. Technika: przed
 * render() znacznik \x01klucz\x02 w miejsce {klucz}, po render() i escapowaniu znacznik → <span class="fund">.
 */
require_once dirname(__DIR__, 2) . '/ti_training_contract/logic/trainingContract.php';

final class SzkWizardPdf
{
    /** Pola wypełniane przez Fundację (kolejność = kolejność w zestawieniu na końcu). */
    public const FUND_FIELDS = [
        'nr' => 'Numer umowy', 'data' => 'Data zawarcia', 'temat' => 'Tematyka szkolenia', 'wymiar' => 'Łączny wymiar szkolenia',
        'prowadzacy' => 'Prowadzący / prowadząca', 'cel' => 'Cel kształcenia', 'zakres' => 'Zakres tematyczny',
        'wynagrodzenie' => 'Łączne wynagrodzenie (zł)', 'kwota_platnik' => 'Kwota płatnika publicznego (zł)',
        'kwota_kursant' => 'Kwota uczestnika (zł)', 'platnik' => 'Płatnik publiczny', 'rachunek' => 'Rachunek bankowy Fundacji',
        'faktura_na' => 'Faktura wystawiana na', 'regon' => 'REGON Fundacji', 'reprezentant' => 'Reprezentant Fundacji',
        'zrodlo_publ' => 'Źródło finansowania publicznego', 'fund_email' => 'E-mail Fundacji', 'fund_tel' => 'Telefon Fundacji',
        'platforma_uwagi' => 'Platforma — uwagi',
    ];

    /** Bajty PDF. $d — wynik TiTrainingContract::normalize() z danymi uczestnika. */
    public static function build(array $d): string
    {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $d['nr'] = '';
        $d['data'] = '';
        if (trim((string)($d['rachunek'] ?? '')) === '') $d['rachunek'] = self::tiAccount();
        $fund = self::fundBlanks($d);
        $tmp = UPLOAD_DIR . 'mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavuserif', 'tempDir' => $tmp,
                             'margin_left' => 20, 'margin_right' => 20, 'margin_top' => 16, 'margin_bottom' => 24, 'margin_footer' => 6]);
        $m->SetTitle('Umowa o świadczenie usług szkoleniowych — ' . ($d['imie_nazwisko'] ?: 'projekt'));
        $m->SetCreator('SZO — kreator umowy szkoleniowej');
        // kody rejestru: każdy pobrany projekt ma własny kod (w rejestrze tylko tytuł, bez danych osobowych)
        require_once dirname(__DIR__, 2) . '/doc_registry/lib/MpdfCodesFooter.php';
        MpdfCodesFooter::apply($m, DocRegistry::printCodes('szk_kreator', date('YmdHis') . '-' . bin2hex(random_bytes(4)), 'Umowa szkoleniowa SZK — projekt z kreatora uczestnika'),
            'Umowa o świadczenie usług szkoleniowych');
        $m->WriteHTML(self::html($d, $fund));
        return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    /** Klucze pól Fundacji, które w tym dokumencie zostają do uzupełnienia. */
    public static function fundBlanks(array $d): array
    {
        $out = [];
        foreach (self::FUND_FIELDS as $k => $_) {
            if (trim((string)($d[$k] ?? '')) !== '') continue;
            if ($k === 'platnik' || $k === 'kwota_platnik' || $k === 'zrodlo_publ') { if (($d['finansowanie'] ?? '') !== 'publiczne') continue; }
            if ($k === 'kwota_kursant' && ($d['finansowanie'] ?? '') === 'osoba_trzecia') continue;
            $out[$k] = true;
        }
        return $out;
    }

    public static function html(array $d, array $fund): string
    {
        $r = function (string $tpl) use ($d, $fund): string {
            $map = [];
            foreach ($fund as $k => $_) $map['{' . $k . '}'] = "\x01" . $k . "\x02";
            if (isset($fund['data'])) $map['{data_pl}'] = "\x01data\x02";
            $txt = TiTrainingContract::render(strtr($tpl, $map), $d);
            return preg_replace_callback('/\x01([a-z_]+)\x02/', fn($x) => '<span class="fund">' . str_repeat('&nbsp;', in_array($x[1], ['nr', 'data', 'regon'], true) ? 14 : 22)
                . '<span class="fl">wypełnia Fundacja</span></span>', htmlspecialchars($txt, ENT_QUOTES, 'UTF-8'));
        };
        $third = ($d['finansowanie'] ?? '') === 'osoba_trzecia';
        $h = '<style>' . self::css() . '</style>';
        $h .= '<div class="legend"><b>Pola na szarym tle wypełnia Fundacja.</b> Pozostałe dane wpisała osoba zawierająca umowę w kreatorze. '
            . 'Dokument nie jest jeszcze zawarty — umowę podpisują obie Strony po uzupełnieniu pól przez Fundację.</div>';
        $h .= '<h1>UMOWA O ŚWIADCZENIE USŁUG SZKOLENIOWYCH</h1><p class="c"><b>Nr ' . $r('{nr}') . '</b></p>';
        foreach (TiTrainingContract::preamble($d) as $p) $h .= '<p class="j">' . $r($p) . '</p>';
        foreach (TiTrainingContract::paragraphs($d) as $i => [$title, $items]) {
            $h .= '<p class="ph">§ ' . ($i + 1) . '<br>' . $r($title) . '</p>';
            foreach ($items as $n => $t) $h .= '<p class="n">' . ($n + 1) . '.&nbsp;&nbsp;' . $r($t) . '</p>';
        }
        // podpisy
        $cells = [['Fundacja', '', true], [$r('{K}'), (string)($d['imie_nazwisko'] ?? ''), false]];
        if ($third) $cells[] = ['Płatnik', (string)($d['platnik_osoba'] ?? ''), false];
        $w = (int)floor(100 / count($cells));
        $h .= '<table class="sig"><tr>';
        foreach ($cells as [$who, $name, $isFund]) {
            $h .= '<td style="width:' . $w . '%"' . ($isFund ? ' class="sigf"' : '') . '><div class="line"></div>' . $who
                . ($name !== '' ? '<br>' . htmlspecialchars($name) : '') . ($isFund ? '<br><span class="fl">podpis reprezentanta — wypełnia Fundacja</span>' : '') . '</td>';
        }
        $h .= '</tr></table>';
        // załączniki
        foreach (TiTrainingContract::annexes($d) as [$head, $sub, $blocks]) {
            $h .= '<pagebreak /><p class="r"><b>' . htmlspecialchars($head) . '</b></p>';
            foreach (explode("\n", $sub) as $line) $h .= '<p class="c"><b>' . htmlspecialchars($line) . '</b></p>';
            $h .= '<p class="c small"><i>' . $r('do umowy nr {nr} z dnia {data_pl}') . '</i></p>';
            foreach ($blocks as $b) {
                if (isset($b['h'])) $h .= '<p class="j"><b>' . htmlspecialchars($b['h']) . '</b></p>';
                elseif (isset($b['box'])) $h .= '<p class="n">&#9744;&nbsp;&nbsp;' . $r($b['box']) . '</p>';
                elseif (isset($b['n'])) foreach ($b['n'] as $n => $tx) $h .= '<p class="n">' . ($n + 1) . '.&nbsp;&nbsp;' . $r($tx) . '</p>';
                else $h .= '<p class="j">' . $r($b['p']) . '</p>';
            }
        }
        // zestawienie pól Fundacji
        if ($fund) {
            $h .= '<pagebreak /><h2>Do uzupełnienia przez Fundację</h2><p class="small">Pola, których system nie mógł wypełnić. Po uzupełnieniu Fundacja przekazuje umowę do podpisu.</p><table class="ft">';
            foreach (self::FUND_FIELDS as $k => $label) if (isset($fund[$k])) $h .= '<tr><th>' . htmlspecialchars($label) . '</th><td class="fundc">&nbsp;</td></tr>';
            $h .= '</table>';
        }
        return $h;
    }

    private static function css(): string
    {
        return 'body{font-size:10pt;line-height:1.35;color:#111}h1{font-size:12.5pt;text-align:center;margin:4mm 0 1mm}h2{font-size:12pt;margin:0 0 2mm}'
            . '.c{text-align:center;margin:0 0 2mm}.r{text-align:right;margin:0 0 2mm}.j{text-align:justify;margin:0 0 2.2mm}'
            . '.ph{text-align:center;font-weight:bold;margin:5mm 0 2mm}.n{text-align:justify;margin:0 0 2.2mm 7mm;text-indent:-7mm}.small{font-size:8.5pt}'
            . '.fund{background-color:#d9dde3;border-bottom:0.3mm solid #333}.fl{font-family:dejavusans;font-size:6.5pt;color:#333;font-style:italic}'
            . '.legend{border:0.4mm solid #555;background-color:#eef0f3;padding:2.5mm 3mm;font-family:dejavusans;font-size:8.5pt;margin-bottom:3mm}'
            . 'table.sig{width:100%;margin-top:14mm;border-collapse:collapse}table.sig td{text-align:center;vertical-align:top;font-size:9pt;padding:0 4mm}'
            . '.sigf{background-color:#d9dde3}.line{border-top:0.3mm solid #000;margin:14mm 4mm 1.5mm}'
            . 'table.ft{width:100%;border-collapse:collapse}table.ft th,table.ft td{border:0.3mm solid #777;padding:3mm;font-size:9.5pt;text-align:left;vertical-align:top}'
            . 'table.ft th{width:55mm;font-family:dejavusans;font-weight:normal}.fundc{background-color:#d9dde3;height:9mm}';
    }

    /** Rachunek „dla TI” z Ustawień organizacji (jak k30_ti_org_account(), bez ładowania includes/karty30.php). */
    private static function tiAccount(): string
    {
        if (function_exists('k30_ti_org_account')) return (string)(k30_ti_org_account()['iban'] ?? '');
        if (!function_exists('org_setting')) return '';
        foreach ((array)(json_decode((string)org_setting('org_rachunki_bankowe'), true) ?: []) as $a) {
            if (!is_array($a) || empty($a['nrb']) || empty($a['dla_ti'])) continue;
            $n = preg_replace('/\D/', '', (string)$a['nrb']);
            return strlen($n) === 26 ? implode(' ', str_split('PL' . $n, 4)) : (string)$a['nrb'];
        }
        return '';
    }

    public static function filename(array $d): string
    {
        $s = trim((string)preg_replace('/[^A-Za-z0-9]+/', '_', (string)(iconv('UTF-8', 'ASCII//TRANSLIT', (string)($d['imie_nazwisko'] ?? '')) ?: '')), '_');
        return 'umowa_szkoleniowa' . ($s !== '' ? '_' . $s : '') . '.pdf';
    }
}
