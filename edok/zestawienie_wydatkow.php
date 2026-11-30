<?php
/**
 * edok/zestawienie_wydatkow.php — wydruk „Zestawienie przychodów i wydatków” wg działania (EODoK), z bilansem działań;
 * ?rodzaj=wydatki|przychody zawęża do jednej strony.
 * Wydatki z okresu pogrupowane wg działania (rodzaj działalności + projekt), lista dokumentów
 * z sumami częściowymi i sumą końcową. Ekran z wydrukiem (window.print), PDF (mPDF) i XLSX.
 * Data dokumentu jak w liście i kreatorze miesiąca: wpływ, potem wystawienie, potem dodanie.
 */
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/edok.php';

edok_require_access();
edok_migrate();

$valid = fn(string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
if (preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ym'] ?? ''))) {
    $data_od = $_GET['ym'] . '-01';
    $data_do = date('Y-m-t', strtotime($data_od));
} else {
    $data_od = $valid(trim((string)($_GET['data_od'] ?? ''))) ?: date('Y-m-01');
    $data_do = $valid(trim((string)($_GET['data_do'] ?? ''))) ?: date('Y-m-t', strtotime($data_od));
}
if ($data_do < $data_od) [$data_od, $data_do] = [$data_do, $data_od];
$zakres    = ($_GET['zakres'] ?? 'zaakceptowane') === 'wszystkie' ? 'wszystkie' : 'zaakceptowane';
$dzialanie = trim((string)($_GET['dzialanie'] ?? ''));
// Co pokazać: wydatki i przychody z saldem działania (domyślnie), same wydatki albo same przychody.
$rodzaj    = in_array($_GET['rodzaj'] ?? '', ['wydatki', 'przychody'], true) ? $_GET['rodzaj'] : 'oba';
$pokazW    = $rodzaj !== 'przychody';
$pokazP    = $rodzaj !== 'wydatki';

const ZW_BEZ = 'Bez działania (do dekretacji)';

/** Etykieta działania dokumentu: rodzaj działalności i projekt. */
function zw_dzialanie(array $d): string {
    require_once dirname(__DIR__) . '/modules/edok_przeniesienia/logic/edokPrzeniesienia.php';
    $l = edokPrzLabel((string)($d['rodzaj_dzialalnosci'] ?? ''), (string)($d['projekt'] ?? ''));
    return $l === 'Bez działania (do dekretacji)' ? ZW_BEZ : $l;
}

$dataExpr = "substr(COALESCE(NULLIF(data_wplywu,''), NULLIF(data_wystawienia,''), created_at), 1, 10)";
require_once dirname(__DIR__) . '/modules/edok_podzial/logic/edokPodzial.php'; edokPodzialMigrate();
$where = ["COALESCE(kierunek,'wydatek') <> 'przychod'", "COALESCE(rozrachunek,0) <> 1", "{$dataExpr} BETWEEN ? AND ?",
          $zakres === 'zaakceptowane' ? "status = 'zaakceptowany'" : "status NOT IN ('odrzucony','wycofany')"];
$rows = db_all("SELECT id, number, typ_dokumentu, title, description, kontrahent_nazwa, kontrahent_nip, nr_faktury,
                       data_wystawienia, data_wplywu, created_at, kwota_netto, kwota_vat, kwota_brutto, waluta,
                       rodzaj_dzialalnosci, projekt, mpk, umowa_numer, status, status_platnosci, data_zaplaty,
                       {$dataExpr} AS data_dok
                  FROM edok_documents WHERE " . implode(' AND ', $where) . " ORDER BY data_dok, id", [$data_od, $data_do]);

// Przeniesienia kosztu (modules/edok_przeniesienia): dokument z przeniesieniami dzieli się na części — każda
// w swoim działaniu, z kwotą brutto z przeniesień, a netto i VAT proporcjonalnie.
require_once dirname(__DIR__) . '/modules/edok_przeniesienia/logic/edokPrzeniesienia.php';
$zw_alok = edokPrzAlokacjaMany(array_column(db_all("SELECT * FROM edok_documents WHERE id IN (" . (implode(',', array_map(fn($r) => (int)$r['id'], $rows)) ?: '0') . ")"), null, 'id'));
$parts = [];
foreach ($rows as $d) {
    $d['_netto']  = _edok_kwota_float((string)$d['kwota_netto']);
    $d['_vat']    = _edok_kwota_float((string)$d['kwota_vat']);
    $d['_brutto'] = _edok_kwota_float((string)$d['kwota_brutto']);
    if ($d['_netto'] == 0.0 && $d['_vat'] == 0.0) $d['_netto'] = $d['_brutto'];   // dokument bez VAT
    $al = $zw_alok[(int)$d['id']] ?? [];
    if (!$al || $d['_brutto'] == 0.0 || (count($al) === 1 && array_key_first($al) === edokPrzKey((string)$d['rodzaj_dzialalnosci'], (string)$d['projekt']))) { $d['_grp'] = zw_dzialanie($d); $parts[] = $d; continue; }
    foreach ($zw_alok[(int)$d['id']] as $key => $kw) {
        [$rz, $pz] = edokPrzSplitKey($key);
        if ($rz === 'rozrachunek') continue;   // składowa rachunków — nie koszt
        $c = $d; $f = $kw / $d['_brutto'];
        $c['_grp'] = zw_dzialanie(['rodzaj_dzialalnosci' => $rz, 'projekt' => $pz]);
        $c['_netto'] = round($d['_netto'] * $f, 2); $c['_vat'] = round($kw - $c['_netto'], 2); $c['_brutto'] = $kw;
        if ($d['_vat'] == 0.0) { $c['_netto'] = $kw; $c['_vat'] = 0.0; }
        $c['_czesc'] = true;
        $parts[] = $c;
    }
}
$groups = [];
foreach ($parts as $d) $groups[$d['_grp']] ??= ['label' => $d['_grp'], 'docs' => [], 'netto' => 0.0, 'vat' => 0.0, 'brutto' => 0.0];
$all_labels = array_keys($groups);
uksort($groups, fn($a, $b) => [$a === ZW_BEZ, mb_strtolower($a)] <=> [$b === ZW_BEZ, mb_strtolower($b)]);
foreach ($parts as $d) {
    $g = $d['_grp'];
    if ($dzialanie !== '' && $g !== $dzialanie) continue;
    $groups[$g]['docs'][] = $d;
    foreach (['netto', 'vat', 'brutto'] as $k) $groups[$g][$k] += $d['_' . $k];
}
$groups = array_filter($groups, fn($g) => $g['docs']);
$total = ['netto' => 0.0, 'vat' => 0.0, 'brutto' => 0.0, 'n' => 0];
$zw_ids = [];
foreach ($groups as $g) { foreach (['netto', 'vat', 'brutto'] as $k) $total[$k] += $g[$k]; foreach ($g['docs'] as $d) $zw_ids[(int)$d['id']] = 1; }
$total['n'] = count($zw_ids);   // dokument podzielony przeniesieniem liczy się raz

// Przychody okresu wg działania (bez przeniesień — przenosi się tylko koszty).
$groupsP = []; $totalP = ['netto' => 0.0, 'vat' => 0.0, 'brutto' => 0.0, 'n' => 0];
if ($pokazP) {
    $whereP = ["COALESCE(kierunek,'wydatek') = 'przychod'", "{$dataExpr} BETWEEN ? AND ?",
               $zakres === 'zaakceptowane' ? "status = 'zaakceptowany'" : "status NOT IN ('odrzucony','wycofany')"];
    $rowsP = db_all("SELECT id, number, typ_dokumentu, title, description, kontrahent_nazwa, kontrahent_nip, nr_faktury, zrodlo_przychodu,
                            data_wystawienia, data_wplywu, created_at, kwota_netto, kwota_vat, kwota_brutto, waluta,
                            rodzaj_dzialalnosci, projekt, mpk, umowa_numer, status, status_platnosci, data_zaplaty, {$dataExpr} AS data_dok
                       FROM edok_documents WHERE " . implode(' AND ', $whereP) . " ORDER BY data_dok, id", [$data_od, $data_do]);
    $alokP = edokPrzAlokacjaMany(array_column($rowsP, null, 'id'));   // podział dekretacji po kwocie
    $idsP = [];
    foreach ($rowsP as $d0) {
        $d0['_netto'] = _edok_kwota_float((string)$d0['kwota_netto']); $d0['_vat'] = _edok_kwota_float((string)$d0['kwota_vat']); $d0['_brutto'] = _edok_kwota_float((string)$d0['kwota_brutto']);
        if ($d0['_netto'] == 0.0 && $d0['_vat'] == 0.0) $d0['_netto'] = $d0['_brutto'];
        if ((string)$d0['kontrahent_nazwa'] === '' && (string)$d0['zrodlo_przychodu'] !== '') $d0['kontrahent_nazwa'] = $d0['zrodlo_przychodu'];
        $czesci = [];
        $al = $alokP[(int)$d0['id']] ?? [];
        if (count($al) > 1 && $d0['_brutto'] != 0.0) {
            foreach ($al as $key => $kw) { [$rz, $pz] = edokPrzSplitKey($key); if ($rz === 'rozrachunek') continue; $c = $d0; $f = $kw / $d0['_brutto'];
                $c['_grp'] = zw_dzialanie(['rodzaj_dzialalnosci' => $rz, 'projekt' => $pz]); $c['_brutto'] = $kw; $c['_netto'] = round($d0['_netto'] * $f, 2); $c['_vat'] = round($kw - $c['_netto'], 2); $c['_czesc'] = true; $czesci[] = $c; }
        } else { $d0['_grp'] = zw_dzialanie($d0); $czesci[] = $d0; }
        foreach ($czesci as $d) {
            $g = $d['_grp'];
            if (!in_array($g, $all_labels, true)) $all_labels[] = $g;
            if ($dzialanie !== '' && $g !== $dzialanie) continue;
            $groupsP[$g] ??= ['label' => $g, 'docs' => [], 'netto' => 0.0, 'vat' => 0.0, 'brutto' => 0.0];
            $groupsP[$g]['docs'][] = $d;
            foreach (['netto', 'vat', 'brutto'] as $k) { $groupsP[$g][$k] += $d['_' . $k]; $totalP[$k] += $d['_' . $k]; }
            $idsP[(int)$d['id']] = 1;
        }
    }
    $totalP['n'] = count($idsP);
    uksort($groupsP, fn($a, $b) => [$a === ZW_BEZ, mb_strtolower($a)] <=> [$b === ZW_BEZ, mb_strtolower($b)]);
}
if (!$pokazW) { $groups = []; $total = ['netto' => 0.0, 'vat' => 0.0, 'brutto' => 0.0, 'n' => 0]; }
sort($all_labels);

$fmt = fn(float $v) => number_format($v, 2, ',', ' ');
$dpl = fn(?string $d) => $d ? date('d.m.Y', strtotime(substr($d, 0, 10))) : '';
$okres_label = date_pl($data_od) . ' – ' . date_pl($data_do);
$zakres_label = $zakres === 'zaakceptowane' ? 'dokumenty zaakceptowane' : 'wszystkie dokumenty poza odrzuconymi i wycofanymi';
$platnosc = function (array $d) use ($dpl): string {
    $s = (string)($d['status_platnosci'] ?: 'nowy');
    if ($s === 'oplacony') return 'opłacono' . ($d['data_zaplaty'] ? ' ' . $dpl($d['data_zaplaty']) : '');
    return mb_strtolower(EDOK_STATUS_PLATNOSCI[$s]['label'] ?? $s);
};
$opis = fn(array $d) => trim((string)($d['title'] ?: $d['description'])) . ($d['umowa_numer'] ? ' (umowa ' . $d['umowa_numer'] . ')' : '') . (!empty($d['_czesc']) ? ' [część kwoty dokumentu]' : '');
$fname = 'Zestawienie_' . $rodzaj . '_' . $data_od . '_' . $data_do;

/** Tabela zestawienia (ta sama na ekranie, w wydruku i w PDF). */
$tableHtml = function (array $groups, array $total, bool $przych = false) use ($fmt, $dpl, $platnosc, $opis): string {
    $h = '<table class="zw-table"><thead><tr><th class="lp">Lp.</th><th>Data</th><th>Nr EdEK</th><th>Kontrahent</th><th>Nr faktury</th><th>Opis</th>'
       . '<th class="num">Netto</th><th class="num">VAT</th><th class="num">Brutto</th><th>' . ($przych ? 'Stan' : 'Zapłata') . '</th></tr></thead>';
    $lp = 0;
    foreach ($groups as $g) {
        $h .= '<tbody><tr class="grp"><th colspan="10" scope="colgroup">' . h($g['label']) . ' <span class="cnt">(' . count($g['docs']) . ')</span></th></tr>';
        foreach ($g['docs'] as $d) {
            $h .= '<tr><td class="lp">' . (++$lp) . '</td><td class="nw">' . h($dpl($d['data_dok'])) . '</td>'
                . '<td class="nw"><a href="' . h(APP_URL . '/edok/view.php?id=' . (int)$d['id']) . '">' . h($d['number']) . '</a></td>'
                . '<td>' . h((string)$d['kontrahent_nazwa']) . ($d['kontrahent_nip'] ? '<br><small>NIP ' . h($d['kontrahent_nip']) . '</small>' : '') . '</td>'
                . '<td>' . h((string)$d['nr_faktury']) . '</td><td>' . h($opis($d)) . '</td>'
                . '<td class="num">' . $fmt($d['_netto']) . '</td><td class="num">' . $fmt($d['_vat']) . '</td><td class="num"><strong>' . $fmt($d['_brutto']) . '</strong></td>'
                . '<td class="nw">' . h($przych ? (EDOK_STATUSES[$d['status']]['label'] ?? $d['status']) : $platnosc($d)) . '</td></tr>';
        }
        $h .= '<tr class="sub"><td colspan="6">Razem: ' . h($g['label']) . '</td><td class="num">' . $fmt($g['netto']) . '</td><td class="num">' . $fmt($g['vat']) . '</td><td class="num">' . $fmt($g['brutto']) . '</td><td></td></tr></tbody>';
    }
    $h .= '<tfoot><tr class="tot"><td colspan="6">' . ($przych ? 'RAZEM PRZYCHODY' : 'RAZEM WYDATKI') . ' (' . $total['n'] . ' dok.)</td><td class="num">' . $fmt($total['netto']) . '</td><td class="num">' . $fmt($total['vat']) . '</td><td class="num">' . $fmt($total['brutto']) . '</td><td></td></tr></tfoot></table>';
    return $h;
};
/** Podsumowanie wg działania (krótka tabela nad listą). */
$summaryHtml = function () use ($groups, $total, $fmt): string {
    $h = '<table class="zw-table zw-sum"><thead><tr><th>Działanie</th><th class="num">Dok.</th><th class="num">Netto</th><th class="num">VAT</th><th class="num">Brutto</th><th class="num">Udział</th></tr></thead><tbody>';
    foreach ($groups as $g) {
        $h .= '<tr><td>' . h($g['label']) . '</td><td class="num">' . count($g['docs']) . '</td><td class="num">' . $fmt($g['netto']) . '</td><td class="num">' . $fmt($g['vat']) . '</td><td class="num">' . $fmt($g['brutto']) . '</td>'
            . '<td class="num">' . ($total['brutto'] > 0 ? number_format($g['brutto'] / $total['brutto'] * 100, 1, ',', '') . '%' : '') . '</td></tr>';
    }
    return $h . '</tbody><tfoot><tr class="tot"><td>Razem</td><td class="num">' . $total['n'] . '</td><td class="num">' . $fmt($total['netto']) . '</td><td class="num">' . $fmt($total['vat']) . '</td><td class="num">' . $fmt($total['brutto']) . '</td><td class="num">100%</td></tr></tfoot></table>';
};
/** Bilans działań: przychody, wydatki i saldo każdego działania. */
$bilansHtml = function () use ($groups, $groupsP, $total, $totalP, $fmt): string {
    $labels = array_unique(array_merge(array_keys($groupsP), array_keys($groups)));
    usort($labels, fn($a, $b) => [$a === ZW_BEZ, mb_strtolower($a)] <=> [$b === ZW_BEZ, mb_strtolower($b)]);
    $h = '<table class="zw-table zw-sum"><thead><tr><th>Działanie</th><th class="num">Przychody</th><th class="num">Wydatki</th><th class="num">Saldo</th></tr></thead><tbody>';
    foreach ($labels as $l) {
        $p = $groupsP[$l]['brutto'] ?? 0.0; $w = $groups[$l]['brutto'] ?? 0.0; $sd = $p - $w;
        $h .= '<tr><td>' . h($l) . '</td><td class="num">' . $fmt($p) . '</td><td class="num">' . $fmt($w) . '</td><td class="num" style="color:' . ($sd < -0.004 ? '#a20025' : '#0f6b31') . '"><strong>' . ($sd > 0.004 ? '+' : '') . $fmt($sd) . '</strong></td></tr>';
    }
    $sd = $totalP['brutto'] - $total['brutto'];
    return $h . '</tbody><tfoot><tr class="tot"><td>Razem</td><td class="num">' . $fmt($totalP['brutto']) . '</td><td class="num">' . $fmt($total['brutto']) . '</td><td class="num">' . ($sd > 0.004 ? '+' : '') . $fmt($sd) . '</td></tr></tfoot></table>';
};
$tytul = match ($rodzaj) { 'wydatki' => 'Zestawienie wydatków wg działania', 'przychody' => 'Zestawienie przychodów wg działania', default => 'Zestawienie przychodów i wydatków wg działania' };
$bodyHtml = function () use ($rodzaj, $groups, $groupsP, $total, $totalP, $tableHtml, $summaryHtml, $bilansHtml): string {
    if (!$groups && !$groupsP) return '';
    $h = '';
    if ($rodzaj === 'oba') $h .= '<h2>Bilans działań (brutto)</h2>' . $bilansHtml();
    if ($rodzaj === 'wydatki' && $groups) $h .= '<h2>Podsumowanie</h2>' . $summaryHtml();
    if ($groupsP) $h .= '<h2>Przychody</h2>' . $tableHtml($groupsP, $totalP, true);
    if ($groups) $h .= '<h2>Wydatki</h2>' . $tableHtml($groups, $total);
    return $h;
};
$org = defined('ORG_NAME') ? ORG_NAME : '';
$headHtml = '<h1>' . h($org ? $org . ': ' : '') . h($tytul) . '</h1>'
    . '<div class="zw-meta">Okres: ' . h($okres_label) . ' · ' . h($zakres_label) . ($dzialanie !== '' ? ' · działanie: ' . h($dzialanie) : '')
    . ' · wygenerowano ' . date('d.m.Y H:i') . ' przez ' . h(current_user()['name'] ?? '') . '</div>';

// ── PDF ─────────────────────────────────────────────────────────────────────
if (($_GET['export'] ?? '') === 'pdf') {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $tmp_dir = rtrim(UPLOAD_DIR, '/') . '/mpdf_tmp';
    if (!is_dir($tmp_dir)) @mkdir($tmp_dir, 0755, true);
    $mpdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4-L', 'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 10, 'margin_bottom' => 12,
                             'default_font' => 'dejavusans', 'tempDir' => $tmp_dir]);
    $mpdf->SetTitle($tytul . ' ' . $okres_label);
    $mpdf->SetFooter($tytul . ' · ' . $okres_label . '||strona {PAGENO} z {nbpg}');
    $css = '<style>body{font-family:dejavusans;font-size:8.5pt;color:#000} h1{font-size:13pt;margin:0 0 2pt} h2{font-size:10pt;margin:10pt 0 4pt}
      .zw-meta{font-size:8pt;color:#333;margin-bottom:8pt} table{width:100%;border-collapse:collapse} th,td{border:0.5pt solid #888;padding:2.5pt 4pt;vertical-align:top}
      thead th{background:#e8e8e8;font-size:7.5pt;text-align:left} .num{text-align:right;white-space:nowrap} .nw{white-space:nowrap} .lp{text-align:right;width:18pt}
      tr.grp th{background:#dbe7ff;text-align:left;font-size:9pt} tr.sub td{background:#f3f3f3;font-weight:bold} tr.tot td{background:#d9d9d9;font-weight:bold;font-size:9pt}
      a{color:#000;text-decoration:none} small{font-size:7pt;color:#444} .cnt{font-weight:normal}</style>';
    $mpdf->WriteHTML($css . $headHtml . ($bodyHtml() ?: '<p>Brak dokumentów w tym okresie.</p>'));
    $mpdf->Output($fname . '.pdf', \Mpdf\Output\Destination::INLINE);
    exit;
}

// ── XLSX ────────────────────────────────────────────────────────────────────
if (($_GET['export'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/../includes/xlsx.php';
    $x = new XlsxWriter();
    if ($rodzaj === 'oba') {
        $x->addSheet('Bilans działań');
        $x->writeRow([$tytul, 'Okres: ' . $okres_label, $zakres_label]);
        $x->writeRow([]);
        $x->writeRow(['Działanie', 'Przychody', 'Wydatki', 'Saldo'], ['header']);
        $labels = array_unique(array_merge(array_keys($groupsP), array_keys($groups)));
        foreach ($labels as $l) { $pp = $groupsP[$l]['brutto'] ?? 0.0; $ww = $groups[$l]['brutto'] ?? 0.0; $x->writeRow([$l, (float)$pp, (float)$ww, (float)($pp - $ww)]); }
        $x->writeRow(['Razem', (float)$totalP['brutto'], (float)$total['brutto'], (float)($totalP['brutto'] - $total['brutto'])], ['header']);
    }
    if ($groupsP) {
        $x->addSheet('Przychody wg działania');
        $x->writeRow(['Działanie', 'Lp.', 'Data', 'Nr EdEK', 'Źródło / kontrahent', 'NIP', 'Nr dokumentu', 'Opis', 'Netto', 'VAT', 'Brutto', 'Stan'], ['header']);
        $lp = 0;
        foreach ($groupsP as $g) {
            foreach ($g['docs'] as $d) $x->writeRow([$g['label'], ++$lp, $dpl($d['data_dok']), $d['number'], (string)$d['kontrahent_nazwa'], (string)$d['kontrahent_nip'], (string)$d['nr_faktury'], $opis($d),
                (float)$d['_netto'], (float)$d['_vat'], (float)$d['_brutto'], EDOK_STATUSES[$d['status']]['label'] ?? $d['status']]);
            $x->writeRow(['Razem: ' . $g['label'], '', '', '', '', '', '', '', (float)$g['netto'], (float)$g['vat'], (float)$g['brutto'], ''], ['header']);
        }
        $x->writeRow(['RAZEM PRZYCHODY', $totalP['n'], '', '', '', '', '', '', (float)$totalP['netto'], (float)$totalP['vat'], (float)$totalP['brutto'], ''], ['header']);
    }
    if ($pokazW) {
    $x->addSheet('Wydatki wg działania');
    $x->writeRow([$tytul, 'Okres: ' . $okres_label, $zakres_label]);
    $x->writeRow([]);
    $x->writeRow(['Działanie', 'Lp.', 'Data', 'Nr EdEK', 'Kontrahent', 'NIP', 'Nr faktury', 'Opis', 'Netto', 'VAT', 'Brutto', 'Zapłata'], ['header']);
    $lp = 0;
    foreach ($groups as $g) {
        foreach ($g['docs'] as $d) {
            $x->writeRow([$g['label'], ++$lp, $dpl($d['data_dok']), $d['number'], (string)$d['kontrahent_nazwa'], (string)$d['kontrahent_nip'], (string)$d['nr_faktury'], $opis($d),
                          (float)$d['_netto'], (float)$d['_vat'], (float)$d['_brutto'], $platnosc($d)]);
        }
        $x->writeRow(['Razem: ' . $g['label'], '', '', '', '', '', '', '', (float)$g['netto'], (float)$g['vat'], (float)$g['brutto'], ''], ['header']);
    }
    $x->writeRow(['RAZEM WYDATKI', $total['n'], '', '', '', '', '', '', (float)$total['netto'], (float)$total['vat'], (float)$total['brutto'], ''], ['header']);
    }
    $x->output($fname . '.xlsx');
    exit;
}

// ── Ekran + wydruk ──────────────────────────────────────────────────────────
$q = fn(array $over) => APP_URL . '/edok/zestawienie_wydatkow.php?' . http_build_query(array_merge(['data_od' => $data_od, 'data_do' => $data_do, 'zakres' => $zakres, 'dzialanie' => $dzialanie, 'rodzaj' => $rodzaj], $over));
$ym = substr($data_od, 0, 7);
$prev = date('Y-m', strtotime($ym . '-01 -1 month'));
$next = date('Y-m', strtotime($ym . '-01 +1 month'));
$monthQ = fn(string $m) => APP_URL . '/edok/zestawienie_wydatkow.php?' . http_build_query(['ym' => $m, 'zakres' => $zakres, 'dzialanie' => $dzialanie, 'rodzaj' => $rodzaj]);

$PAGE_TITLE = $tytul . ' — EdEK';
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.zw-table { width: 100%; border-collapse: collapse; font-size: .85rem; margin-bottom: 1.25rem; }
.zw-table th, .zw-table td { border: 1px solid #c8c8c8; padding: .3rem .45rem; vertical-align: top; }
.zw-table thead th { background: #f1f3f5; font-size: .75rem; text-transform: uppercase; letter-spacing: .02em; }
.zw-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
.zw-table .nw { white-space: nowrap; } .zw-table .lp { text-align: right; width: 2.5rem; color: #555; }
.zw-table tr.grp th { background: #e6efff; color: #0b2e6b; font-size: .9rem; text-align: left; }
.zw-table tr.grp .cnt { font-weight: 400; color: #333; }
.zw-table tr.sub td { background: #f6f6f6; font-weight: 600; }
.zw-table tr.tot td { background: #e2e2e2; font-weight: 700; }
.zw-table small { color: #555; }
.zw-meta { color: #444; font-size: .85rem; margin-bottom: .75rem; }
.zw-print h1 { font-size: 1.25rem; margin: 0 0 .15rem; }
.zw-print h2 { font-size: 1rem; margin: 1rem 0 .4rem; }
@media print {
  @page { size: A4 landscape; margin: 10mm 8mm; }
  body * { visibility: hidden; }
  .zw-print, .zw-print * { visibility: visible; }
  .zw-print { position: absolute; left: 0; top: 0; width: 100%; }
  .zw-table { font-size: 8.5pt; } .zw-table a { color: #000; text-decoration: none; }
  .zw-table tr { page-break-inside: avoid; }
  .zw-table thead { display: table-header-group; }
}
</style>
<div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2 d-print-none">
  <div class="d-flex align-items-center gap-2">
    <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary" aria-label="Wróć do listy EdEK"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>
    <h1 class="h4 mb-0"><i class="bi bi-printer" aria-hidden="true"></i> <?= h($tytul) ?></h1>
  </div>
  <div class="d-flex gap-2">
    <button type="button" class="btn btn-sm btn-primary" onclick="window.print()"><i class="bi bi-printer" aria-hidden="true"></i> Drukuj</button>
    <a href="<?= h($q(['export' => 'pdf'])) ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> PDF</a>
    <a href="<?= h($q(['export' => 'xlsx'])) ?>" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Excel</a>
  </div>
</div>

<form method="get" class="row g-2 mb-3 align-items-end d-print-none">
  <div class="col-auto">
    <span class="form-label small mb-1 d-block">Miesiąc</span>
    <div class="btn-group btn-group-sm" role="group" aria-label="Przełącz miesiąc">
      <a class="btn btn-outline-secondary" href="<?= h($monthQ($prev)) ?>" aria-label="Poprzedni miesiąc">‹</a>
      <a class="btn btn-outline-secondary" href="<?= h($monthQ(date('Y-m'))) ?>">Ten miesiąc</a>
      <a class="btn btn-outline-secondary" href="<?= h($monthQ($next)) ?>" aria-label="Następny miesiąc">›</a>
    </div>
  </div>
  <div class="col-auto"><label class="form-label small mb-1" for="zw_od">Od</label><input type="date" id="zw_od" name="data_od" class="form-control form-control-sm" value="<?= h($data_od) ?>"></div>
  <div class="col-auto"><label class="form-label small mb-1" for="zw_do">Do</label><input type="date" id="zw_do" name="data_do" class="form-control form-control-sm" value="<?= h($data_do) ?>"></div>
  <div class="col-auto">
    <label class="form-label small mb-1" for="zw_rodzaj">Pokaż</label>
    <select id="zw_rodzaj" name="rodzaj" class="form-select form-select-sm">
      <option value="oba" <?= $rodzaj === 'oba' ? 'selected' : '' ?>>Przychody i wydatki</option>
      <option value="wydatki" <?= $rodzaj === 'wydatki' ? 'selected' : '' ?>>Tylko wydatki</option>
      <option value="przychody" <?= $rodzaj === 'przychody' ? 'selected' : '' ?>>Tylko przychody</option>
    </select>
  </div>
  <div class="col-auto">
    <label class="form-label small mb-1" for="zw_zakres">Dokumenty</label>
    <select id="zw_zakres" name="zakres" class="form-select form-select-sm">
      <option value="zaakceptowane" <?= $zakres === 'zaakceptowane' ? 'selected' : '' ?>>Zaakceptowane</option>
      <option value="wszystkie" <?= $zakres === 'wszystkie' ? 'selected' : '' ?>>Wszystkie (też w obiegu)</option>
    </select>
  </div>
  <div class="col-auto">
    <label class="form-label small mb-1" for="zw_dz">Działanie</label>
    <select id="zw_dz" name="dzialanie" class="form-select form-select-sm">
      <option value="">Wszystkie</option>
      <?php foreach ($all_labels as $l): ?><option value="<?= h($l) ?>" <?= $l === $dzialanie ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select>
  </div>
  <div class="col-auto"><button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-search" aria-hidden="true"></i> Pokaż</button></div>
</form>

<div class="zw-print">
  <?= $headHtml ?>
  <?php if (!$groups && !$groupsP): ?>
    <p class="text-muted">Brak dokumentów w tym okresie<?= $zakres === 'zaakceptowane' ? ' wśród zaakceptowanych dokumentów. Wybierz „Wszystkie (też w obiegu)”, żeby zobaczyć dokumenty przed akceptacją' : '' ?>.</p>
  <?php else: ?>
    <?= $bodyHtml() ?>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
