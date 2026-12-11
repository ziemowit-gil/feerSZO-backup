<?php
/**
 * modules/rodo_register/logic/rodoDocx.php — raporty RODO jako plik Word (.docx, PHPWord).
 * Obsługiwane: czynnosci (karta na każdą czynność), zbiory (tabela wg formy zbioru), podmioty (tabela).
 * Dane te same co wydruk/PDF (RodoRegisterController::reportData).
 */

use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\SimpleType\Jc;

const RODO_DOCX_TYPES = ['czynnosci', 'zbiory', 'podmioty', 'lokalizacje', 'ryzyko', 'toms'];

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

    require_once __DIR__ . '/rodoColumns.php';
    $landscape = $typ !== 'czynnosci' && count($data['kol'] ?? rodoSelectedCols($typ, [])) > 5;   // szeroka tabela — poziomo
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
    if (($data['filtry_opis'] ?? '') !== '') $sec->addText('Zakres: ' . $data['filtry_opis'], ['name' => 'Arial', 'size' => 9, 'color' => '444444'], ['spaceAfter' => 200]);

    $txt = function ($cell, ?string $v, array $font = []) {
        $v = trim((string)$v);
        foreach (preg_split('/\R/u', $v === '' ? '—' : $v) as $line) $cell->addText($line, $font + ['name' => 'Arial', 'size' => 9], ['spaceAfter' => 0]);
    };
    $head = fn() => ['bold' => true, 'size' => 9];
    $grey = ['bgColor' => 'E9E9E9'];

    require_once __DIR__ . '/rodoColumns.php';
    $kol  = $data['kol'] ?? rodoSelectedCols($typ, []);
    $defs = RODO_REPORT_COLS[$typ] ?? [];
    if ($typ === 'czynnosci') {
        $c1 = 3000; $c2 = $width - $c1;
        foreach ($rows as $i => $a) {
            $sec->addTitle(($i + 1) . '. ' . $a['zbior'], 2);
            $fields = array_values(array_filter($kol, fn($k) => $k !== 'zbior'));
            if (!$fields) continue;
            $t = $sec->addTable('rodo');
            foreach ($fields as $k) {
                $t->addRow(null, ['cantSplit' => true]);
                $txt($t->addCell($c1, $grey), $defs[$k][0], $head());
                $txt($t->addCell($c2), rodoColText($typ, $k, $a));
            }
        }
    } elseif (in_array($typ, ['zbiory', 'podmioty', 'lokalizacje', 'ryzyko', 'toms'], true)) {
        // szerokości kolumn proporcjonalnie: długie opisy szerzej, krótkie wartości wąsko
        $long  = ['zbior', 'nazwa', 'lokalizacja', 'moduly', 'kategorie_danych', 'zakres', 'cel', 'podstawa', 'retencja', 'srodki', 'zbiory', 'ryzyko_opis', 'toms_txt', 'opis', 'ryzyko_p', 'ryzyko_s'];
        $wt    = array_map(fn($k) => in_array($k, $long, true) ? 3 : 1, $kol);
        $lpW   = 600;
        $unit  = ($width - $lpW) / max(1, array_sum($wt));
        $cols  = [['Lp.', $lpW]];
        foreach ($kol as $j => $k) $cols[] = [$defs[$k][0], (int)floor($unit * $wt[$j])];
        $t = $sec->addTable('rodo');
        $t->addRow(null, ['tblHeader' => true]);
        foreach ($cols as [$l, $w]) $txt($t->addCell($w, $grey), $l, $head());
        $cur = null;
        foreach ($rows as $i => $a) {
            if ($typ === 'zbiory' && $cur !== $a['forma']) {
                $cur = $a['forma'];
                $t->addRow(null, ['cantSplit' => true]);
                $txt($t->addCell($width, $grey + ['gridSpan' => count($cols)]), 'Forma zbioru: ' . (RODO_FORMY[$cur] ?? $cur), ['bold' => true]);
            }
            $t->addRow(null, ['cantSplit' => true]);
            $txt($t->addCell($lpW), (string)($i + 1), ['size' => 9]);
            foreach ($kol as $j => $k) $txt($t->addCell($cols[$j + 1][1]), rodoColText($typ, $k, $a), (in_array($k, ['zbior', 'nazwa'], true) || ($k === 'lokalizacja' && $typ === 'lokalizacje')) ? ['bold' => true, 'size' => 9] : ['size' => 9]);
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
