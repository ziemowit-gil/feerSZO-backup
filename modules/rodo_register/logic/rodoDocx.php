<?php
/**
 * modules/rodo_register/logic/rodoDocx.php — raporty RODO jako plik Word (.docx, PHPWord).
 * Obsługiwane: czynnosci (karta na każdą czynność), zbiory (tabela wg formy zbioru), podmioty (tabela).
 * Dane te same co wydruk/PDF (RodoRegisterController::reportData).
 */

use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\SimpleType\Jc;

const RODO_DOCX_TYPES = ['czynnosci', 'zbiory', 'podmioty'];

/** Zapisuje raport do pliku tymczasowego i zwraca jego ścieżkę. */
function rodoReportDocx(array $data): string {
    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
    $er = error_reporting(error_reporting() & ~E_DEPRECATED);   // PHPWord na nowym PHP zgłasza Deprecated — nie może trafić do pliku
    try { return rodoBuildDocx($data); } finally { error_reporting($er); }
}

function rodoBuildDocx(array $data): string {
    $typ = (string)$data['typ'];
    $rows = $data['rows'] ?? [];

    $pw = new PhpWord();
    $pw->setDefaultFontName('Arial');
    $pw->setDefaultFontSize(10);
    $pw->getDocInfo()->setTitle((string)$data['tytul'])->setCreator((string)$data['org'])->setCompany((string)$data['org']);
    $pw->addTitleStyle(1, ['name' => 'Arial', 'size' => 15, 'bold' => true], ['spaceAfter' => 60, 'keepNext' => true]);
    $pw->addTitleStyle(2, ['name' => 'Arial', 'size' => 12, 'bold' => true], ['spaceBefore' => 240, 'spaceAfter' => 80, 'keepNext' => true]);
    $pw->addTableStyle('rodo', ['borderSize' => 4, 'borderColor' => '666666', 'cellMargin' => 70, 'layout' => 'fixed']);

    $landscape = $typ === 'zbiory';
    $sec = $pw->addSection([
        'orientation' => $landscape ? 'landscape' : 'portrait', 'paperSize' => 'A4',
        'marginLeft' => 1000, 'marginRight' => 1000, 'marginTop' => 1000, 'marginBottom' => 1000,
    ]);
    $width = $landscape ? 16838 - 2000 : 11906 - 2000;
    $foot = $sec->addFooter();
    $codes = $data['codes'] ?? null;   // tylko dokument do EZD: kod QR + Code128 z rejestru dokumentów
    if ($codes && (!empty($codes['qr']) || !empty($codes['bar']))) {
        $ft = $foot->addTable(['cellMargin' => 0, 'layout' => 'fixed']);
        $ft->addRow();
        $img = function ($cell, ?string $png, int $w, int $h) {
            if (!$png) return;
            $f = sys_get_temp_dir() . '/rodoqr_' . bin2hex(random_bytes(6)) . '.png';
            file_put_contents($f, $png);
            $GLOBALS['_rodo_docx_tmp'][] = $f;
            $cell->addImage($f, ['width' => $w, 'height' => $h]);
        };
        $img($ft->addCell(900), $codes['qr'] ?? null, 36, 36);
        $c = $ft->addCell($width - 900);
        $img($c, $codes['bar'] ?? null, 150, 22);
        $c->addText(trim(($codes['code'] ?? '') . ' · ' . ($codes['doc_number'] ?? ''), ' ·'), ['name' => 'Arial', 'size' => 7, 'color' => '555555'], ['spaceAfter' => 0]);
    }
    $foot->addPreserveText(
        trim($data['org'] . ' · ' . $data['tytul']) . ' · stan na ' . $data['kiedy'] . ($codes ? '' : ' · do użytku wewnętrznego') . ' · strona {PAGE} z {NUMPAGES}',
        ['name' => 'Arial', 'size' => 7, 'color' => '555555'], ['alignment' => Jc::CENTER]
    );

    $sec->addTitle((string)$data['tytul'], 1);
    $sec->addText(trim($data['org'] . ' · stan na ' . $data['kiedy'] . ($data['kto'] !== '' ? ' · wygenerował(a): ' . $data['kto'] : '')),
        ['name' => 'Arial', 'size' => 9, 'color' => '444444'], ['spaceAfter' => 200]);

    $txt = function ($cell, ?string $v, array $font = []) {
        $v = trim((string)$v);
        foreach (preg_split('/\R/u', $v === '' ? '—' : $v) as $line) $cell->addText($line, $font + ['name' => 'Arial', 'size' => 9], ['spaceAfter' => 0]);
    };
    $head = fn() => ['bold' => true, 'size' => 9];
    $grey = ['bgColor' => 'E9E9E9'];

    if ($typ === 'czynnosci') {
        $tak = fn($v) => $v ? 'tak' : 'nie';
        $labels = [
            'forma'             => 'Forma zbioru i miejsce przechowywania',
            'rola'              => 'Rola organizacji',
            'cel'               => 'Cel przetwarzania',
            'podstawa'          => 'Podstawa prawna',
            'kategorie_osob'    => 'Kategorie osób',
            'kategorie_danych'  => 'Kategorie danych',
            'szczegolne'        => 'Dane szczególnych kategorii (art. 9–10)',
            'odbiorcy'          => 'Odbiorcy',
            'transfer_poza_eog' => 'Przekazanie poza EOG',
            'retencja'          => 'Planowany termin usunięcia',
            'srodki'            => 'Środki techniczne i organizacyjne (art. 32)',
            'dpia'              => 'Ocena skutków (DPIA)',
            'wlasciciel'        => 'Właściciel merytoryczny',
            'moduly'            => 'Moduły / tabele w SZO',
            'status'            => 'Status wpisu',
        ];
        $c1 = 3000; $c2 = $width - $c1;
        foreach ($rows as $i => $a) {
            $sec->addTitle(($i + 1) . '. ' . $a['zbior'], 2);
            $t = $sec->addTable('rodo');
            foreach ($labels as $k => $label) {
                $v = match ($k) {
                    'forma'      => (RODO_FORMY[$a['forma'] ?? ''] ?? ($a['forma'] ?? '')) . (($a['lokalizacja'] ?? '') !== '' ? "\n" . $a['lokalizacja'] : ''),
                    'szczegolne' => $tak($a['szczegolne'] ?? 0),
                    'dpia'       => str_replace('_', ' ', (string)($a['dpia'] ?? '')),
                    default      => (string)($a[$k] ?? ''),
                };
                $t->addRow(null, ['cantSplit' => true]);
                $txt($t->addCell($c1, $grey), $label, $head());
                $txt($t->addCell($c2), $v);
            }
        }
    } elseif ($typ === 'zbiory') {
        $cols = [['Lp.', 600], ['Zbiór', 2600], ['Miejsce przechowywania', 2400], ['Moduły / tabele w SZO', 2900], ['Kategorie danych', 3600], ['Dane szczególne', 1000], ['Właściciel', 1000], ['Status', 738]];
        $t = $sec->addTable('rodo');
        $t->addRow(null, ['tblHeader' => true]);
        foreach ($cols as [$l, $w]) $txt($t->addCell($w, $grey), $l, $head());
        $cur = null;
        foreach ($rows as $i => $a) {
            if ($cur !== $a['forma']) {
                $cur = $a['forma'];
                $t->addRow(null, ['cantSplit' => true]);
                $txt($t->addCell($width, $grey + ['gridSpan' => count($cols)]), 'Forma zbioru: ' . (RODO_FORMY[$cur] ?? $cur), ['bold' => true]);
            }
            $t->addRow(null, ['cantSplit' => true]);
            $vals = [(string)($i + 1), $a['zbior'], $a['lokalizacja'] ?? '', $a['moduly'] ?? '', $a['kategorie_danych'] ?? '', ($a['szczegolne'] ?? 0) ? 'tak' : 'nie', $a['wlasciciel'] ?? '', $a['status'] ?? ''];
            foreach ($cols as $j => [, $w]) $txt($t->addCell($w), $vals[$j], $j === 1 ? ['bold' => true, 'size' => 9] : ['size' => 9]);
        }
    } elseif ($typ === 'podmioty') {
        $stat = ['brak' => 'brak umowy', 'w_toku' => 'w toku', 'podpisana' => 'podpisana', 'nie_dotyczy' => 'nie dotyczy (odrębny administrator)'];
        $cols = [['Lp.', 500], ['Podmiot', 1800], ['Zakres powierzenia', 2806], ['Kraj', 900], ['Podstawa transferu', 1300], ['Umowa powierzenia', 1300], ['Data umowy', 1300]];
        $t = $sec->addTable('rodo');
        $t->addRow(null, ['tblHeader' => true]);
        foreach ($cols as [$l, $w]) $txt($t->addCell($w, $grey), $l, $head());
        foreach ($rows as $i => $p) {
            $t->addRow(null, ['cantSplit' => true]);
            $vals = [(string)($i + 1), $p['nazwa'], $p['zakres'], $p['kraj'], $p['transfer_podstawa'], $stat[$p['umowa_status']] ?? $p['umowa_status'], $p['umowa_data'] ?? ''];
            foreach ($cols as $j => [, $w]) $txt($t->addCell($w), $vals[$j], $j === 1 ? ['bold' => true, 'size' => 9] : ['size' => 9]);
        }
    }

    $sec->addTextBreak(2);
    $sign = $sec->addTable(['cellMargin' => 70, 'layout' => 'fixed', 'width' => $width, 'unit' => 'dxa']);
    $sign->addRow(600, ['cantSplit' => true]);
    $line = ['borderTopSize' => 6, 'borderTopColor' => '000000', 'valign' => 'top'];
    $sf = ['name' => 'Arial', 'size' => 9];
    $sign->addCell((int)($width * 0.4), $line)->addText('Sporządził(a)', $sf);
    $sign->addCell((int)($width * 0.2));
    $sign->addCell((int)($width * 0.4), $line)->addText('Zatwierdził(a): data i podpis', $sf);

    $tmp = rtrim(defined('UPLOAD_DIR') ? UPLOAD_DIR : sys_get_temp_dir(), '/') . '/rodo_docx_' . bin2hex(random_bytes(6)) . '.docx';
    IOFactory::createWriter($pw, 'Word2007')->save($tmp);
    foreach ($GLOBALS['_rodo_docx_tmp'] ?? [] as $f) @unlink($f);
    $GLOBALS['_rodo_docx_tmp'] = [];
    return $tmp;
}
