<?php
/**
 * edok/rozliczenie_umowy.php — kontrola umowy z wpływem (np. dotacja NIW na „Forum Dostępności”):
 * porównanie wpływów z umowy z wydatkami na projekcie. Ekran z wydrukiem, PDF (mPDF) i Excel. Polecenie 2026-11-30.
 *
 * Wpływy: przychody EODoK powiązane z umową (contract_type + contract_id) albo zadekretowane na wybrany projekt.
 * Wydatki: wydatki powiązane z umową („w ramach umowy”) albo z kosztem na wybranym projekcie — z uwzględnieniem
 * przeniesień kosztu (modules/edok_przeniesienia): liczy się część kosztu przypisana do projektu.
 * Projekty do porównania: domyślnie te, na które zadekretowano dokumenty tej umowy; można dodać inne.
 * Dokumenty odrzucone i wycofane nie wchodzą; zakres „zaakceptowane” albo „wszystkie” (też w obiegu).
 */
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/edok.php';
require_once dirname(__DIR__) . '/modules/edok_przeniesienia/logic/edokPrzeniesienia.php';

edok_require_access();
edok_migrate();
edokPrzMigrate();

$ctype = (string)($_GET['type'] ?? '');
$cid   = (int)($_GET['id'] ?? 0);
if (preg_match('/^([a-z_]+):(\d+)$/', (string)($_GET['umowa'] ?? ''), $m)) { $ctype = $m[1]; $cid = (int)$m[2]; }
$umowa = edok_umowa_find($ctype, $cid);
$zakres = ($_GET['zakres'] ?? 'wszystkie') === 'zaakceptowane' ? 'zaakceptowane' : 'wszystkie';
$od = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['od'] ?? '')) ? $_GET['od'] : '';
$do = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['do'] ?? '')) ? $_GET['do'] : '';

// Umowy, z których są wpływy w EODoK (lista wyboru).
$umowy = [];
foreach (db_all("SELECT contract_type, contract_id, MAX(umowa_numer) AS nr, MAX(zrodlo_przychodu) AS zr, COUNT(*) AS n FROM edok_documents
                  WHERE COALESCE(kierunek,'wydatek') = 'przychod' AND contract_id IS NOT NULL AND COALESCE(contract_type,'') <> ''
                    AND status NOT IN ('odrzucony','wycofany') GROUP BY contract_type, contract_id ORDER BY MAX(id) DESC") as $u) {
    $umowy[$u['contract_type'] . ':' . $u['contract_id']] = trim(($u['nr'] ?: '#' . $u['contract_id']) . ($u['zr'] ? ' · ' . $u['zr'] : '')) . ' (' . (int)$u['n'] . ' wpł.)';
}

$norm = fn(string $p) => mb_strtolower(trim($p));
$dataExpr = "substr(COALESCE(NULLIF(data_wplywu,''), NULLIF(data_wystawienia,''), created_at), 1, 10)";
$statusSql = $zakres === 'zaakceptowane' ? "status = 'zaakceptowany'" : "status NOT IN ('odrzucony','wycofany')";
$okresSql = ($od !== '' ? " AND {$dataExpr} >= " . db()->quote($od) : '') . ($do !== '' ? " AND {$dataExpr} <= " . db()->quote($do) : '');

$projekty = []; $sugerowane = [];
$wplywy = []; $wydatki = [];
if ($umowa) {
    $linked = db_all("SELECT * FROM edok_documents WHERE contract_type = ? AND contract_id = ? AND status NOT IN ('odrzucony','wycofany')", [$ctype, $cid]);
    foreach ($linked as $d) if (trim((string)$d['projekt']) !== '') $sugerowane[$norm($d['projekt'])] = trim((string)$d['projekt']);
    // Projekty: z formularza (p=1 oznacza, że formularz był wysłany), inaczej sugerowane.
    if (!empty($_GET['p'])) {
        foreach ((array)($_GET['projekty'] ?? []) as $p) if (trim((string)$p) !== '') $projekty[$norm((string)$p)] = trim((string)$p);
        if (trim((string)($_GET['projekt_inny'] ?? '')) !== '') $projekty[$norm($_GET['projekt_inny'])] = trim((string)$_GET['projekt_inny']);
    } else {
        $projekty = $sugerowane;
    }

    $all = db_all("SELECT *, {$dataExpr} AS data_dok FROM edok_documents WHERE {$statusSql}{$okresSql} ORDER BY data_dok, id");
    $alok = edokPrzAlokacjaMany(array_column($all, null, 'id'));   // podział dekretacji po kwocie i przeniesienia kosztu
    foreach ($all as $d) {
        $isLinked = ($d['contract_type'] ?? '') === $ctype && (int)($d['contract_id'] ?? 0) === $cid;
        $brutto = _edok_kwota_float((string)$d['kwota_brutto']);
        $netto  = _edok_kwota_float((string)$d['kwota_netto']);
        $vat    = _edok_kwota_float((string)$d['kwota_vat']);
        if ($netto == 0.0 && $vat == 0.0) $netto = $brutto;
        if (($d['kierunek'] ?? 'wydatek') === 'przychod') {
            $czP = 0.0; $gdzieP = [];
            foreach (($alok[(int)$d['id']] ?? [edokPrzKey((string)$d['rodzaj_dzialalnosci'], (string)$d['projekt']) => $brutto]) as $k => $kwP) {
                [, $pz] = edokPrzSplitKey($k);
                if ($projekty && isset($projekty[$norm($pz)])) { $czP += $kwP; $gdzieP[] = trim($pz); }
            }
            if (!$isLinked && $czP == 0.0) continue;
            $d['_kw'] = $czP != 0.0 ? round($czP, 2) : $brutto;
            $d['_powod'] = $czP != 0.0 ? 'projekt ' . implode(', ', array_unique($gdzieP)) . ($isLinked ? ' · z umowy' : '') . (abs($d['_kw'] - $brutto) > 0.005 ? ' (część dokumentu)' : '') : 'z umowy';
            $wplywy[] = $d;
            continue;
        }
        if ((int)($d['rozrachunek'] ?? 0) === 1) continue;   // rozrachunek (PIT, ZUS pracownika) — nie koszt
        // Wydatek: część kosztu na wybranych projektach (po przeniesieniach) albo cały, gdy powiązany z umową.
        $podzial = $alok[(int)$d['id']] ?? [edokPrzKey((string)$d['rodzaj_dzialalnosci'], (string)$d['projekt']) => $brutto];
        $czesc = 0.0; $gdzie = [];
        foreach ($podzial as $k => $kw) {
            [, $pz] = edokPrzSplitKey($k);
            if ($projekty && isset($projekty[$norm($pz)])) { $czesc += $kw; $gdzie[] = trim($pz); }
        }
        if ($czesc == 0.0 && !$isLinked) continue;
        $kw = $czesc != 0.0 ? $czesc : $brutto;
        $f = $brutto != 0.0 ? $kw / $brutto : 1.0;
        $d['_kw'] = round($kw, 2);
        $d['_netto'] = round($netto * $f, 2);
        $d['_vat'] = round($d['_kw'] - $d['_netto'], 2);
        if ($vat == 0.0) { $d['_netto'] = $d['_kw']; $d['_vat'] = 0.0; }
        $d['_czesc'] = abs($d['_kw'] - $brutto) > 0.005;
        $d['_powod'] = $czesc != 0.0 ? 'projekt ' . implode(', ', array_unique($gdzie)) . ($isLinked ? ' · w ramach umowy' : '') : 'w ramach umowy';
        $wydatki[] = $d;
    }
}

$sum = fn(array $rows, string $k = '_kw') => array_sum(array_map(fn($r) => (float)$r[$k], $rows));
$sW = $sum($wplywy); $sX = $sum($wydatki);
$saldo = round($sW - $sX, 2);
$oplacone = $sum(array_filter($wydatki, fn($d) => ($d['status_platnosci'] ?? '') === 'oplacony' || !empty($d['zaplacono_przed'])));
$wObiegu = $sum(array_filter($wydatki, fn($d) => $d['status'] !== 'zaakceptowany'));
$miesiace = [];
foreach ($wplywy as $d) { $m = substr($d['data_dok'], 0, 7); $miesiace[$m]['w'] = ($miesiace[$m]['w'] ?? 0) + $d['_kw']; }
foreach ($wydatki as $d) { $m = substr($d['data_dok'], 0, 7); $miesiace[$m]['x'] = ($miesiace[$m]['x'] ?? 0) + $d['_kw']; }
ksort($miesiace);

$fmt = fn(float $v) => number_format($v, 2, ',', ' ');
$dpl = fn(?string $d) => $d ? date('d.m.Y', strtotime(substr($d, 0, 10))) : '';
$stan = fn(array $d) => $d['status'] === 'zaakceptowany' ? 'zaakceptowany' : mb_strtolower(EDOK_STATUSES[$d['status']]['label'] ?? $d['status']);
$platnosc = function (array $d) use ($dpl): string {
    if (!empty($d['zaplacono_przed'])) return 'zapłacono przed akceptacją';
    $s = (string)($d['status_platnosci'] ?: 'nowy');
    if ($s === 'oplacony') return 'opłacono' . ($d['data_zaplaty'] ? ' ' . $dpl($d['data_zaplaty']) : '');
    return mb_strtolower(EDOK_STATUS_PLATNOSCI[$s]['label'] ?? $s);
};
$opis = fn(array $d) => trim((string)($d['title'] ?: $d['description']));
$umowaLabel = $umowa ? ($umowa['numer'] . ($umowa['strona'] ? ' · ' . $umowa['strona'] : '') . ' (' . $umowa['contract_type_label'] . ')') : '';
$projLabel = $projekty ? implode(', ', $projekty) : 'tylko dokumenty powiązane z umową';
$okresLabel = $od || $do ? ($od ? date_pl($od) : 'początek') . ' – ' . ($do ? date_pl($do) : 'dziś') : 'cały okres';
$fname = 'Rozliczenie_umowy_' . preg_replace('/[^A-Za-z0-9]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT', (string)($umowa['numer'] ?? 'umowa')) ?: 'umowa');

/** Tabele (te same na ekranie, w wydruku i w PDF). */
$summaryHtml = function () use ($sW, $sX, $saldo, $oplacone, $wObiegu, $wplywy, $wydatki, $fmt): string {
    $proc = $sW > 0 ? number_format($sX / $sW * 100, 1, ',', '') . '%' : '—';
    return '<table class="ru-table ru-sum"><tbody>'
        . '<tr><th scope="row">Wpływy z umowy (' . count($wplywy) . ' dok.)</th><td class="num">' . $fmt($sW) . '</td></tr>'
        . '<tr><th scope="row">Wydatki na projekcie (' . count($wydatki) . ' dok.)</th><td class="num">' . $fmt($sX) . '</td></tr>'
        . '<tr><th scope="row">w tym opłacone</th><td class="num">' . $fmt($oplacone) . '</td></tr>'
        . '<tr><th scope="row">w tym jeszcze w obiegu akceptacji</th><td class="num">' . $fmt($wObiegu) . '</td></tr>'
        . '<tr class="tot"><th scope="row">' . ($saldo >= 0 ? 'Pozostało do wydania' : 'Wydatki ponad wpływy') . '</th><td class="num">' . $fmt(abs($saldo)) . '</td></tr>'
        . '<tr><th scope="row">Wykorzystanie wpływów</th><td class="num">' . $proc . '</td></tr>'
        . '</tbody></table>';
};
$monthsHtml = function () use ($miesiace, $fmt): string {
    if (!$miesiace) return '';
    $h = '<table class="ru-table"><thead><tr><th>Miesiąc</th><th class="num">Wpływy</th><th class="num">Wydatki</th><th class="num">Saldo narastająco</th></tr></thead><tbody>';
    $nar = 0.0;
    foreach ($miesiace as $m => $v) {
        $nar += ($v['w'] ?? 0) - ($v['x'] ?? 0);
        $h .= '<tr><td>' . h($m) . '</td><td class="num">' . $fmt($v['w'] ?? 0) . '</td><td class="num">' . $fmt($v['x'] ?? 0) . '</td><td class="num">' . $fmt($nar) . '</td></tr>';
    }
    return $h . '</tbody></table>';
};
$wplywyHtml = function () use ($wplywy, $sW, $fmt, $dpl, $stan, $opis): string {
    if (!$wplywy) return '<p>Brak wpływów.</p>';
    $h = '<table class="ru-table"><thead><tr><th class="lp">Lp.</th><th>Data</th><th>Nr EdEK</th><th>Źródło / kontrahent</th><th>Nr dokumentu</th><th>Opis</th><th>Powiązanie</th><th>Stan</th><th class="num">Kwota</th></tr></thead><tbody>';
    foreach ($wplywy as $i => $d) {
        $h .= '<tr><td class="lp">' . ($i + 1) . '</td><td class="nw">' . h($dpl($d['data_dok'])) . '</td><td class="nw"><a href="' . h(APP_URL . '/edok/view.php?id=' . (int)$d['id']) . '">' . h($d['number']) . '</a></td>'
            . '<td>' . h((string)($d['zrodlo_przychodu'] ?: $d['kontrahent_nazwa'])) . '</td><td>' . h((string)$d['nr_faktury']) . '</td><td>' . h($opis($d)) . '</td><td>' . h($d['_powod']) . '</td><td>' . h($stan($d)) . '</td>'
            . '<td class="num"><strong>' . $fmt($d['_kw']) . '</strong></td></tr>';
    }
    return $h . '</tbody><tfoot><tr class="tot"><td colspan="8">Razem wpływy</td><td class="num">' . $fmt($sW) . '</td></tr></tfoot></table>';
};
$wydatkiHtml = function () use ($wydatki, $sX, $fmt, $dpl, $stan, $platnosc, $opis): string {
    if (!$wydatki) return '<p>Brak wydatków.</p>';
    $n = $v = 0.0;
    $h = '<table class="ru-table"><thead><tr><th class="lp">Lp.</th><th>Data</th><th>Nr EdEK</th><th>Kontrahent</th><th>Nr faktury</th><th>Opis</th><th>Powiązanie</th><th>Stan</th><th>Zapłata</th><th class="num">Netto</th><th class="num">VAT</th><th class="num">Brutto</th></tr></thead><tbody>';
    foreach ($wydatki as $i => $d) {
        $n += $d['_netto']; $v += $d['_vat'];
        $h .= '<tr><td class="lp">' . ($i + 1) . '</td><td class="nw">' . h($dpl($d['data_dok'])) . '</td><td class="nw"><a href="' . h(APP_URL . '/edok/view.php?id=' . (int)$d['id']) . '">' . h($d['number']) . '</a></td>'
            . '<td>' . h((string)$d['kontrahent_nazwa']) . ($d['kontrahent_nip'] ? '<br><small>NIP ' . h($d['kontrahent_nip']) . '</small>' : '') . '</td><td>' . h((string)$d['nr_faktury']) . '</td>'
            . '<td>' . h($opis($d)) . ($d['_czesc'] ? '<br><small>część kosztu dokumentu (z ' . $fmt(_edok_kwota_float((string)$d['kwota_brutto'])) . ')</small>' : '') . '</td>'
            . '<td>' . h($d['_powod']) . '</td><td>' . h($stan($d)) . '</td><td class="nw">' . h($platnosc($d)) . '</td>'
            . '<td class="num">' . $fmt($d['_netto']) . '</td><td class="num">' . $fmt($d['_vat']) . '</td><td class="num"><strong>' . $fmt($d['_kw']) . '</strong></td></tr>';
    }
    return $h . '</tbody><tfoot><tr class="tot"><td colspan="9">Razem wydatki</td><td class="num">' . $fmt($n) . '</td><td class="num">' . $fmt($v) . '</td><td class="num">' . $fmt($sX) . '</td></tr></tfoot></table>';
};
$org = defined('ORG_NAME') ? ORG_NAME : '';
$headHtml = '<h1>' . h($org ? $org . ': ' : '') . 'Rozliczenie umowy: wpływy i wydatki</h1>'
    . '<div class="ru-meta">Umowa: <strong>' . h($umowaLabel) . '</strong> · projekty: ' . h($projLabel) . ' · okres: ' . h($okresLabel)
    . ' · ' . ($zakres === 'zaakceptowane' ? 'tylko dokumenty zaakceptowane' : 'wszystkie dokumenty poza odrzuconymi i wycofanymi')
    . ' · wygenerowano ' . date('d.m.Y H:i') . ' przez ' . h(current_user()['name'] ?? '') . '</div>';

// ── PDF ─────────────────────────────────────────────────────────────────────
if ($umowa && ($_GET['export'] ?? '') === 'pdf') {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $tmp_dir = rtrim(UPLOAD_DIR, '/') . '/mpdf_tmp';
    if (!is_dir($tmp_dir)) @mkdir($tmp_dir, 0755, true);
    $mpdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4-L', 'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 10, 'margin_bottom' => 12,
                             'default_font' => 'dejavusans', 'tempDir' => $tmp_dir]);
    $mpdf->SetTitle('Rozliczenie umowy ' . $umowa['numer']);
    $mpdf->SetFooter('Rozliczenie umowy ' . $umowa['numer'] . '||strona {PAGENO} z {nbpg}');
    $css = '<style>body{font-family:dejavusans;font-size:8.5pt;color:#000} h1{font-size:13pt;margin:0 0 2pt} h2{font-size:10pt;margin:10pt 0 4pt}
      .ru-meta{font-size:8pt;color:#333;margin-bottom:8pt} table{width:100%;border-collapse:collapse} th,td{border:0.5pt solid #888;padding:2.5pt 4pt;vertical-align:top}
      thead th{background:#e8e8e8;font-size:7.5pt;text-align:left} .num{text-align:right;white-space:nowrap} .nw{white-space:nowrap} .lp{text-align:right;width:18pt}
      .ru-sum{width:60%} .ru-sum th{text-align:left;font-weight:normal;background:#fff} tr.tot td,tr.tot th{background:#d9d9d9;font-weight:bold}
      a{color:#000;text-decoration:none} small{font-size:7pt;color:#444}</style>';
    $mpdf->WriteHTML($css . $headHtml . '<h2>Podsumowanie</h2>' . $summaryHtml() . ($miesiace ? '<h2>Według miesięcy</h2>' . $monthsHtml() : '')
        . '<h2>Wpływy</h2>' . $wplywyHtml() . '<h2>Wydatki</h2>' . $wydatkiHtml());
    $mpdf->Output($fname . '.pdf', \Mpdf\Output\Destination::INLINE);
    exit;
}

// ── XLSX ────────────────────────────────────────────────────────────────────
if ($umowa && ($_GET['export'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/../includes/xlsx.php';
    $x = new XlsxWriter();
    $x->addSheet('Podsumowanie');
    $x->writeRow(['Rozliczenie umowy: wpływy i wydatki'], ['header']);
    $x->writeRow(['Umowa', $umowaLabel]);
    $x->writeRow(['Projekty', $projLabel]);
    $x->writeRow(['Okres', $okresLabel]);
    $x->writeRow(['Dokumenty', $zakres === 'zaakceptowane' ? 'tylko zaakceptowane' : 'wszystkie poza odrzuconymi i wycofanymi']);
    $x->writeRow([]);
    $x->writeRow(['Wpływy z umowy', (float)$sW]);
    $x->writeRow(['Wydatki na projekcie', (float)$sX]);
    $x->writeRow(['w tym opłacone', (float)$oplacone]);
    $x->writeRow(['w tym w obiegu akceptacji', (float)$wObiegu]);
    $x->writeRow([$saldo >= 0 ? 'Pozostało do wydania' : 'Wydatki ponad wpływy', (float)abs($saldo)], ['header']);
    $x->writeRow([]);
    $x->writeRow(['Miesiąc', 'Wpływy', 'Wydatki', 'Saldo narastająco'], ['header']);
    $nar = 0.0;
    foreach ($miesiace as $m => $v) { $nar += ($v['w'] ?? 0) - ($v['x'] ?? 0); $x->writeRow([$m, (float)($v['w'] ?? 0), (float)($v['x'] ?? 0), (float)$nar]); }
    $x->addSheet('Wpływy');
    $x->writeRow(['Lp.', 'Data', 'Nr EdEK', 'Źródło / kontrahent', 'Nr dokumentu', 'Opis', 'Powiązanie', 'Stan', 'Kwota'], ['header']);
    foreach ($wplywy as $i => $d) $x->writeRow([$i + 1, $dpl($d['data_dok']), $d['number'], (string)($d['zrodlo_przychodu'] ?: $d['kontrahent_nazwa']), (string)$d['nr_faktury'], $opis($d), $d['_powod'], $stan($d), (float)$d['_kw']]);
    $x->writeRow(['Razem', '', '', '', '', '', '', '', (float)$sW], ['header']);
    $x->addSheet('Wydatki');
    $x->writeRow(['Lp.', 'Data', 'Nr EdEK', 'Kontrahent', 'NIP', 'Nr faktury', 'Opis', 'Powiązanie', 'Stan', 'Zapłata', 'Netto', 'VAT', 'Brutto', 'Brutto całego dokumentu'], ['header']);
    foreach ($wydatki as $i => $d) $x->writeRow([$i + 1, $dpl($d['data_dok']), $d['number'], (string)$d['kontrahent_nazwa'], (string)$d['kontrahent_nip'], (string)$d['nr_faktury'], $opis($d),
        $d['_powod'], $stan($d), $platnosc($d), (float)$d['_netto'], (float)$d['_vat'], (float)$d['_kw'], _edok_kwota_float((string)$d['kwota_brutto'])]);
    $x->writeRow(['Razem', '', '', '', '', '', '', '', '', '', (float)$sum($wydatki, '_netto'), (float)$sum($wydatki, '_vat'), (float)$sX, ''], ['header']);
    $x->output($fname . '.xlsx');
    exit;
}

// ── Ekran + wydruk ──────────────────────────────────────────────────────────
$base = ['umowa' => $umowa ? $ctype . ':' . $cid : '', 'zakres' => $zakres, 'od' => $od, 'do' => $do, 'p' => $umowa ? 1 : '', 'projekty' => array_values($projekty)];
$q = fn(array $o) => APP_URL . '/edok/rozliczenie_umowy.php?' . http_build_query(array_filter(array_merge($base, $o), fn($v) => $v !== '' && $v !== []));
$wszystkieProj = edokPrzProjekty();

$PAGE_TITLE = 'Rozliczenie umowy — EdEK';
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.ru-table { width: 100%; border-collapse: collapse; font-size: .85rem; margin-bottom: 1.25rem; }
.ru-table th, .ru-table td { border: 1px solid #c8c8c8; padding: .3rem .45rem; vertical-align: top; }
.ru-table thead th { background: #f1f3f5; font-size: .75rem; text-transform: uppercase; letter-spacing: .02em; }
.ru-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
.ru-table .nw { white-space: nowrap; } .ru-table .lp { text-align: right; width: 2.5rem; color: #555; }
.ru-table tr.tot td, .ru-table tr.tot th { background: #e2e2e2; font-weight: 700; }
.ru-sum { max-width: 560px; } .ru-sum th { font-weight: 400; background: #fff; }
.ru-table small { color: #555; }
.ru-meta { color: #444; font-size: .85rem; margin-bottom: .75rem; }
.ru-print h1 { font-size: 1.25rem; margin: 0 0 .15rem; } .ru-print h2 { font-size: 1rem; margin: 1rem 0 .4rem; }
.ru-saldo { display: inline-block; padding: .5rem .9rem; border-left: 6px solid var(--c); background: #f8f9fa; margin-bottom: 1rem; font-size: 1rem; }
@media print {
  @page { size: A4 landscape; margin: 10mm 8mm; }
  body * { visibility: hidden; }
  .ru-print, .ru-print * { visibility: visible; }
  .ru-print { position: absolute; left: 0; top: 0; width: 100%; }
  .ru-table { font-size: 8.5pt; } .ru-table a { color: #000; text-decoration: none; }
  .ru-table tr { page-break-inside: avoid; } .ru-table thead { display: table-header-group; }
  .ru-saldo { display: none; }
}
</style>
<div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2 d-print-none">
  <div class="d-flex align-items-center gap-2">
    <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary" aria-label="Wróć do listy EdEK"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>
    <h1 class="h4 mb-0"><i class="bi bi-clipboard-data" aria-hidden="true"></i> Rozliczenie umowy: wpływy i wydatki</h1>
  </div>
  <?php if ($umowa): ?>
  <div class="d-flex gap-2">
    <button type="button" class="btn btn-sm btn-primary" onclick="window.print()"><i class="bi bi-printer" aria-hidden="true"></i> Drukuj</button>
    <a href="<?= h($q(['export' => 'pdf'])) ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> PDF</a>
    <a href="<?= h($q(['export' => 'xlsx'])) ?>" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Excel</a>
  </div>
  <?php endif; ?>
</div>

<?= flash_html() ?>

<form method="get" class="border bg-light p-2 mb-3 d-print-none" id="ruForm">
  <input type="hidden" name="p" value="<?= $umowa ? 1 : '' ?>">
  <input type="hidden" name="type" id="ru_type"><input type="hidden" name="id" id="ru_id">
  <div class="row g-2 align-items-end">
    <div class="col-md-5">
      <label class="form-label small fw-semibold mb-1" for="ru_umowa">Umowa z wpływem</label>
      <select class="form-select form-select-sm" id="ru_umowa" name="umowa" onchange="document.querySelector('#ruForm [name=p]').value='';this.form.submit()">
        <option value="">wybierz umowę</option>
        <?php foreach ($umowy as $k => $l): ?><option value="<?= h($k) ?>" <?= $umowa && $k === $ctype . ':' . $cid ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
        <?php if ($umowa && !isset($umowy[$ctype . ':' . $cid])): ?><option value="<?= h($ctype . ':' . $cid) ?>" selected><?= h($umowaLabel) ?></option><?php endif; ?>
      </select>
      <button type="button" class="btn btn-link btn-sm p-0 mt-1" id="ru_pick">inna umowa z Rejestru Umów</button>
    </div>
    <div class="col-auto"><label class="form-label small fw-semibold mb-1" for="ru_od">Od</label><input type="date" class="form-control form-control-sm" id="ru_od" name="od" value="<?= h($od) ?>"></div>
    <div class="col-auto"><label class="form-label small fw-semibold mb-1" for="ru_do">Do</label><input type="date" class="form-control form-control-sm" id="ru_do" name="do" value="<?= h($do) ?>"></div>
    <div class="col-auto">
      <label class="form-label small fw-semibold mb-1" for="ru_zakres">Dokumenty</label>
      <select class="form-select form-select-sm" id="ru_zakres" name="zakres">
        <option value="wszystkie" <?= $zakres === 'wszystkie' ? 'selected' : '' ?>>Wszystkie (też w obiegu)</option>
        <option value="zaakceptowane" <?= $zakres === 'zaakceptowane' ? 'selected' : '' ?>>Tylko zaakceptowane</option>
      </select>
    </div>
    <div class="col-auto"><button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-search" aria-hidden="true"></i> Pokaż</button></div>
  </div>
  <?php if ($umowa): $lista = $sugerowane + $projekty; ?>
  <fieldset class="mt-2">
    <legend class="form-label small fw-semibold mb-1">Projekty, których wydatki porównać</legend>
    <div class="d-flex flex-wrap gap-3 align-items-center">
      <?php foreach ($lista as $k => $p): ?>
      <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="projekty[]" value="<?= h($p) ?>" id="ru_p_<?= md5($k) ?>" <?= isset($projekty[$k]) ? 'checked' : '' ?>><label class="form-check-label" for="ru_p_<?= md5($k) ?>"><?= h($p) ?><?= isset($sugerowane[$k]) ? '' : ' <span class="text-muted small">(dodany)</span>' ?></label></div>
      <?php endforeach; ?>
      <div class="d-flex align-items-center gap-1">
        <label class="small" for="ru_inny">Dodaj projekt:</label>
        <input type="text" class="form-control form-control-sm" style="width:16rem" id="ru_inny" name="projekt_inny" list="ru_projekty" autocomplete="off">
        <datalist id="ru_projekty"><?php foreach ($wszystkieProj as $pp): ?><option value="<?= h($pp) ?>"><?php endforeach; ?></datalist>
      </div>
    </div>
    <?php if (!$lista): ?><p class="small text-muted mb-0 mt-1">Dokumenty tej umowy nie mają projektu w dekretacji. Porównuję wydatki powiązane z umową („w ramach umowy”). Projekt możesz dodać powyżej.</p><?php endif; ?>
  </fieldset>
  <?php endif; ?>
</form>

<?php if (!$umowa): ?>
<div class="text-muted py-4">
  <p class="mb-1">Wybierz umowę, z której był wpływ, na przykład dotację na projekt.</p>
  <p class="small mb-0">Wpływ wiążesz z umową na karcie przychodu („Wpływ na podstawie umowy”). Wydatki trafiają do rozliczenia, gdy mają projekt tej umowy w dekretacji albo są „w ramach umowy” (akcja „Zmień parametry” na liście EdEK).</p>
</div>
<?php else: ?>
<div class="ru-saldo d-print-none" style="--c:<?= $saldo >= 0 ? '#007a00' : '#a20025' ?>">
  <?= $saldo >= 0 ? 'Pozostało do wydania' : 'Wydatki przekraczają wpływy o' ?> <strong class="font-monospace"><?= $fmt(abs($saldo)) ?> zł</strong>
  <?php if ($sW > 0): ?> · wykorzystano <?= number_format($sX / $sW * 100, 1, ',', '') ?>% wpływów<?php endif; ?>
</div>
<div class="ru-print">
  <?= $headHtml ?>
  <h2>Podsumowanie</h2>
  <?= $summaryHtml() ?>
  <?php if ($miesiace): ?><h2>Według miesięcy</h2><?= $monthsHtml() ?><?php endif; ?>
  <h2>Wpływy</h2>
  <?= $wplywyHtml() ?>
  <h2>Wydatki</h2>
  <?= $wydatkiHtml() ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/_umowa_modal.php'; ?>
<script>
(function () {
  var b = document.getElementById('ru_pick');
  if (!b) return;
  window.edokUmowaPicked = function (p) {
    if (p !== 'ru') return;
    var f = document.getElementById('ruForm');
    f.querySelector('[name=umowa]').value = '';
    f.querySelector('[name=p]').value = '';
    f.submit();
  };
  b.addEventListener('click', function () { if (typeof window.edokUmowaOpen === 'function') window.edokUmowaOpen('ru'); });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
