<?php
/**
 * edok/preliminarz.php — Preliminarz Płatności (przeniesiony z KDOK).
 * Ujednolicony: pokazuje zaakceptowane dokumenty z EODoK ORAZ archiwalnego
 * KDOK (edok_preliminarz_query() w includes/edok.php) — jedna lista „co trzeba
 * zapłacić" niezależnie od tego, w którym module dokument powstał.
 */
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/edok.php';
require_once dirname(__DIR__) . '/modules/us_przelewy/logic/usPrzelewy.php';

edok_require_access();
edok_migrate();

if (!is_admin() && !edok_has_role('zatwierdza') && !(function_exists('kdok_has_role') && kdok_has_role('zatwierdza'))) {
    flash_set('danger', 'Brak dostępu do Preliminarza Płatności.');
    header('Location: ' . APP_URL . '/edok/index.php');
    exit;
}

$f_termin_od = trim($_GET['termin_od'] ?? '');
$f_termin_do = trim($_GET['termin_do'] ?? date('Y-m-d', strtotime('+30 days')));
// Domyślnie „do zapłaty” (bez opłaconych); „wszystkie” = też opłacone.
$f_status    = trim($_GET['status'] ?? 'do_zaplaty');
if ($f_status !== 'do_zaplaty' && $f_status !== 'wszystkie' && !isset(EDOK_STATUS_PLATNOSCI[$f_status])) $f_status = 'do_zaplaty';
$f_waluta    = trim($_GET['waluta'] ?? '');
$f_mpp       = !empty($_GET['mpp']);
$f_q         = trim($_GET['q'] ?? '');

$filters = array_filter([
    'termin_od'        => $f_termin_od,
    'termin_do'        => $f_termin_do ?: null,
    'status_platnosci' => $f_status === 'wszystkie' ? '' : $f_status,
    'waluta'           => $f_waluta,
    'mpp'              => $f_mpp ?: null,
    'q'                => $f_q,
]);

// Tytuł zbiorczy dla kilku dokumentów płaconych jednym przelewem (Uchwała 5/2026
// §2 pkt 10-11) — tylko dokumenty z EODoK (numeracja/format specyficzne dla EODoK,
// archiwalny KDOK ma własną numerację i nie pasuje do formatu AKC/FAK).
$pakiet_tytul = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pakiet_tytul') {
    csrf_check();
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $_POST['pakiet_ids'] ?? '')))));
    if (count($ids) < 2) {
        flash_set('warning', 'Zaznacz co najmniej dwa dokumenty EODoK, żeby wygenerować tytuł zbiorczy.');
    } else {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $docs = db_all("SELECT * FROM edok_documents WHERE id IN ($placeholders)", $ids);
        $pakiet_tytul = edok_generate_tytul_pakiet($docs);
    }
}

// Eksport przelewów zbiorczych (ELIXIR-O: iPKO biznes albo Millenet, format
// wybierany ręcznie lub „auto" wg banku rachunku nadawcy — edok_przelewy_export())
// — tylko EODoK, tylko dokumenty wydatkowe zaakceptowane z prawidłowym 26-cyfrowym
// rachunkiem kontrahenta (reszta pomijana). Patrz includes/edok.php. Ten sam POST
// wysyła przycisk „Eksport przelewu" z karty dokumentu (edok/view.php).
// Każdy dokument może iść z innego rachunku organizacji (rachunek_map: id => NRB,
// brak wpisu = rachunek domyślny z paska) — jeden plik ELIXIR-O na rachunek
// nadawcy, przy kilku rachunkach pakowane razem w ZIP.
$ipko_error   = null;
$ipko_confirm = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['export_ipko', 'export_przelewy'], true)) {
    csrf_check();
    $przelewy_format = (string)($_POST['format'] ?? 'auto');
    if (!isset(EDOK_PRZELEWY_FORMATY[$przelewy_format])) $przelewy_format = 'auto';
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $_POST['pakiet_ids'] ?? '')))));
    $rachunek_zlecen = preg_replace('/\D/', '', $_POST['rachunek_zlecen'] ?? '');
    $rachunki_ok = [];
    foreach (edok_rachunki_list() as $r) $rachunki_ok[preg_replace('/\D/', '', $r['nrb'])] = $r;
    $rachunek_map = [];
    foreach ((array) json_decode($_POST['rachunek_map'] ?? '{}', true) as $doc_id => $nrb) {
        $nrb = preg_replace('/\D/', '', (string) $nrb);
        if ($nrb !== '' && isset($rachunki_ok[$nrb])) $rachunek_map[(int) $doc_id] = $nrb;
    }
    $bez_rachunku = array_filter($ids, fn($id) => !isset($rachunek_map[$id]));
    if (!$ids) {
        flash_set('warning', 'Zaznacz co najmniej jeden dokument do eksportu.');
    } elseif ($bez_rachunku && !isset($rachunki_ok[$rachunek_zlecen])) {
        flash_set('warning', 'Wybierz rachunek, z którego mają pójść przelewy (domyślny albo przy każdym dokumencie).');
    } else {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $docs = db_all(
            "SELECT * FROM edok_documents WHERE id IN ($placeholders) AND status='zaakceptowany' AND COALESCE(kierunek,'wydatek')='wydatek'",
            $ids
        );
        // Tylko nieopłacone. Jeden dokument może dać kilka przelewów (lista płac — po
        // jednym na pozycję); zwrot kosztów idzie na rachunek osoby, która zapłaciła.
        $docs = array_merge([], ...array_map('edok_przelew_rows', array_values(array_filter($docs, 'edok_przelew_exportable'))));
        // Pierwszy przelew na daną parę NIP + rachunek wymaga potwierdzenia, że
        // obie wartości zgadzają się z fakturą — zanim plik trafi do banku.
        $unverified = edok_ipko_unverified_pairs($docs);
        $confirmed  = array_flip((array)($_POST['confirm_pair'] ?? []));
        $missing    = array_diff_key($unverified, $confirmed);
        // Dokumenty już przekazane do banku (wcześniejszy eksport) — ponowny eksport
        // grozi podwójną płatnością, więc wymaga osobnego, świadomego potwierdzenia.
        $reexport = [];
        foreach ($docs as $d) if (($d['status_platnosci'] ?: 'nowy') === 'zlecony') $reexport[(int)$d['id']] = $d;
        $reexport = array_values($reexport);
        $reexport_missing = $reexport && empty($_POST['confirm_reexport']);
        // Paczki wynagrodzeń (lista płac / rachunek do umowy): podgląd przed eksportem (nazwa, liczba, suma)
        // i ostrzeżenie, gdy paczka o tej nazwie była już eksportowana (innymi dokumentami).
        $paczki = [];
        foreach ($docs as $d) if (($k = edok_paczka_klucz($d)) !== '') $paczki[$k][] = $d;
        foreach ($paczki as $k => $pd) {
            $tyt  = edok_paczka_tytul($pd);
            $dids = array_values(array_unique(array_map(fn($x) => (int)$x['id'], $pd)));
            $prev = $tyt !== '' ? db_one(
                "SELECT created_at FROM edok_events WHERE event_type='status_platnosci' AND instr(comment, ?) > 0"
                . ($dids ? " AND doc_id NOT IN (" . implode(',', $dids) . ")" : '') . " ORDER BY id DESC LIMIT 1",
                ['paczka: ' . $tyt]) : null;
            $paczki[$k] = ['tytul' => $tyt, 'n' => count($pd), 'dok' => count($dids),
                'suma' => array_sum(array_map(fn($x) => _edok_kwota_float((string)($x['kwota_brutto'] ?? '0')), $pd)),
                'dup' => $prev['created_at'] ?? null];
        }
        $paczki = array_values($paczki);
        $paczki_dup_missing = (bool) array_filter($paczki, fn($p) => $p['dup']) && empty($_POST['confirm_paczki']);
        $paczki_preview     = $paczki && empty($_POST['confirm_step']);
        if ($missing || $reexport_missing || $paczki_dup_missing || $paczki_preview) {
            $ipko_confirm = ['pairs' => $missing ? $unverified : [], 'reexport' => $reexport_missing ? $reexport : [], 'paczki' => $paczki,
                'ids' => $ids, 'rachunek' => $rachunek_zlecen, 'map' => $rachunek_map, 'format' => $przelewy_format];
            if (!empty($_POST['confirm_step'])) flash_set('warning', 'Zaznacz wszystkie wymagane potwierdzenia.');
        }
        if (!$missing) {
            foreach ($unverified as $p) edok_kontrahent_verify($p['nip'], $p['nrb'], $p['nazwa']);
        }
        if (!$missing && !$reexport_missing && !$paczki_dup_missing && !$paczki_preview) try {
            $grupy = [];
            // Paczki wynagrodzeń (lista płac / rachunek do umowy) idą osobnymi plikami — każda z własnym
            // tytułem paczki (patrz edok_paczka_tytul()); reszta dokumentów jedną wspólną paczką na rachunek.
            foreach ($docs as $doc) $grupy[($rachunek_map[(int) $doc['id']] ?? $rachunek_zlecen) . '#' . edok_paczka_klucz($doc)][] = $doc;
            $stamp = date('Y-m-d_His');
            $pliki = [];
            $wyeksportowane = [];
            foreach ($grupy as $gkey => $grupa) {
                $nrb = (string) strstr($gkey, '#', true);
                $paczka = edok_paczka_tytul($grupa);
                $plik = edok_przelewy_export($grupa, $nrb, $przelewy_format);
                if ($plik['content'] === '') continue;
                foreach ($grupa as $d) $wyeksportowane[] = ['doc' => $d, 'nrb' => (string) $nrb, 'format' => $plik['prefix']];
                $nazwa = $rachunki_ok[$nrb]['nazwa'] ?? '' ?: ($rachunki_ok[$nrb]['bank'] ?? '');
                $slug  = trim(preg_replace('/[^A-Za-z0-9]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT', $nazwa) ?: ''), '_');
                $pslug = $paczka !== '' ? trim(preg_replace('/[^A-Za-z0-9]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT', $paczka) ?: ''), '_') : '';
                $pliki[edok_przelewy_nazwa_pliku($plik, (string) $nrb, $plik['prefix'] . '_' . ($slug !== '' ? $slug . '_' : '') . substr((string) $nrb, -4) . ($pslug !== '' ? '_' . mb_substr($pslug, 0, 60) : '') . '_' . $stamp . '.' . $plik['ext'])] = $plik['content'];
            }
            if ($pliki) {
                // Po wygenerowaniu pliku status płatności = „Zlecony do banku” (zapis w audycie).
                $zrobione = [];
                foreach ($wyeksportowane as $w) {
                    $d = $w['doc'];
                    if (isset($zrobione[(int)$d['id']])) continue; // lista płac: kilka przelewów, jeden wpis
                    $zrobione[(int)$d['id']] = true;
                    $prev = $d['status_platnosci'] ?: 'nowy';
                    db_exec("UPDATE edok_documents SET status_platnosci='zlecony', updated_at=datetime('now') WHERE id=?", [(int)$d['id']]);
                    edok_log((int)$d['id'], 'status_platnosci', '', $prev, 'zlecony',
                        ($prev === 'zlecony' ? 'Ponowny eksport' : 'Eksport') . ' do pliku przelewów (' . str_replace('_', ' ', $w['format'])
                        . ', z rachunku …' . substr($w['nrb'], -4) . (!empty($d['_zwrot']) ? ', zwrot kosztów' : '')
                        . (($pt = edok_paczka_tytul([$d])) !== '' ? ', paczka: ' . $pt : '')
                        . (!empty($d['_wyplata']) ? ', lista płac: ' . count(array_filter($wyeksportowane, fn($x) => (int)$x['doc']['id'] === (int)$d['id'])) . ' przelewów' : '')
                        . ') — status płatności: Zlecony do banku.');
                }
            }
            if (!$pliki) {
                flash_set('warning', 'Żaden z zaznaczonych dokumentów nie nadaje się do eksportu (opłacony, zapłacony przed akceptacją albo bez prawidłowego 26-cyfrowego rachunku).');
            } else {
                edok_send_przelew_files($pliki, 'Przelewy_' . $stamp . '.zip');
            }
        } catch (\Throwable $e) {
            flash_set('danger', 'Błąd eksportu: ' . $e->getMessage());
        }
    }
}

$rows = edok_preliminarz_query($filters);
$rachunki_org = edok_rachunki_list();

if (!empty($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="EODoK_Preliminarz_' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-cache');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Źródło','Numer','Tytuł','Tytuł przelewu','Kontrahent','NIP','Nr rachunku','Netto','VAT','Brutto','Waluta','Termin płatności','Klasyfikacja','Status płatności','MPP'], ';', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, [
            strtoupper($r['source']), $r['number'], $r['title'], $r['tytul_przelewu'] ?? '', $r['kontrahent'], $r['nip'], $r['rachunek_bankowy'],
            $r['kwota_netto'], $r['kwota_vat'], $r['kwota_brutto'], $r['waluta'],
            $r['termin_platnosci'] ? substr($r['termin_platnosci'], 0, 10) : '',
            $r['klasyfikacja'], $r['status_platnosci'], !empty($r['wymaga_mpp']) ? 'MPP' : '',
        ], ';', '"', '\\');
    }
    fclose($out);
    exit;
}

$sumy = [];
foreach ($rows as $r) {
    $w = $r['waluta'] ?: 'PLN';
    $b = (float) str_replace([' ', ','], ['', '.'], $r['kwota_brutto'] ?: '0');
    $v = (float) str_replace([' ', ','], ['', '.'], $r['kwota_vat'] ?: '0');
    $sumy[$w]['brutto'] = ($sumy[$w]['brutto'] ?? 0) + $b;
    $sumy[$w]['vat']    = ($sumy[$w]['vat']    ?? 0) + $v;
}

// ── Grupy wg tego, co trzeba zrobić: najpierw zaległe, potem najbliższe terminy, na końcu to, co już w banku ──
$_today = strtotime(date('Y-m-d'));
$GRUPY = [
    'po_terminie' => ['label' => 'Po terminie',                'ico' => 'bi-exclamation-octagon', 'kolor' => '#a20025', 'opis' => 'Zapłać najpierw'],
    'tydzien'     => ['label' => 'Termin w ciągu 7 dni',       'ico' => 'bi-hourglass-split',     'kolor' => '#c25100', 'opis' => 'Do zapłaty wkrótce'],
    'pozniej'     => ['label' => 'Termin później',             'ico' => 'bi-calendar3',           'kolor' => '#1E6DFF', 'opis' => 'Można zaplanować'],
    'bez_terminu' => ['label' => 'Bez terminu płatności',      'ico' => 'bi-question-circle',     'kolor' => '#595959', 'opis' => 'Uzupełnij termin albo zapłać'],
    'wstrzymane'  => ['label' => 'Wstrzymane',                 'ico' => 'bi-pause-circle',        'kolor' => '#595959', 'opis' => 'Nie płacić do odwołania'],
    'zlecone'     => ['label' => 'Zlecone do banku',           'ico' => 'bi-bank',                'kolor' => '#0e7c86', 'opis' => 'Po realizacji ustaw „Opłacony”'],
    'oplacone'    => ['label' => 'Opłacone',                   'ico' => 'bi-check-circle',        'kolor' => '#007a00', 'opis' => ''],
];
$_kw = fn($r) => _edok_kwota_float((string)($r['kwota_brutto'] ?: '0'));
$grupy = array_fill_keys(array_keys($GRUPY), []);
foreach ($rows as $r) {
    $st = $r['status_platnosci'] ?: 'nowy';
    $t  = $r['termin_platnosci'] ?? '';
    $r['_dni'] = $t ? (int)round((strtotime(substr($t, 0, 10)) - $_today) / 86400) : null;
    $g = match (true) {
        $st === 'oplacony'   => 'oplacone',
        $st === 'zlecony'    => 'zlecone',
        $st === 'wstrzymany' => 'wstrzymane',
        $r['_dni'] === null  => 'bez_terminu',
        $r['_dni'] < 0       => 'po_terminie',
        $r['_dni'] <= 7      => 'tydzien',
        default              => 'pozniej',
    };
    $grupy[$g][] = $r;
}
$_suma = function (array $lista) use ($_kw): array {
    $s = [];
    foreach ($lista as $r) { $w = $r['waluta'] ?: 'PLN'; $s[$w] = ($s[$w] ?? 0) + $_kw($r); }
    return $s;
};
$_fmt_sum = function (array $s): string {
    if (!$s) return '0,00 PLN';
    $o = [];
    foreach ($s as $w => $v) $o[] = number_format($v, 2, ',', ' ') . ' ' . h($w);
    return implode(' + ', $o);
};

// ── Nieukończone etapy: wydatki jeszcze w obiegu (nie trafią do zapłaty, dopóki nie przejdą wszystkich etapów) ──
$f_etapy = !empty($_GET['etapy']);
$_etap_krotko = ['meryt' => 'merytoryczna', 'formal' => 'formalna', 'rachunkowa' => 'rachunkowa', 'dekretacja' => 'dekretacja', 'zatwierdza' => 'zatwierdzenie do zapłaty'];
$_obieg_sql = "FROM edok_documents WHERE status='w_obiegu' AND COALESCE(kierunek,'wydatek')='wydatek'";
$etapy_n = (int)(db_one("SELECT COUNT(*) AS n $_obieg_sql")['n'] ?? 0);
$etapy = [];
if ($f_etapy) {
    $_p = [];
    $_w = '';
    if ($f_q !== '') { $_w = " AND (title LIKE ? OR kontrahent_nazwa LIKE ? OR nr_faktury LIKE ? OR kontrahent_nip LIKE ?)"; $_p = array_fill(0, 4, '%' . $f_q . '%'); }
    foreach (db_all("SELECT id $_obieg_sql$_w ORDER BY COALESCE(NULLIF(termin_platnosci,''),'9999') , id", $_p) as $_row) {
        $d = edok_get((int)$_row['id']);
        if (!$d) continue;
        $done = 0; $czeka = null; $uwagi = false;
        foreach (edok_step_order() as $k) {
            $st = $d['steps'][$k]['status'] ?? null;
            if ($st === 'ok') { $done++; continue; }
            if ($st === 'uwagi' || $st === 'odrzucono') $uwagi = true;
            $czeka ??= $k;
        }
        $t = (string)($d['termin_platnosci'] ?? '');
        $etapy[] = ['doc' => $d, 'done' => $done, 'czeka' => $czeka, 'uwagi' => $uwagi,
            'dni' => $t !== '' ? (int)round((strtotime(substr($t, 0, 10)) - $_today) / 86400) : null];
    }
}
$_bez_etapy = array_diff_key($_GET, ['etapy' => 1]);
$_url_etapy_on  = APP_URL . '/edok/preliminarz.php?' . http_build_query(array_merge($_GET, ['etapy' => 1])) . '#g-etapy';
$_url_etapy_off = APP_URL . '/edok/preliminarz.php' . ($_bez_etapy ? '?' . http_build_query($_bez_etapy) : '');

$do_zaplaty = array_merge($grupy['po_terminie'], $grupy['tydzien'], $grupy['pozniej'], $grupy['bez_terminu']);

// Kontrola ZUS i PIT (szacunek z rachunków vs rejestr vs wyciąg) — na dole strony, otwarta tylko gdy czegoś brakuje.
$_zu_okresy = [];
for ($i = 1; $i <= 3; $i++) $_zu_okresy[] = date('Y-m', strtotime(date('Y-m-01') . " -{$i} month"));
$_zu_rows = array_map('edok_zus_us_kontrola', $_zu_okresy);
$_zu_alert = array_filter($_zu_rows, fn($r) => in_array($r['zus']['stan'], ['brak', 'roznica'], true) || in_array($r['us']['stan'], ['brak', 'roznica'], true));
$_zu_badge = fn(string $st) => '<span class="badge rounded-pill ' . (EDOK_ZUS_US_STANY[$st]['class'] ?? 'text-bg-light') . '">' . h(EDOK_ZUS_US_STANY[$st]['label'] ?? $st) . '</span>';
$_zu_kw = fn(float $v) => $v > 0.005 ? number_format($v, 2, ',', ' ') : '—';

$PAGE_TITLE = 'Preliminarz Płatności — EODoK';
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.pl-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:.75rem;margin-bottom:1rem}
.pl-tile{display:block;background:#fff;border:1px solid #dee2e6;border-left:6px solid var(--c);padding:.6rem .8rem;color:inherit;text-decoration:none}
.pl-tile:hover,.pl-tile:focus-visible{background:#f6f8fb;color:inherit}
.pl-tile:focus-visible{outline:3px solid #1E6DFF;outline-offset:2px}
.pl-tile .n{font-size:1.5rem;font-weight:700;line-height:1.1;color:var(--c)}
.pl-tile .s{font-family:var(--bs-font-monospace);font-size:.85rem}
.pl-tile .l{font-size:.8rem;color:#495057}
.pl-tile.pl-zero{opacity:.6}
.pl-total{background:#1E6DFF;border-color:#1E6DFF;color:#fff}
.pl-total .n,.pl-total .l,.pl-total .s{color:#fff}
.pl-total:hover,.pl-total:focus-visible{background:#1659d6;color:#fff}
.pl-sec{margin-bottom:1.25rem;border:1px solid #dee2e6;border-top:4px solid var(--c);background:#fff}
.pl-sec-h{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem 1rem;padding:.55rem .8rem;border-bottom:1px solid #dee2e6;background:#f8f9fa}
.pl-sec-h h2{font-size:1rem;margin:0;color:var(--c)}
.pl-sec-h .pl-meta{font-size:.85rem;color:#495057}
.pl-sec-h .pl-sum{margin-left:auto;font-family:var(--bs-font-monospace);font-weight:600}
.pl-table{font-size:.85rem;margin:0}
.pl-table th{font-size:.75rem;text-transform:uppercase;letter-spacing:.02em;color:#495057;font-weight:600;background:#fff}
.pl-table td{vertical-align:top}
.pl-tytul{display:flex;align-items:center;gap:.25rem;max-width:420px;font-family:var(--bs-font-monospace);font-size:.75rem;color:#495057}
.pl-tytul span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pl-dni{font-size:.75rem;font-weight:600}
.pl-bar{position:sticky;bottom:0;z-index:1020;background:#fff;border-top:3px solid #1E6DFF;box-shadow:0 -4px 12px rgba(0,0,0,.12);padding:.6rem .8rem;margin:0 -.75rem}
.pl-bar .pl-sel{font-weight:600}
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
  <h1 class="h4 mb-0"><i class="bi bi-calendar-check" aria-hidden="true"></i> Preliminarz płatności</h1>
  <div class="d-flex gap-2 flex-wrap">
    <?php if ($f_etapy): ?>
    <a href="<?= h($_url_etapy_off) ?>" class="btn btn-sm btn-primary" aria-pressed="true"><i class="bi bi-diagram-3" aria-hidden="true"></i> Ukryj nieukończone etapy</a>
    <?php else: ?>
    <a href="<?= h($_url_etapy_on) ?>" class="btn btn-sm btn-outline-primary" aria-pressed="false"><i class="bi bi-diagram-3" aria-hidden="true"></i> Pokaż nieukończone etapy<?php if ($etapy_n): ?> <span class="badge text-bg-warning"><?= $etapy_n ?></span><?php endif; ?></a>
    <?php endif; ?>
    <a href="<?= APP_URL ?>/edok/add.php?tryb=zus" class="btn btn-sm btn-outline-primary"><i class="bi bi-shield-check" aria-hidden="true"></i> Przelew do ZUS</a>
    <a href="<?= APP_URL ?>/edok/preliminarz.php?<?= h(http_build_query(array_merge($_GET, ['export'=>'csv']))) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-filetype-csv" aria-hidden="true"></i> CSV</a>
    <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> EODoK</a>
  </div>
</div>

<?= flash_html() ?>

<?php if ($ipko_confirm): ?>
<div class="modal fade" id="ipkoConfirmModal" tabindex="-1" aria-labelledby="ipkoConfirmTitle" aria-hidden="true">
 <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
<form method="post" class="modal-content border-warning" style="border-top:6px solid #c25100;border-radius:0">
  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
  <input type="hidden" name="action" value="export_przelewy">
  <input type="hidden" name="format" value="<?= h($ipko_confirm['format']) ?>">
  <input type="hidden" name="confirm_step" value="1">
  <input type="hidden" name="pakiet_ids" value="<?= h(implode(',', $ipko_confirm['ids'])) ?>">
  <input type="hidden" name="rachunek_zlecen" value="<?= h($ipko_confirm['rachunek']) ?>">
  <input type="hidden" name="rachunek_map" value="<?= h(json_encode((object) $ipko_confirm['map'])) ?>">
  <div class="modal-header">
    <h2 class="modal-title h6 mb-0" id="ipkoConfirmTitle"><i class="bi bi-shield-exclamation me-2" style="color:#c25100" aria-hidden="true"></i>Potwierdź przed eksportem przelewów</h2>
    <a href="<?= APP_URL ?>/edok/preliminarz.php" class="btn-close" aria-label="Anuluj"></a>
  </div>
  <div class="modal-body">
    <?php if (!empty($ipko_confirm['paczki'])): $_pdup = (bool) array_filter($ipko_confirm['paczki'], fn($p) => $p['dup']); ?>
    <p class="small mb-1 fw-semibold">Paczki wynagrodzeń w tym eksporcie (każda osobny plik)</p>
    <div class="table-responsive mb-2">
      <table class="table table-sm align-middle mb-1" style="font-size:.85rem">
        <thead><tr><th>Nazwa paczki</th><th class="text-end">Przelewy</th><th class="text-end">Suma</th><th>Uwaga</th></tr></thead>
        <tbody>
        <?php foreach ($ipko_confirm['paczki'] as $p): ?>
          <tr><td class="font-monospace"><?= h($p['tytul']) ?></td><td class="text-end"><?= (int)$p['n'] ?></td>
            <td class="text-end font-monospace"><?= number_format($p['suma'], 2, ',', ' ') ?></td>
            <td><?= $p['dup'] ? '<span class="badge bg-danger">Paczka o tej nazwie była już eksportowana ' . h(date('d.m.Y H:i', strtotime((string)$p['dup']))) . '</span>' : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($_pdup): ?>
    <div class="form-check mb-3">
      <input type="checkbox" class="form-check-input" name="confirm_paczki" value="1" id="confirm_paczki" required>
      <label class="form-check-label fw-semibold" for="confirm_paczki">Sprawdziłem w banku — to nie jest podwójna paczka wynagrodzeń</label>
    </div>
    <?php else: ?><input type="hidden" name="confirm_paczki" value="<?= !empty($_POST['confirm_paczki']) ? '1' : '' ?>"><?php endif; ?>
    <?php endif; ?>
    <?php if ($ipko_confirm['reexport']): ?>
    <div class="alert alert-danger py-2 small">
      <strong><i class="bi bi-exclamation-octagon"></i> Te dokumenty były już przekazane do banku:</strong>
      <ul class="mb-2 mt-1">
        <?php foreach ($ipko_confirm['reexport'] as $d): ?>
        <li><?= h($d['number']) ?> — <?= h($d['kontrahent_nazwa']) ?>, <?= h($d['kwota_brutto']) ?> <?= h($d['waluta'] ?: 'PLN') ?></li>
        <?php endforeach; ?>
      </ul>
      Sprawdź w bankowości, czy przelewy nie zostały już zrealizowane lub nie czekają na podpis — ponowny import pliku może spowodować podwójną płatność.
      <div class="form-check mt-2">
        <input type="checkbox" class="form-check-input" name="confirm_reexport" value="1" id="confirm_reexport" required>
        <label class="form-check-label fw-semibold" for="confirm_reexport">Sprawdziłem — eksportuj te dokumenty ponownie</label>
      </div>
    </div>
    <?php else: ?>
    <input type="hidden" name="confirm_reexport" value="<?= !empty($_POST['confirm_reexport']) ? '1' : '' ?>">
    <?php endif; ?>
    <?php if ($ipko_confirm['pairs']): ?>
    <p class="small mb-2 fw-semibold">Pierwszy przelew — potwierdź dane kontrahenta</p>
    <p class="small mb-2">Do poniższych kontrahentów (lub na poniższe rachunki) nie wygenerowano jeszcze żadnego przelewu. Porównaj NIP i numer rachunku z fakturą, a najlepiej także z białą listą VAT, zanim wygenerujesz plik przelewów dla banku. Potwierdzenie zostaje zapisane, więc przy następnych eksportach tej pary nie trzeba go powtarzać.</p>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-2" style="font-size:.85rem">
        <thead><tr><th style="width:2rem"></th><th>Kontrahent</th><th>NIP</th><th>Nr rachunku</th><th>Dokumenty</th></tr></thead>
        <tbody>
        <?php foreach ($ipko_confirm['pairs'] as $key => $p): $cid = 'cp_' . md5($key); ?>
          <tr>
            <td><input type="checkbox" class="form-check-input" name="confirm_pair[]" value="<?= h($key) ?>" id="<?= $cid ?>" required></td>
            <td><label for="<?= $cid ?>"><?= h($p['nazwa'] ?: '—') ?></label>
              <?php if ($p['known_nip']): ?><div><span class="badge bg-danger">Nowy rachunek znanego kontrahenta</span></div><?php endif; ?>
            </td>
            <td class="font-monospace"><?= $p['nip'] !== '' ? h($p['nip']) : '<span class="badge bg-danger">brak NIP</span>' ?></td>
            <td class="font-monospace fw-semibold"><?= h(edok_nrb_format($p['nrb'])) ?></td>
            <td class="small"><?= h(implode(', ', $p['docs'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
  <div class="modal-footer">
    <a href="<?= APP_URL ?>/edok/preliminarz.php" class="btn btn-outline-secondary">Anuluj</a>
    <button type="submit" class="btn btn-success"><i class="bi bi-check2-square" aria-hidden="true"></i> Potwierdzam i eksportuję</button>
  </div>
</form>
 </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var m = document.getElementById('ipkoConfirmModal');
  if (!m || !window.bootstrap) return;
  document.body.appendChild(m);
  bootstrap.Modal.getOrCreateInstance(m, { backdrop: 'static' }).show();
});
</script>
<?php endif; ?>

<form method="post" id="pakietForm" class="d-none">
  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
  <input type="hidden" name="action" value="pakiet_tytul">
  <input type="hidden" name="pakiet_ids" id="pakiet_ids">
</form>

<form method="post" id="ipkoForm" class="d-none">
  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
  <input type="hidden" name="action" value="export_przelewy">
  <input type="hidden" name="format" id="ipko_format">
  <input type="hidden" name="pakiet_ids" id="ipko_pakiet_ids">
  <input type="hidden" name="rachunek_zlecen" id="ipko_rachunek_zlecen">
  <input type="hidden" name="rachunek_map" id="ipko_rachunek_map">
</form>


<?php if ($_zu_alert): ?>
<div class="alert alert-danger d-flex align-items-center gap-2 py-2" role="status">
  <i class="bi bi-shield-exclamation" aria-hidden="true"></i>
  <span>Brakuje przelewów ZUS albo PIT za <?= count($_zu_alert) ?> okr.</span>
  <a href="#zus" class="alert-link ms-auto">Pokaż</a>
</div>
<?php endif; ?>

<?php if (!empty($_GET['paczki'])): ?>
<div class="alert alert-primary py-2 small" role="status"><i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i> Zaznacz faktury, wybierz rachunek i format na pasku na dole, potem „Eksportuj przelewy”. Wynagrodzenia: Finanse → Generuj paczki przelewów.</div>
<?php endif; ?>

<?php if ($pakiet_tytul !== null): ?>
<div class="alert alert-info d-flex align-items-center gap-2 flex-wrap">
  <i class="bi bi-magic" aria-hidden="true"></i>
  <span class="small">Tytuł zbiorczy:</span>
  <span class="font-monospace flex-grow-1" id="pakiet_tytul_text"><?= h($pakiet_tytul) ?></span>
  <button type="button" class="btn btn-sm btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById('pakiet_tytul_text').textContent)"><i class="bi bi-clipboard" aria-hidden="true"></i> Kopiuj</button>
</div>
<?php endif; ?>

<!-- 1. Podsumowanie: kafle prowadzą do grup -->
<div class="pl-tiles">
  <a class="pl-tile pl-total" href="#g-po_terminie" style="--c:#fff">
    <div class="l">Do zapłaty razem</div>
    <div class="n"><?= count($do_zaplaty) ?></div>
    <div class="s"><?= $_fmt_sum($_suma($do_zaplaty)) ?></div>
  </a>
  <?php foreach (['po_terminie', 'tydzien', 'pozniej', 'bez_terminu', 'zlecone'] as $g): $lista = $grupy[$g]; ?>
  <a class="pl-tile <?= $lista ? '' : 'pl-zero' ?>" href="#g-<?= $g ?>" style="--c:<?= $GRUPY[$g]['kolor'] ?>">
    <div class="l"><i class="bi <?= $GRUPY[$g]['ico'] ?>" aria-hidden="true"></i> <?= h($GRUPY[$g]['label']) ?></div>
    <div class="n"><?= count($lista) ?></div>
    <div class="s"><?= $_fmt_sum($_suma($lista)) ?></div>
  </a>
  <?php endforeach; ?>
</div>

<!-- 2. Filtry -->
<form method="get" class="d-flex flex-wrap align-items-end gap-2 mb-3 p-2 border bg-light">
  <div>
    <label class="form-label mb-1 small fw-semibold" for="f-od">Termin od</label>
    <input type="date" name="termin_od" id="f-od" class="form-control form-control-sm" value="<?= h($f_termin_od) ?>">
  </div>
  <div>
    <label class="form-label mb-1 small fw-semibold" for="f-do">Termin do</label>
    <input type="date" name="termin_do" id="f-do" class="form-control form-control-sm" value="<?= h($f_termin_do) ?>">
  </div>
  <div>
    <label class="form-label mb-1 small fw-semibold" for="f-st">Pokaż</label>
    <select name="status" id="f-st" class="form-select form-select-sm">
      <option value="do_zaplaty" <?= $f_status === 'do_zaplaty' ? 'selected' : '' ?>>Do zapłaty i zlecone</option>
      <option value="wszystkie" <?= $f_status === 'wszystkie' ? 'selected' : '' ?>>Wszystkie, także opłacone</option>
      <?php foreach (EDOK_STATUS_PLATNOSCI as $k => $s): ?>
      <option value="<?= h($k) ?>" <?= $f_status === $k ? 'selected' : '' ?>>Tylko: <?= h($s['label']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label class="form-label mb-1 small fw-semibold" for="f-wal">Waluta</label>
    <select name="waluta" id="f-wal" class="form-select form-select-sm">
      <option value="">Wszystkie</option>
      <?php foreach (['PLN','EUR','USD','CHF','GBP'] as $w): ?>
      <option value="<?= $w ?>" <?= $f_waluta === $w ? 'selected' : '' ?>><?= $w ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="flex-grow-1" style="min-width:200px">
    <label class="form-label mb-1 small fw-semibold" for="f-q">Szukaj</label>
    <input type="text" name="q" id="f-q" class="form-control form-control-sm" placeholder="Kontrahent, NIP, nr faktury" value="<?= h($f_q) ?>">
  </div>
  <div class="form-check mb-1">
    <input class="form-check-input" type="checkbox" name="mpp" id="f-mpp" value="1" <?= $f_mpp ? 'checked' : '' ?>>
    <label class="form-check-label small" for="f-mpp">Tylko MPP</label>
  </div>
  <?php if ($f_etapy): ?><input type="hidden" name="etapy" value="1"><?php endif; ?>
  <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-funnel" aria-hidden="true"></i> Filtruj</button>
  <a href="<?= APP_URL ?>/edok/preliminarz.php" class="btn btn-outline-secondary btn-sm">Wyczyść</a>
</form>

<?php if (!$rows): ?>
<div class="text-center text-muted py-5 border bg-white">
  <i class="bi bi-check-circle display-4 d-block mb-2" aria-hidden="true"></i>
  Nie ma nic do zapłaty w wybranym zakresie.
</div>
<?php endif; ?>

<!-- 3. Grupy płatności -->
<?php foreach ($GRUPY as $g => $G): $lista = $grupy[$g]; if (!$lista) continue; ?>
<section class="pl-sec" id="g-<?= $g ?>" style="--c:<?= $G['kolor'] ?>" aria-labelledby="gh-<?= $g ?>">
  <div class="pl-sec-h">
    <?php if (array_filter($lista, fn($r) => $r['source'] === 'edok') && $g !== 'oplacone'): ?>
    <input type="checkbox" class="form-check-input m-0 pl-all" data-g="<?= $g ?>" aria-label="Zaznacz wszystkie w grupie <?= h($G['label']) ?>">
    <?php endif; ?>
    <h2 id="gh-<?= $g ?>"><i class="bi <?= $G['ico'] ?>" aria-hidden="true"></i> <?= h($G['label']) ?> <span class="badge rounded-pill" style="background:<?= $G['kolor'] ?>"><?= count($lista) ?></span></h2>
    <?php if ($G['opis']): ?><span class="pl-meta"><?= h($G['opis']) ?></span><?php endif; ?>
    <span class="pl-sum"><?= $_fmt_sum($_suma($lista)) ?></span>
  </div>
  <div class="table-responsive">
    <table class="table table-hover pl-table align-middle">
      <thead>
        <tr>
          <th style="width:2rem"><span class="visually-hidden">Zaznacz</span></th>
          <th style="width:8.5rem">Termin</th>
          <th>Komu</th>
          <th>Dokument i tytuł przelewu</th>
          <th class="text-end" style="width:9rem">Kwota</th>
          <th style="width:11rem">Status</th>
          <?php if ($rachunki_org): ?><th style="width:12rem">Z rachunku</th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($lista as $r): $dni = $r['_dni']; ?>
        <tr>
          <td>
            <?php if ($r['source'] === 'edok' && $g !== 'oplacone'): ?>
            <input type="checkbox" class="form-check-input pakiet-check" value="<?= (int)$r['id'] ?>" data-g="<?= $g ?>" data-kwota="<?= h((string)$_kw($r)) ?>" data-waluta="<?= h($r['waluta'] ?: 'PLN') ?>" aria-label="Zaznacz <?= h($r['number']) ?>">
            <?php endif; ?>
          </td>
          <td>
            <?php if ($dni !== null): ?>
            <div class="font-monospace"><?= h(date('d.m.Y', strtotime(substr($r['termin_platnosci'], 0, 10)))) ?></div>
            <div class="pl-dni" style="color:<?= $dni < 0 ? '#a20025' : ($dni <= 3 ? '#c25100' : '#495057') ?>">
              <?= $dni < 0 ? abs($dni) . ' dni po terminie' : ($dni === 0 ? 'dziś' : ($dni === 1 ? 'jutro' : 'za ' . $dni . ' dni')) ?>
            </div>
            <?php else: ?>
            <span class="text-muted">—</span>
            <?php endif; ?>
          </td>
          <td>
            <div class="fw-semibold"><?= h($r['kontrahent'] ?: '—') ?></div>
            <div class="small text-muted"><?= $r['nip'] ? 'NIP ' . h($r['nip']) : '' ?><?= $r['nip'] && $r['klasyfikacja'] ? ' · ' : '' ?><?= h($r['klasyfikacja'] ?: '') ?></div>
          </td>
          <td>
            <a href="<?= h($r['view_url']) ?>" class="fw-semibold"><?= h($r['number']) ?></a>
            <?php if ($r['source'] === 'kdok'): ?><span class="badge text-bg-secondary ms-1">KDOK</span><?php endif; ?>
            <?php if (!empty($r['tytul_przelewu'])): ?>
            <div class="pl-tytul">
              <span title="<?= h($r['tytul_przelewu']) ?>"><?= h($r['tytul_przelewu']) ?></span>
              <button type="button" class="btn btn-sm btn-link p-0" aria-label="Kopiuj tytuł przelewu <?= h($r['number']) ?>" title="Kopiuj tytuł przelewu"
                onclick="navigator.clipboard.writeText(<?= h(json_encode($r['tytul_przelewu'], JSON_UNESCAPED_UNICODE)) ?>)"><i class="bi bi-clipboard" aria-hidden="true"></i></button>
            </div>
            <?php endif; ?>
          </td>
          <td class="text-end">
            <div class="font-monospace fw-semibold text-nowrap"><?= $r['kwota_brutto'] ? h($r['kwota_brutto']) : '—' ?> <?= h($r['waluta']) ?></div>
            <?php if (!empty($r['wymaga_mpp'])): ?><span class="badge text-bg-warning">MPP</span><?php endif; ?>
          </td>
          <td>
            <form method="post" action="<?= APP_URL ?>/edok/preliminarz_action.php">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="source" value="<?= h($r['source']) ?>">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <select name="status" class="form-select form-select-sm" onchange="this.form.requestSubmit()" aria-label="Status płatności <?= h($r['number']) ?>">
                <?php foreach (EDOK_STATUS_PLATNOSCI as $k => $s): ?>
                <option value="<?= h($k) ?>" <?= $r['status_platnosci'] === $k ? 'selected' : '' ?>><?= h($s['label']) ?></option>
                <?php endforeach; ?>
              </select>
            </form>
          </td>
          <?php if ($rachunki_org): ?>
          <td>
            <?php if ($r['source'] === 'edok' && $g !== 'oplacone'): ?>
            <select class="form-select form-select-sm ipko-row-rachunek" data-id="<?= (int)$r['id'] ?>" aria-label="Rachunek nadawcy dla <?= h($r['number']) ?>">
              <option value="">domyślny</option>
              <?php foreach ($rachunki_org as $ro): ?>
              <option value="<?= h($ro['nrb']) ?>"><?= h(edok_rachunek_etykieta($ro)) ?> (…<?= h(substr($ro['nrb'], -4)) ?>)</option>
              <?php endforeach; ?>
            </select>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endforeach; ?>


<?php if ($f_etapy): ?>
<!-- Nieukończone etapy (w obiegu) — zamykane przyciskiem „Zamknij” -->
<section class="pl-sec" id="g-etapy" style="--c:#6a00a8" aria-labelledby="gh-etapy">
  <div class="pl-sec-h">
    <h2 id="gh-etapy"><i class="bi bi-diagram-3" aria-hidden="true"></i> Nieukończone etapy <span class="badge rounded-pill" style="background:#6a00a8"><?= count($etapy) ?></span></h2>
    <span class="pl-meta">W obiegu, jeszcze nie do zapłaty</span>
    <span class="pl-sum"><?= $_fmt_sum($_suma(array_map(fn($e) => $e['doc'], $etapy))) ?></span>
    <a href="<?= h($_url_etapy_off) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-lg" aria-hidden="true"></i> Zamknij</a>
  </div>
  <?php if (!$etapy): ?>
  <p class="p-3 mb-0 text-muted">Wszystkie wydatki przeszły obieg.</p>
  <?php else: ?>
  <div class="table-responsive">
    <table class="table table-hover pl-table align-middle">
      <thead><tr><th style="width:8.5rem">Termin</th><th>Komu</th><th>Dokument</th><th class="text-end" style="width:9rem">Kwota</th><th style="width:16rem">Czeka na etap</th></tr></thead>
      <tbody>
      <?php foreach ($etapy as $e): $d = $e['doc']; $dni = $e['dni']; ?>
        <tr>
          <td>
            <?php if ($dni !== null): ?>
            <div class="font-monospace"><?= h(date('d.m.Y', strtotime(substr($d['termin_platnosci'], 0, 10)))) ?></div>
            <div class="pl-dni" style="color:<?= $dni < 0 ? '#a20025' : ($dni <= 3 ? '#c25100' : '#495057') ?>"><?= $dni < 0 ? abs($dni) . ' dni po terminie' : ($dni === 0 ? 'dziś' : ($dni === 1 ? 'jutro' : 'za ' . $dni . ' dni')) ?></div>
            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
          </td>
          <td>
            <div class="fw-semibold"><?= h($d['kontrahent_nazwa'] ?: '—') ?></div>
            <?php if (!empty($d['kontrahent_nip'])): ?><div class="small text-muted">NIP <?= h($d['kontrahent_nip']) ?></div><?php endif; ?>
          </td>
          <td><a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$d['id'] ?>" class="fw-semibold"><?= h($d['number']) ?></a><div class="small text-muted text-truncate" style="max-width:380px" title="<?= h($d['title']) ?>"><?= h($d['title']) ?></div></td>
          <td class="text-end font-monospace fw-semibold text-nowrap"><?= $d['kwota_brutto'] ? h($d['kwota_brutto']) : '—' ?> <?= h($d['waluta'] ?: 'PLN') ?></td>
          <td>
            <div class="d-flex gap-1 mb-1" aria-hidden="true">
              <?php for ($i = 0; $i < 5; $i++): ?><span style="flex:1;height:6px;background:<?= $i < $e['done'] ? '#007a00' : '#dee2e6' ?>"></span><?php endfor; ?>
            </div>
            <span class="small"><?= $e['done'] ?>/5 · <?= $e['czeka'] ? 'czeka: ' . h($_etap_krotko[$e['czeka']] ?? $e['czeka']) : 'gotowy' ?></span>
            <?php if ($e['uwagi']): ?><span class="badge text-bg-danger ms-1">z uwagami</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<!-- 4. Kontrola ZUS i PIT -->
<details class="pl-sec" id="zus" style="--c:<?= $_zu_alert ? '#a20025' : '#595959' ?>" <?= $_zu_alert ? 'open' : '' ?>>
  <summary class="pl-sec-h" style="cursor:pointer">
    <h2 class="d-inline"><i class="bi bi-shield-check" aria-hidden="true"></i> Składki ZUS i zaliczki PIT z rachunków</h2>
    <?php if ($_zu_alert): ?><span class="badge text-bg-danger">brakuje przelewów: <?= count($_zu_alert) ?> okr.</span><?php else: ?><span class="pl-meta">wszystko się zgadza</span><?php endif; ?>
  </summary>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0 small">
      <thead class="table-light"><tr><th>Okres</th><th class="text-end">Rachunki</th><th class="text-end">Brutto</th><th class="text-end">ZUS szac.</th><th class="text-end">ZUS zlecone</th><th class="text-end">ZUS na wyciągu</th><th>Stan ZUS</th><th class="text-end">PIT szac.</th><th class="text-end">PIT w rejestrze US</th><th class="text-end">US na wyciągu</th><th>Stan US</th><th><span class="visually-hidden">Akcje</span></th></tr></thead>
      <tbody>
      <?php foreach ($_zu_rows as $r): $e = $r['szacunek']; ?>
        <tr>
          <td class="fw-semibold text-nowrap"><?= h($r['label']) ?></td>
          <td class="text-end"><?= (int)$e['rachunki'] ?></td>
          <td class="text-end font-monospace"><?= $_zu_kw($e['brutto']) ?></td>
          <td class="text-end font-monospace"><?= $_zu_kw($r['zus']['oczekiwane']) ?></td>
          <td class="text-end font-monospace"><?= $_zu_kw($r['zus']['rejestr_suma']) ?></td>
          <td class="text-end font-monospace"><?= $_zu_kw($r['zus']['bank']['suma']) ?></td>
          <td><?= $_zu_badge($r['zus']['stan']) ?></td>
          <td class="text-end font-monospace"><?= $_zu_kw($r['us']['oczekiwane']) ?></td>
          <td class="text-end font-monospace"><?= $_zu_kw($r['us']['rejestr_suma']) ?><?php foreach ($r['us']['rejestr'] as $z): ?> <span class="badge <?= h(USP_STATUSY[$z['status']]['badge'] ?? 'text-bg-light') ?>" title="<?= h($z['sfp']) ?>"><?= h(USP_STATUSY[$z['status']]['label'] ?? $z['status']) ?></span><?php endforeach; ?></td>
          <td class="text-end font-monospace"><?= $_zu_kw($r['us']['bank']['suma']) ?></td>
          <td><?= $_zu_badge($r['us']['stan']) ?></td>
          <td class="text-nowrap">
            <?php if ($r['zus']['stan'] === 'brak' && $r['zus']['oczekiwane'] > 0.005): ?><a class="btn btn-sm btn-outline-primary py-0" href="<?= APP_URL ?>/edok/add.php?tryb=zus&okres=<?= h($r['okres']) ?>&kwota=<?= h(number_format($r['zus']['oczekiwane'], 2, ',', '')) ?>">Przelew ZUS</a><?php endif; ?>
            <?php if (in_array($r['us']['stan'], ['brak', 'brak_rachunkow'], true) && $r['us']['oczekiwane'] > 0.005 && !$r['us']['rejestr']): ?><a class="btn btn-sm btn-outline-primary py-0" href="<?= APP_URL ?>/modules/us_przelewy/router.php?_route=/nowe&formularz=pit4r&okres_rok=<?= (int)substr($r['okres'], 0, 4) ?>&okres_nr=<?= (int)substr($r['okres'], 5, 2) ?>&kwota=<?= h(number_format($r['us']['oczekiwane'], 2, ',', '')) ?>">PIT-4R do US</a><?php endif; ?>
            <?php if ($e['rachunki']): ?><details class="d-inline"><summary class="small text-muted" style="cursor:pointer">rachunki</summary><ul class="small mb-0 ps-3"><?php foreach ($e['pozycje'] as $p): ?><li><?= h($p['rachunek'] ?: '—') ?> · <?= h($p['osoba']) ?> · <?= number_format($p['brutto'], 2, ',', ' ') ?> brutto → ZUS <?= number_format($p['zus'], 2, ',', ' ') ?><?= $p['zus_on'] ? '' : ' (bez ZUS)' ?>, PIT <?= number_format($p['pit'], 2, ',', ' ') ?><?= $p['ulga'] ? ' (ulga dla młodych)' : '' ?></li><?php endforeach; ?></ul></details><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="small text-muted mb-0 p-2">Szacunek z rachunków umów zlecenie. Przelewy ZUS i US rozpoznane na wyciągu potwierdzają rejestry automatycznie.</p>
</details>

<?php if ($rachunki_org): ?>
<details class="small text-muted mb-5">
  <summary style="cursor:pointer">Jak działa eksport przelewów</summary>
  <ul class="mt-2">
    <li>Zaznacz dokumenty, wybierz na pasku rachunek nadawcy i format, kliknij „Eksportuj przelewy”. Rachunek można też zmienić przy każdym dokumencie.</li>
    <li>„Automatycznie” dobiera ELIXIR-O wg banku nadawcy (PKO BP → iPKO, Millennium → Millenet). Formaty XML ISO 20022 wybierasz ręcznie. MPP obsługuje tylko Millennium XML.</li>
    <li>Każdy rachunek nadawcy dostaje osobny plik, kilka plików trafia do ZIP. Eksport obejmuje tylko wydatki z prawidłowym 26-cyfrowym rachunkiem kontrahenta.</li>
    <li>Po eksporcie dokument przechodzi do grupy „Zlecone do banku”. Po realizacji przelewu ustaw „Opłacony”.</li>
  </ul>
</details>
<?php endif; ?>

<!-- 5. Pasek zaznaczenia (przyklejony do dołu) -->
<div class="pl-bar d-none align-items-center gap-2 flex-wrap" id="pakietBar" role="region" aria-label="Zaznaczone dokumenty">
  <span class="pl-sel" aria-live="polite">Zaznaczono <span id="pakietCount">0</span> · <span id="pakietSum" class="font-monospace">0,00</span></span>
  <button type="button" class="btn btn-sm btn-link" onclick="edokOdznacz()">Odznacz</button>
  <span class="ms-auto"></span>
  <button type="button" class="btn btn-sm btn-outline-primary" id="pakietTytulBtn" onclick="edokPakietSubmit()"><i class="bi bi-magic" aria-hidden="true"></i> Tytuł zbiorczy</button>
  <?php if ($rachunki_org): ?>
  <label class="visually-hidden" for="ipko_rachunek_select">Rachunek nadawcy</label>
  <select id="ipko_rachunek_select" class="form-select form-select-sm" style="width:auto">
    <option value="">Z rachunku: domyślny</option>
    <?php foreach ($rachunki_org as $r): ?>
    <option value="<?= h($r['nrb']) ?>"><?= h(edok_rachunek_etykieta($r)) ?> (…<?= h(substr($r['nrb'], -4)) ?>)</option>
    <?php endforeach; ?>
  </select>
  <label class="visually-hidden" for="ipko_format_select">Format pliku</label>
  <select id="ipko_format_select" class="form-select form-select-sm" style="width:auto">
    <?php foreach (EDOK_PRZELEWY_FORMATY as $k => $label): ?>
    <option value="<?= h($k) ?>"><?= h($label) ?></option>
    <?php endforeach; ?>
  </select>
  <button type="button" class="btn btn-sm btn-success" onclick="edokIpkoSubmit()"><i class="bi bi-bank" aria-hidden="true"></i> Eksportuj przelewy</button>
  <?php endif; ?>
</div>

<script>
(function () {
  var boxes = Array.from(document.querySelectorAll('.pakiet-check'));
  var bar = document.getElementById('pakietBar'), count = document.getElementById('pakietCount'), sum = document.getElementById('pakietSum');
  var tytulBtn = document.getElementById('pakietTytulBtn');
  function fmt(v) { return v.toLocaleString('pl-PL', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function sync() {
    var sel = boxes.filter(function (b) { return b.checked; }), s = {};
    sel.forEach(function (b) { var w = b.dataset.waluta || 'PLN'; s[w] = (s[w] || 0) + parseFloat(b.dataset.kwota || '0'); });
    count.textContent = sel.length;
    sum.textContent = Object.keys(s).length ? Object.keys(s).map(function (w) { return fmt(s[w]) + ' ' + w; }).join(' + ') : '0,00';
    bar.classList.toggle('d-none', sel.length < 1);
    bar.classList.toggle('d-flex', sel.length >= 1);
    if (tytulBtn) tytulBtn.disabled = sel.length < 2;
    document.querySelectorAll('.pl-all').forEach(function (a) {
      var g = boxes.filter(function (b) { return b.dataset.g === a.dataset.g; }), n = g.filter(function (b) { return b.checked; }).length;
      a.checked = n > 0 && n === g.length; a.indeterminate = n > 0 && n < g.length;
    });
  }
  boxes.forEach(function (b) { b.addEventListener('change', sync); });
  document.querySelectorAll('.pl-all').forEach(function (a) {
    a.addEventListener('change', function () {
      boxes.forEach(function (b) { if (b.dataset.g === a.dataset.g) b.checked = a.checked; });
      sync();
    });
  });
  window.edokOdznacz = function () { boxes.forEach(function (b) { b.checked = false; }); sync(); };
  sync();
})();
function edokSelectedIds() {
  return Array.from(document.querySelectorAll('.pakiet-check')).filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
}
function edokPakietSubmit() {
  document.getElementById('pakiet_ids').value = edokSelectedIds().join(',');
  document.getElementById('pakietForm').submit();
}
function edokIpkoSubmit() {
  var rachunek = document.getElementById('ipko_rachunek_select');
  var ids = edokSelectedIds(), map = {}, bezRachunku = false;
  ids.forEach(function (id) {
    var sel = document.querySelector('.ipko-row-rachunek[data-id="' + id + '"]');
    if (sel && sel.value) map[id] = sel.value; else bezRachunku = true;
  });
  if (bezRachunku && (!rachunek || !rachunek.value)) { alert('Wybierz rachunek nadawcy na pasku albo przy każdym zaznaczonym dokumencie.'); return; }
  document.getElementById('ipko_pakiet_ids').value = ids.join(',');
  document.getElementById('ipko_rachunek_zlecen').value = rachunek ? rachunek.value : '';
  document.getElementById('ipko_rachunek_map').value = JSON.stringify(map);
  var format = document.getElementById('ipko_format_select');
  document.getElementById('ipko_format').value = format ? format.value : 'auto';
  document.getElementById('ipkoForm').submit();
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
