<?php
/**
 * modules/edok_podzial/logic/edokPodzial.php — podział dekretacji dokumentu na kilka działań po kwocie
 * (polecenie 2026-11-30: „pozwól na dzielenie per projekt / działanie po kwocie; to samo w dodawaniu i edycji”).
 *
 * Model: edok_podzial (doc_id, rodzaj, projekt, kwota). Główna dekretacja dokumentu (rodzaj_dzialalnosci, projekt)
 * to część o największej kwocie, więc walidacje etapów i etykiety działają jak dotąd. Raporty biorą podział z
 * edokPrzAlokacja() (modules/edok_przeniesienia): podział zastępuje jedną pozycję z dekretacji, a przeniesienia kosztu
 * liczą się dalej od niego. Suma części musi równać się kwocie brutto (±0,01).
 *
 * Kiedy wolno zmienić: dopóki etap „Dekretacja” nie ma decyzji, albo gdy dokument nie ma jeszcze dekretacji
 * (uzupełnienie braku; przy zaakceptowanym — PIN EdEK). Każdy zapis trafia do historii dokumentu.
 */
require_once dirname(__DIR__, 3) . '/includes/edok.php';

function edokPodzialMigrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS edok_podzial (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id     INTEGER NOT NULL,
        rodzaj     TEXT    NOT NULL DEFAULT '',
        projekt    TEXT    NOT NULL DEFAULT '',
        kwota      REAL    NOT NULL DEFAULT 0,
        created_at TEXT    NOT NULL DEFAULT ''
    )");
    db()->exec("CREATE INDEX IF NOT EXISTS idx_edok_podzial_doc ON edok_podzial(doc_id)");
    // „Rozrachunek, nie koszt” (np. przelew PIT-4R, ZUS części pracownika): bez kosztu w raportach działań.
    if (!in_array('rozrachunek', array_column(db_all("PRAGMA table_info(edok_documents)"), 'name'), true)) db()->exec("ALTER TABLE edok_documents ADD COLUMN rozrachunek INTEGER NOT NULL DEFAULT 0");
    edokRozrachunekSync();
}

/**
 * Przelew PIT-4R do US powstaje z rachunków i jest ich składową (decyzja 2026-12-01): automatycznie „rozrachunek, nie koszt”.
 * Wartości kolumny: 1 rozrachunek, 0 domyślnie koszt, -1 ręcznie oznaczony jako koszt (automat go nie zmienia).
 */
function edokRozrachunekSync(): void {
    $rows = db_all("SELECT id, status FROM edok_documents WHERE COALESCE(rozrachunek,0) = 0 AND COALESCE(kierunek,'wydatek') <> 'przychod'
                      AND (typ_dokumentu = 'podatek_us' OR UPPER(title) LIKE '%PIT4R%' OR UPPER(title) LIKE '%PIT-4R%')");
    foreach ($rows as $d) {
        db_exec("UPDATE edok_documents SET rozrachunek = 1 WHERE id = ?", [(int)$d['id']]);
        edok_log((int)$d['id'], 'edit', 'dekretacja', $d['status'], $d['status'], 'Oznaczono automatycznie: rozrachunek, nie koszt (zaliczka PIT-4R jest składową rachunków; dekretacja wynika z rachunków).');
    }
}

/** Przełącza „rozrachunek, nie koszt” (wpis w historii). Zwraca nowy stan. */
function edokRozrachunekToggle(int $docId, bool $on): bool {
    edokPodzialMigrate();
    $d = db_one("SELECT id, status, rozrachunek FROM edok_documents WHERE id = ?", [$docId]);
    if (!$d || ((int)$d['rozrachunek'] === 1) === $on) return (int)($d['rozrachunek'] ?? 0) === 1;
    db_exec("UPDATE edok_documents SET rozrachunek = ?, updated_at = datetime('now') WHERE id = ?", [$on ? 1 : -1, $docId]);
    edok_log($docId, 'edit', 'dekretacja', $d['status'], $d['status'], $on ? 'Oznaczono: rozrachunek, nie koszt (nie wchodzi do kosztów w zestawieniach i rozliczeniach).' : 'Cofnięto oznaczenie „rozrachunek, nie koszt”.');
    return $on;
}

/** Części podziału dokumentu (pusta lista = bez podziału). */
function edokPodzialGet(int $docId): array {
    edokPodzialMigrate();
    return db_all("SELECT rodzaj, projekt, kwota FROM edok_podzial WHERE doc_id = ? ORDER BY kwota DESC, id", [$docId]);
}

/** Podział wielu dokumentów naraz: doc_id => części. */
function edokPodzialMany(array $ids): array {
    edokPodzialMigrate();
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $out = [];
    foreach (db_all("SELECT doc_id, rodzaj, projekt, kwota FROM edok_podzial WHERE doc_id IN (" . implode(',', $ids) . ") ORDER BY kwota DESC, id") as $r) $out[(int)$r['doc_id']][] = $r;
    return $out;
}

/** Czy w tej chwili można zmienić dekretację (i podział) dokumentu; [bool, czy potrzebny PIN]. */
function edokPodzialMozna(array $doc): array {
    $dek = $doc['steps']['dekretacja']['status'] ?? null;
    if ($dek === null && !isset($doc['steps'])) {
        $s = db_one("SELECT status FROM edok_steps WHERE doc_id = ? AND step_key = 'dekretacja'", [(int)$doc['id']]);
        $dek = $s['status'] ?? null;
    }
    $decided = in_array($dek, ['ok', 'uwagi', 'odrzucono'], true);
    if (in_array($doc['status'] ?? '', ['odrzucony', 'wycofany'], true)) return [false, false];
    if (!$decided && ($doc['status'] ?? '') !== 'zaakceptowany') return [true, false];
    if (trim((string)($doc['rodzaj_dzialalnosci'] ?? '')) === '') return [true, ($doc['status'] ?? '') === 'zaakceptowany'];
    return [false, false];
}

/**
 * Wiersze z formularza: dzialanie[] („rodzaj|projekt”) i kwota[] → lista części (puste wiersze pomija).
 * @return array{0: list<array{rodzaj:string,projekt:string,kwota:float}>, 1: ?string}
 */
function edokPodzialFromPost(array $dz, array $kw, float $brutto): array {
    $rows = [];
    foreach ($dz as $i => $v) {
        $v = trim((string)$v);
        $k = trim((string)($kw[$i] ?? ''));
        if ($v === '' && $k === '') continue;
        [$r, $p] = array_pad(explode('|', $v, 2), 2, '');
        if (!isset(EDOK_RODZAJ_DZIALALNOSCI[$r]) && $r !== 'rozrachunek') return [[], 'Wybierz działanie w każdym wierszu podziału.'];
        if ($r === 'projekt' && trim($p) === '') return [[], 'Przy projekcie wybierz zadanie publiczne albo projekt.'];
        $kwota = $k === '' ? null : round((float)str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $k), 2);
        $rows[] = ['rodzaj' => $r, 'projekt' => trim($p), 'kwota' => $kwota];
    }
    if (!$rows) return [[], 'Wybierz działanie.'];
    // Jedna pusta kwota = reszta do brutto.
    $puste = array_keys(array_filter($rows, fn($r) => $r['kwota'] === null));
    if (count($puste) > 1) return [[], 'Wpisz kwoty we wszystkich wierszach poza jednym (ten dostanie resztę).'];
    $suma = array_sum(array_map(fn($r) => (float)$r['kwota'], $rows));
    if ($puste) $rows[$puste[0]]['kwota'] = round($brutto - $suma, 2);
    // Scal powtórzone działania.
    $m = [];
    foreach ($rows as $r) { $key = $r['rodzaj'] . '|' . mb_strtolower($r['projekt']); $m[$key] ??= ['rodzaj' => $r['rodzaj'], 'projekt' => $r['projekt'], 'kwota' => 0.0]; $m[$key]['kwota'] += (float)$r['kwota']; }
    $rows = array_values($m);
    foreach ($rows as $r) if (abs($r['kwota']) < 0.005 || ($brutto >= 0 && $r['kwota'] < 0)) return [[], 'Każda część podziału musi mieć kwotę większą od zera.'];
    $suma = round(array_sum(array_column($rows, 'kwota')), 2);
    if (abs($suma - round($brutto, 2)) >= 0.01) return [[], 'Suma części (' . number_format($suma, 2, ',', ' ') . ') musi być równa kwocie brutto (' . number_format($brutto, 2, ',', ' ') . ').'];
    usort($rows, fn($a, $b) => $b['kwota'] <=> $a['kwota']);
    return [$rows, null];
}

/**
 * Zapis dekretacji z podziałem (jedna część = zwykła dekretacja bez podziału). Sprawdza uprawnienie do zmiany
 * i PIN przy dokumencie zaakceptowanym. Zwraca komunikat błędu albo null.
 */
function edokPodzialSave(int $docId, array $rows, int $uid, string $pin = '', bool $sprawdzBlokade = true): ?string {
    edokPodzialMigrate();
    $doc = edok_get($docId);
    if (!$doc) return 'Nie ma takiego dokumentu.';
    if ($sprawdzBlokade) {
        [$ok, $needPin] = edokPodzialMozna($doc);
        if (!$ok) return 'Dekretacja jest zatwierdzona, nie można jej już zmienić. Koszt przeniesiesz przyciskiem „Przenieś koszt”.';
        if ($needPin) {
            require_once dirname(__DIR__, 2) . '/edok_przeniesienia/logic/edokPrzeniesienia.php';
            if ($err = edokPrzCheckPin($uid, $pin, $docId)) return $err;
        }
    }
    // Główna dekretacja = największa część kosztowa; część „rozrachunek” (składowa rachunków) nie jest działaniem.
    $koszt = array_values(array_filter($rows, fn($r) => $r['rodzaj'] !== 'rozrachunek'));
    $glowna = $koszt[0] ?? ['rodzaj' => '', 'projekt' => ''];
    db_exec("UPDATE edok_documents SET rodzaj_dzialalnosci = ?, projekt = ?, updated_at = datetime('now') WHERE id = ?", [$glowna['rodzaj'], $glowna['projekt'], $docId]);
    if (!$koszt) db_exec("UPDATE edok_documents SET rozrachunek = 1 WHERE id = ?", [$docId]);
    db_exec("DELETE FROM edok_podzial WHERE doc_id = ?", [$docId]);
    if (count($rows) > 1) {
        foreach ($rows as $r) db_insert('edok_podzial', ['doc_id' => $docId, 'rodzaj' => $r['rodzaj'], 'projekt' => $r['projekt'], 'kwota' => $r['kwota'], 'created_at' => date('Y-m-d H:i:s')]);
    }
    $opis = implode('; ', array_map(fn($r) => edok_transfer_label_klasyfikacja($r['rodzaj'], $r['projekt']) . (count($rows) > 1 ? ': ' . number_format((float)$r['kwota'], 2, ',', ' ') : ''), $rows));
    edok_log($docId, 'edit', 'dekretacja', $doc['status'], $doc['status'], (count($rows) > 1 ? 'Dekretacja z podziałem na ' . count($rows) . ' działania: ' : 'Dekretacja: ') . $opis
        . ($doc['status'] === 'zaakceptowany' ? ' (uzupełnienie potwierdzone PIN-em).' : '.'));
    return null;
}

/** Usunięcie podziału (gdy dekretacja zmienia się zwykłą edycją na jedno działanie). */
function edokPodzialClear(int $docId): void {
    edokPodzialMigrate();
    db_exec("DELETE FROM edok_podzial WHERE doc_id = ?", [$docId]);
}

/**
 * Widżet podziału: wiersze „działanie + kwota”, „Dodaj działanie”, licznik reszty. Pola: {$name}[] i {$name}_kwota[].
 * $rows — bieżące części (albo jedna z dekretacji), $brutto — kwota dokumentu, $sug — wartość „rodzaj|projekt” do podpowiedzi.
 */
function edokPodzialWidget(string $id, float $brutto, array $rows, string $name = 'dzialanie', string $sug = ''): string {
    require_once dirname(__DIR__, 2) . '/edok_dzialania/logic/edokDzialania.php';
    $opts = edokDzAll();
    $grupy = ['nieodplatna', 'odplatna', 'pozostala', 'projekt'];
    $sel = function (string $v) use ($opts, $grupy, $name): string {
        $h = '<select class="form-select form-select-sm epd-dz" name="' . h($name) . '[]" aria-label="Rodzaj i działanie"><option value="">wybierz rodzaj i działanie</option>';
        foreach ($grupy as $g) {
            if (!isset(EDOK_RODZAJ_DZIALALNOSCI[$g])) continue;
            $h .= '<optgroup label="' . h($g === 'projekt' ? 'Zadania publiczne / projekty' : EDOK_RODZAJ_DZIALALNOSCI[$g]) . '">';
            if ($g !== 'projekt') $h .= '<option value="' . h($g) . '|"' . ($v === $g . '|' ? ' selected' : '') . '>' . h(EDOK_RODZAJ_DZIALALNOSCI[$g]) . ' (bez subkategorii)</option>';
            foreach ($opts as $o) if ($o['rodzaj'] === $g) { $ov = $g . '|' . $o['nazwa']; $h .= '<option value="' . h($ov) . '"' . (mb_strtolower($v) === mb_strtolower($ov) ? ' selected' : '') . '>' . h($o['kod'] . ' ' . $o['nazwa']) . '</option>'; }
            $h .= '</optgroup>';
        }
        $h .= '<optgroup label="Rozrachunek"><option value="rozrachunek|"' . ($v === 'rozrachunek|' ? ' selected' : '') . '>Rozrachunek: składowa rachunków (nie koszt)</option></optgroup>';
        return $h . '</select>';
    };
    if (!$rows) $rows = [['rodzaj' => '', 'projekt' => '', 'kwota' => null]];
    $one = count($rows) === 1;
    $h = '<div class="epd" id="' . h($id) . '" data-brutto="' . h((string)round($brutto, 2)) . '">';
    foreach ($rows as $i => $r) {
        $v = $r['rodzaj'] !== '' ? $r['rodzaj'] . '|' . $r['projekt'] : ($i === 0 ? $sug : '');
        $h .= '<div class="epd-row d-flex gap-1 mb-1 align-items-center">' . $sel($v)
            . '<input type="text" class="form-control form-control-sm epd-kw font-monospace text-end" name="' . h($name) . '_kwota[]" inputmode="decimal" style="width:8rem' . ($one ? ';display:none' : '') . '" aria-label="Kwota części" placeholder="reszta" value="' . ($one || $r['kwota'] === null ? '' : h(number_format((float)$r['kwota'], 2, ',', ''))) . '">'
            . '<button type="button" class="btn btn-sm btn-link text-danger p-0 epd-del" aria-label="Usuń wiersz podziału"' . ($one ? ' hidden' : '') . '><i class="bi bi-x-lg" aria-hidden="true"></i></button></div>';
    }
    $h .= '<div class="d-flex gap-2 align-items-center small"><button type="button" class="btn btn-sm btn-link p-0 epd-add"><i class="bi bi-plus-lg" aria-hidden="true"></i> Podziel kwotę na kolejne działanie</button>'
        . '<span class="epd-rest text-muted" aria-live="polite"></span></div></div>';
    static $js = false;
    if (!$js) {
        $js = true;
        $h .= <<<'HTML'
<script>
(function () {
  function fmt(v) { return v.toLocaleString('pl-PL', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function num(s) { s = (s || '').replace(/\s| /g, '').replace(',', '.'); return s === '' ? null : parseFloat(s); }
  function sync(w) {
    var rows = w.querySelectorAll('.epd-row'), multi = rows.length > 1, brutto = parseFloat(w.dataset.brutto || '0'), sum = 0, empty = 0;
    rows.forEach(function (r) { var k = r.querySelector('.epd-kw'); k.style.display = multi ? '' : 'none'; r.querySelector('.epd-del').hidden = !multi; var n = num(k.value); if (n === null) empty++; else sum += n; });
    var rest = w.querySelector('.epd-rest');
    if (!multi) { rest.textContent = ''; return; }
    var left = Math.round((brutto - sum) * 100) / 100;
    rest.textContent = empty ? 'Wiersz bez kwoty dostanie resztę: ' + fmt(left) + ' zł' : (Math.abs(left) < 0.005 ? 'Suma zgodna z kwotą brutto.' : 'Do rozdzielenia zostało: ' + fmt(left) + ' zł');
    rest.className = 'epd-rest ' + (!empty && Math.abs(left) >= 0.005 ? 'text-danger fw-semibold' : 'text-muted');
  }
  document.addEventListener('click', function (e) {
    var add = e.target.closest('.epd-add'), del = e.target.closest('.epd-del');
    if (add) { var w = add.closest('.epd'), rows = w.querySelectorAll('.epd-row'), last = rows[rows.length - 1], c = last.cloneNode(true);
      c.querySelector('select').value = ''; c.querySelector('.epd-kw').value = ''; last.after(c); sync(w); c.querySelector('select').focus(); }
    if (del) { var w2 = del.closest('.epd'); del.closest('.epd-row').remove(); sync(w2); }
  });
  document.addEventListener('input', function (e) { var w = e.target.closest && e.target.closest('.epd'); if (w) sync(w); });
  document.addEventListener('DOMContentLoaded', function () { document.querySelectorAll('.epd').forEach(sync); });
  window.edokPodzialSync = sync;
})();
</script>
HTML;
    }
    return $h;
}

/** Okres RRRR-MM dokumentu ZUS / US: pole okres albo „10/2026”, „2026-10” w tytule lub opisie. */
function edokPodzialOkres(array $doc): string {
    if (preg_match('/^\d{4}-\d{2}$/', (string)($doc['okres'] ?? ''))) return (string)$doc['okres'];
    $t = (string)($doc['title'] ?? '') . ' ' . (string)($doc['description'] ?? '');
    if (preg_match('/\b(0[1-9]|1[0-2])[\/.\-](20\d{2})\b/', $t, $m)) return $m[2] . '-' . $m[1];
    if (preg_match('/\b(20\d{2})-(0[1-9]|1[0-2])\b/', $t, $m)) return $m[1] . '-' . $m[2];
    return '';
}

/** Czy dokument to przelew składek ZUS albo podatku do US: 'zus' | 'pit' | ''. */
function edokPodzialZusUsRodzaj(array $doc): string {
    $typ = (string)($doc['typ_dokumentu'] ?? '');
    $t = mb_strtoupper((string)($doc['title'] ?? '') . ' ' . (string)($doc['kontrahent_nazwa'] ?? ''));
    if ($typ === 'skladki_zus' || preg_match('/\bZUS\b|ZAK[LŁ]AD UBEZPIECZE/u', $t)) return 'zus';
    if ($typ === 'podatek_us' || preg_match('/PIT-?4R|URZ[AĄ]D SKARBOW/u', $t)) return 'pit';
    return '';
}

/**
 * Podział ZUS / PIT według „deklaracji”: składka ZUS albo zaliczka PIT każdego rachunku z okresu (edok_zus_us_oczekiwane)
 * trafia do działania, na które zadekretowano ten rachunek w EdEK (po numerze rachunku albo pozycji listy płac);
 * kwoty przeliczone proporcjonalnie do kwoty przelewu. Rachunki bez dekretacji pomijane (podane w opisie).
 * @return array{rows: list<array{rodzaj:string,projekt:string,kwota:float}>, why: string}|null
 */
function edokPodzialZusUs(array $doc): ?array {
    $co = edokPodzialZusUsRodzaj($doc);
    $okres = edokPodzialOkres($doc);
    if ($co === '' || $okres === '') return null;
    $exp = edok_zus_us_oczekiwane($okres);
    if (!$exp['pozycje']) return null;
    require_once dirname(__DIR__, 2) . '/edok_przeniesienia/logic/edokPrzeniesienia.php';
    $w = []; $bez = 0; $n = 0; $prac = 0.0;
    $st = function_exists('edok_zus_us_stawki') ? edok_zus_us_stawki() : ['org_zus' => 0];
    foreach ($exp['pozycje'] as $p) {
        $waga = (float)$p[$co];
        if ($waga <= 0) continue;
        if ($co === 'zus') {   // składka Fundacji (koszt) i pracownika (składowa rachunku — rozrachunek)
            $fund = round((float)$p['brutto'] * (float)$st['org_zus'], 2);
            $prac += max(0.0, $waga - $fund);
            $waga = $fund;
            if ($waga <= 0) continue;
        }
        $d = db_one("SELECT * FROM edok_documents WHERE nr_faktury = ? AND status NOT IN ('odrzucony','wycofany') ORDER BY id DESC LIMIT 1", [$p['rachunek']]);
        if (!$d) { try { $wy = db_one("SELECT doc_id FROM edok_wyplaty WHERE rachunek = ? ORDER BY id DESC LIMIT 1", [$p['rachunek']]); if ($wy) $d = db_one("SELECT * FROM edok_documents WHERE id = ? AND status NOT IN ('odrzucony','wycofany')", [(int)$wy['doc_id']]); } catch (\Throwable $e) {} }
        $alok = $d ? edokPrzAlokacja($d) : [];
        $tot = array_sum(array_filter($alok, fn($v, $k) => $k !== '|', ARRAY_FILTER_USE_BOTH));
        if (!$d || $tot <= 0) { $bez++; continue; }
        $n++;
        foreach ($alok as $k => $v) if ($k !== '|' && $v > 0) $w[$k] = ($w[$k] ?? 0) + $waga * $v / $tot;
    }
    if ($prac > 0) $w['rozrachunek|'] = $prac;
    if (!$w) return null;
    $brutto = abs(_edok_kwota_float((string)($doc['kwota_brutto'] ?? '0')));
    $suma = array_sum($w);
    arsort($w);
    $rows = [];
    foreach ($w as $k => $v) { [$r, $pr] = edokPrzSplitKey($k); $rows[] = ['rodzaj' => $r, 'projekt' => $pr, 'kwota' => $brutto > 0 ? round($brutto * $v / $suma, 2) : null]; }
    if ($brutto > 0) { $diff = round($brutto - array_sum(array_column($rows, 'kwota')), 2); $rows[0]['kwota'] = round($rows[0]['kwota'] + $diff, 2); }
    $why = 'według ' . ($co === 'zus' ? 'składek ZUS (część Fundacji: koszt wg dekretacji rachunków; część pracownika: rozrachunek)' : 'zaliczek PIT') . ' z ' . $n . ' rachunków za ' . edok_okres_label($okres) . ($bez ? '; ' . $bez . ' rachunków bez dekretacji pominięto' : '');
    return ['rows' => $rows, 'why' => $why];
}

/**
 * Reklasyfikacja (wyjątek, tylko administrator): zmiana działań dokumentu mimo zatwierdzonej dekretacji albo akceptacji.
 * Wymaga powodu (min. 10 znaków) i PIN-u EdEK. Zapis w historii jako „reklasyfikacja” (widać ją na wydruku karty).
 */
function edokPodzialReklasyfikacja(int $docId, array $rows, int $uid, string $pin, string $powod): ?string {
    if (!is_admin()) return 'Reklasyfikację wykonuje tylko administrator.';
    $powod = mb_substr(trim($powod), 0, 1000);
    if (mb_strlen($powod) < 10) return 'Wpisz powód reklasyfikacji (co najmniej 10 znaków).';
    $doc = edok_get($docId);
    if (!$doc) return 'Nie ma takiego dokumentu.';
    if (in_array($doc['status'], ['odrzucony', 'wycofany'], true)) return 'Dokument odrzucony albo wycofany nie podlega reklasyfikacji.';
    require_once dirname(__DIR__, 2) . '/edok_przeniesienia/logic/edokPrzeniesienia.php';
    if ($err = edokPrzCheckPin($uid, $pin, $docId)) return $err;
    $przed = edokPodzialGet($docId);
    $opisPrzed = $przed ? implode('; ', array_map(fn($r) => edok_transfer_label_klasyfikacja($r['rodzaj'], $r['projekt']) . ': ' . number_format((float)$r['kwota'], 2, ',', ' '), $przed))
                        : edok_transfer_label_klasyfikacja((string)$doc['rodzaj_dzialalnosci'], (string)$doc['projekt']);
    if ($err = edokPodzialSave($docId, $rows, $uid, '', false)) return $err;
    $opisPo = implode('; ', array_map(fn($r) => edok_transfer_label_klasyfikacja($r['rodzaj'], $r['projekt']) . (count($rows) > 1 ? ': ' . number_format((float)$r['kwota'], 2, ',', ' ') : ''), $rows));
    edok_log($docId, 'reklasyfikacja', 'dekretacja', $doc['status'], $doc['status'], 'REKLASYFIKACJA (wyjątek, administrator, PIN): ' . $opisPrzed . ' → ' . $opisPo . '. Powód: ' . $powod);
    try { require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php'; audit_log('edok.reklasyfikacja', ['doc' => $doc['number'], 'powod' => $powod]); } catch (\Throwable $e) {}
    return null;
}

/**
 * Rachunki z okresu, których dotyczy przelew ZUS / PIT (rozrachunek do wystawionych rachunków):
 * [rachunek, osoba, kwota składki albo zaliczki, doc_id i numer dokumentu EdEK albo null]. Pusta lista, gdy to nie ZUS/US.
 */
function edokRozrachunekRachunki(array $doc): array {
    $co = edokPodzialZusUsRodzaj($doc);
    $okres = edokPodzialOkres($doc);
    if ($co === '' || $okres === '') return [];
    $out = [];
    foreach (edok_zus_us_oczekiwane($okres)['pozycje'] as $p) {
        if ((float)$p[$co] <= 0) continue;
        $d = db_one("SELECT id, number FROM edok_documents WHERE nr_faktury = ? AND status NOT IN ('odrzucony','wycofany') ORDER BY id DESC LIMIT 1", [$p['rachunek']]);
        $out[] = ['rachunek' => $p['rachunek'], 'osoba' => $p['osoba'], 'kwota' => (float)$p[$co], 'doc_id' => $d ? (int)$d['id'] : null, 'number' => $d['number'] ?? null];
    }
    return $out;
}

/** HTML listy rachunków rozrachunku (karta dokumentu i wydruk). */
function edokRozrachunekHtml(array $doc, bool $linki = true): string {
    $r = edokRozrachunekRachunki($doc);
    if (!$r) return '';
    $co = edokPodzialZusUsRodzaj($doc) === 'zus' ? 'składka ZUS' : 'zaliczka PIT';
    $suma = array_sum(array_column($r, 'kwota'));
    $h = '<div class="small"><strong>Rozrachunek do rachunków za ' . h(edok_okres_label(edokPodzialOkres($doc))) . '</strong> (' . $co . ', wyliczenie z rachunków: ' . number_format($suma, 2, ',', ' ') . ' zł'
       . (abs($suma - abs(_edok_kwota_float((string)$doc['kwota_brutto']))) >= 0.01 ? '; przelew: ' . h($doc['kwota_brutto']) . ' zł' : '') . ')<ul class="mb-0 ps-3">';
    foreach ($r as $x) {
        $nr = $x['number'] && $linki ? '<a href="' . h(rtrim(APP_URL, '/') . '/edok/view.php?id=' . $x['doc_id']) . '">' . h($x['number']) . '</a>' : h($x['number'] ?? 'brak w EdEK');
        $h .= '<li>' . h($x['rachunek']) . ' · ' . h($x['osoba']) . ' · ' . number_format($x['kwota'], 2, ',', ' ') . ' zł · ' . $nr . '</li>';
    }
    return $h . '</ul></div>';
}

/**
 * Masowa reklasyfikacja (administrator, wyjątek): każdy zaznaczony dokument dostaje jedno działanie na całą kwotę.
 * Jeden PIN (pierwszy dokument otwiera sesję PIN, kolejne idą w niej). Wynik w formacie akcji zbiorczych.
 * @return array{error: ?string, done: list<string>, skipped: list<array{label:string,title:string,reason:string}>}
 */
function edokPodzialReklasyfikacjaMasowa(array $ids, string $dzialanie, int $uid, string $pin, string $powod): array {
    $res = ['error' => null, 'done' => [], 'skipped' => []];
    if (!is_admin()) { $res['error'] = 'Reklasyfikację wykonuje tylko administrator.'; return $res; }
    [$r, $p] = array_pad(explode('|', $dzialanie, 2), 2, '');
    if (!isset(EDOK_RODZAJ_DZIALALNOSCI[$r])) { $res['error'] = 'Wybierz działanie.'; return $res; }
    if ($r === 'projekt' && trim($p) === '') { $res['error'] = 'Przy projekcie wybierz zadanie publiczne albo projekt.'; return $res; }
    if (mb_strlen(trim($powod)) < 10) { $res['error'] = 'Wpisz powód reklasyfikacji (co najmniej 10 znaków).'; return $res; }
    $docs = $ids ? db_all("SELECT * FROM edok_documents WHERE id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY number") : [];
    $pinOk = false;
    foreach ($docs as $d) {
        $line = ['label' => (string)$d['number'], 'title' => (string)($d['kontrahent_nazwa'] ?: $d['title'])];
        if (in_array($d['status'], ['odrzucony', 'wycofany'], true)) { $res['skipped'][] = $line + ['reason' => 'dokument ' . ($d['status'] === 'odrzucony' ? 'odrzucony' : 'wycofany')]; continue; }
        $brutto = _edok_kwota_float((string)$d['kwota_brutto']);
        if (abs($brutto) < 0.005) { $res['skipped'][] = $line + ['reason' => 'dokument bez kwoty']; continue; }
        if ($d['rodzaj_dzialalnosci'] === $r && trim((string)$d['projekt']) === trim($p) && !edokPodzialGet((int)$d['id'])) { $res['skipped'][] = $line + ['reason' => 'ma już to działanie']; continue; }
        $err = edokPodzialReklasyfikacja((int)$d['id'], [['rodzaj' => $r, 'projekt' => trim($p), 'kwota' => $brutto]], $uid, $pinOk ? '' : $pin, $powod);
        if ($err !== null) {
            if (!$pinOk && edok_pin_session_until($uid) <= 0) { $res['error'] = $err; return $res; }   // błędny PIN — nic dalej
            $res['skipped'][] = $line + ['reason' => $err]; continue;
        }
        $pinOk = true;
        $res['done'][] = $d['number'] . ' ' . $line['title'] . ' → ' . edok_transfer_label_klasyfikacja($r, trim($p));
    }
    return $res;
}
