<?php
/**
 * modules/edok_dzialania/logic/edokDzialania.php — słownik działań EODoK z kodem (polecenie 2026-11-30 „zepnij dekretację
 * per odpłatna / projekt / ID”). Działanie: kod (O-001 odpłatna, N-001 nieodpłatna, P-001 projekt), nazwa, rodzaj, opcjonalnie umowa.
 *
 * Zgodność: dokumenty dalej trzymają nazwę działania w edok_documents.projekt (i rodzaj w rodzaj_dzialalnosci), więc raporty,
 * przeniesienia i importy działają bez zmian. Słownik pilnuje jednej nazwy na działanie: w formularzach wybiera się z listy
 * (includes/edokUiModals.php → edokDzialaniaPickerHtml), a scalenie dwóch działań przepina nazwę we wszystkich dokumentach
 * i przeniesieniach (z wpisem w historii każdego dokumentu). Etykiety w raportach mają kod: „P-001 Forum Dostępności”.
 */

const EDOK_DZ_PREFIX = ['odplatna' => 'O', 'nieodplatna' => 'N', 'pozostala' => 'R', 'projekt' => 'P'];

/**
 * Struktura z UEPIK NGO (zrzut 2026-11-30): subkategorie kategorii systemowych i zadania publiczne.
 * [rodzaj, nazwa, kod ('' = nadany automatycznie), numer umowy, realizacja od, do, status].
 */
const EDOK_DZ_UEPIK = [
    ['nieodplatna', 'Szkolenia tyfloinformatyka osoby fizyczne', '', '', '', '', ''],
    ['nieodplatna', 'Darowizny', '', '', '', '', ''],
    ['nieodplatna', 'Zakup materiałów edukacyjnych + licencje', '', '', '', '', ''],
    ['odplatna', 'Szkolenia tyfloinformatyka PFRON', '', '', '', '', ''],
    ['odplatna', 'Zajęcia Angielski Maciej Krynicki - subkonto', '', '', '', '', ''],
    ['odplatna', 'Zakup materiałów edukacyjnych + licencje', '', '', '', '', ''],
    ['odplatna', 'Ziemowit Gil - szkolenia dla KraFOS', '', '', '', '', ''],
    ['odplatna', 'Wsparcie technologiczne innych NGO', '', '', '', '', ''],
    ['projekt', 'Akademia Dostępności w NGO', '19A-GMK-ADNGO-1', 'W/I/763/SZ/471/2026', '2026-04-01', '2026-06-26', 'zakonczony'],
    ['projekt', 'FEER na Forum Dostępności 2026 (NIW PROO5)', '', '497/PROO/5/2026', '2026-11-05', '2026-11-26', 'zakonczony'],
];
const EDOK_DZ_STATUS = ['realizowany' => 'W realizacji', 'zakonczony' => 'Zakończony', 'planowany' => 'Planowany'];

function edokDzMigrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS edok_dzialania (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        kod           TEXT    NOT NULL UNIQUE,
        nazwa         TEXT    NOT NULL,
        rodzaj        TEXT    NOT NULL DEFAULT 'projekt',
        numer_umowy   TEXT    NOT NULL DEFAULT '',
        data_od       TEXT    NOT NULL DEFAULT '',
        data_do       TEXT    NOT NULL DEFAULT '',
        status        TEXT    NOT NULL DEFAULT '',
        contract_type TEXT,
        contract_id   INTEGER,
        opis          TEXT    NOT NULL DEFAULT '',
        aktywne       INTEGER NOT NULL DEFAULT 1,
        created_at    TEXT    NOT NULL DEFAULT '',
        updated_at    TEXT    NOT NULL DEFAULT ''
    )");
    // Pierwsze uruchomienie: struktura z UEPIK NGO. Nazw z dokumentów nie dopisujemy same — są w „Spoza słownika” do przypięcia.
    if (!(int)(db_one("SELECT COUNT(*) n FROM edok_dzialania")['n'] ?? 0)) {
        foreach (EDOK_DZ_UEPIK as [$r, $n, $k, $um, $od, $do, $st]) edokDzCreate($r, $n, $k, null, null, '', $um, $od, $do, $st);
    }
}

/** Następny wolny kod dla rodzaju (O-001, N-001, P-001…). */
function edokDzNextKod(string $rodzaj): string {
    $pre = EDOK_DZ_PREFIX[$rodzaj] ?? 'P';
    $max = 0;
    foreach (db_all("SELECT kod FROM edok_dzialania WHERE kod LIKE ?", [$pre . '-%']) as $r) $max = max($max, (int)substr($r['kod'], 2));
    return sprintf('%s-%03d', $pre, $max + 1);
}

function edokDzCreate(string $rodzaj, string $nazwa, string $kod = '', ?string $ctype = null, ?int $cid = null, string $opis = '',
                      string $umowa = '', string $od = '', string $do = '', string $status = ''): int {
    $kod = trim($kod) !== '' ? mb_strtoupper(trim($kod)) : edokDzNextKod($rodzaj);
    edokDzByName('', '', true);
    return (int)db_insert('edok_dzialania', ['kod' => $kod, 'nazwa' => trim($nazwa), 'rodzaj' => $rodzaj, 'numer_umowy' => $umowa, 'data_od' => $od, 'data_do' => $do,
        'status' => $status, 'contract_type' => $ctype ?: null, 'contract_id' => $cid ?: null, 'opis' => $opis, 'aktywne' => 1,
        'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
}

/**
 * Działanie po nazwie i rodzaju (bez rozróżniania wielkości liter). Ta sama nazwa może być w dwóch rodzajach
 * (np. „Zakup materiałów edukacyjnych + licencje” w odpłatnej i nieodpłatnej). Bez rodzaju — pierwsze pasujące.
 */
function edokDzByName(string $nazwa, string $rodzaj = '', bool $reset = false): ?array {
    static $rows = null;
    if ($reset) { $rows = null; return null; }
    $k = mb_strtolower(trim($nazwa));
    if ($k === '') return null;
    if ($rows === null) { edokDzMigrate(); $rows = db_all("SELECT * FROM edok_dzialania ORDER BY id"); }
    $any = null;
    foreach ($rows as $d) {
        if (mb_strtolower(trim($d['nazwa'])) !== $k) continue;
        if ($rodzaj === '' || $d['rodzaj'] === $rodzaj) return $d;
        $any ??= $d;
    }
    return $rodzaj === '' ? $any : null;
}

/** Wszystkie działania (domyślnie aktywne), po rodzaju i kodzie. */
function edokDzAll(bool $zNieaktywnymi = false): array {
    edokDzMigrate();
    return db_all("SELECT * FROM edok_dzialania" . ($zNieaktywnymi ? '' : " WHERE aktywne = 1") . " ORDER BY CASE rodzaj WHEN 'nieodplatna' THEN 0 WHEN 'odplatna' THEN 1 WHEN 'pozostala' THEN 2 ELSE 3 END, kod");
}

/** Etykieta z kodem, np. „P-001 Forum Dostępności”; bez słownika sama nazwa. */
function edokDzLabel(string $nazwa, string $rodzaj = ''): string {
    $d = edokDzByName($nazwa, $rodzaj) ?? edokDzByName($nazwa);
    return $d ? $d['kod'] . ' ' . $d['nazwa'] : trim($nazwa);
}

/** Liczba dokumentów i przeniesień z daną nazwą działania. */
function edokDzUsage(string $nazwa): int {
    $n = (int)(db_one("SELECT COUNT(*) n FROM edok_documents WHERE LOWER(TRIM(projekt)) = LOWER(TRIM(?))", [$nazwa])['n'] ?? 0);
    try { $n += (int)(db_one("SELECT COUNT(*) n FROM edok_przeniesienia WHERE LOWER(TRIM(projekt_z)) = LOWER(TRIM(?)) OR LOWER(TRIM(projekt_do)) = LOWER(TRIM(?))", [$nazwa, $nazwa])['n'] ?? 0); } catch (\Throwable $e) {}
    return $n;
}

/** Nazwy projektów z dokumentów, których nie ma w słowniku (do dopisania albo scalenia). */
function edokDzSpoza(): array {
    edokDzMigrate();
    $out = [];
    foreach (db_all("SELECT rodzaj_dzialalnosci r, TRIM(projekt) p, COUNT(*) n FROM edok_documents WHERE TRIM(projekt) <> '' GROUP BY 1, 2") as $r) {
        if (!edokDzByName($r['p'], (string)$r['r'])) $out[] = ['rodzaj' => $r['r'] ?: '', 'nazwa' => $r['p'], 'n' => (int)$r['n']];
    }
    return $out;
}

/**
 * Przepięcie nazwy działania w dokumentach i przeniesieniach ($stara → $nowa), z wpisem w historii każdego dokumentu.
 * Używane przy zmianie nazwy i scalaniu. Rodzaj działalności dokumentu ustawia na $rodzaj (działanie należy do jednego rodzaju).
 */
function edokDzRelink(string $stara, string $nowa, string $rodzaj, string $powod, ?string $staryRodzaj = null): int {
    require_once dirname(__DIR__, 3) . '/includes/edok.php';
    $docs = db_all("SELECT id, status, rodzaj_dzialalnosci FROM edok_documents WHERE LOWER(TRIM(projekt)) = LOWER(TRIM(?))"
        . ($staryRodzaj !== null ? " AND COALESCE(rodzaj_dzialalnosci,'') = ?" : ''), $staryRodzaj !== null ? [$stara, $staryRodzaj] : [$stara]);
    foreach ($docs as $d) {
        db_exec("UPDATE edok_documents SET projekt = ?, rodzaj_dzialalnosci = ?, updated_at = datetime('now') WHERE id = ?", [$nowa, $rodzaj, (int)$d['id']]);
        edok_log((int)$d['id'], 'edit', '', $d['status'], $d['status'], 'Słownik działań: ' . $powod . ' „' . $stara . '” → „' . $nowa . '”'
            . ($d['rodzaj_dzialalnosci'] !== $rodzaj ? ', rodzaj działalności: ' . (EDOK_RODZAJ_DZIALALNOSCI[$rodzaj] ?? $rodzaj) : '') . '.');
    }
    try {
        $rz = $staryRodzaj !== null ? " AND rodzaj_z = " . db()->quote($staryRodzaj) : '';
        $rd = $staryRodzaj !== null ? " AND rodzaj_do = " . db()->quote($staryRodzaj) : '';
        db_exec("UPDATE edok_przeniesienia SET projekt_z = ?, rodzaj_z = ? WHERE LOWER(TRIM(projekt_z)) = LOWER(TRIM(?))" . $rz, [$nowa, $rodzaj, $stara]);
        db_exec("UPDATE edok_przeniesienia SET projekt_do = ?, rodzaj_do = ? WHERE LOWER(TRIM(projekt_do)) = LOWER(TRIM(?))" . $rd, [$nowa, $rodzaj, $stara]);
    } catch (\Throwable $e) {}
    return count($docs);
}

/** Zapis działania (nowe albo zmiana). Zwraca [id, błąd]. Zmiana nazwy lub rodzaju przepina dokumenty. */
function edokDzSave(int $id, array $in): array {
    edokDzMigrate();
    $nazwa = mb_substr(trim((string)($in['nazwa'] ?? '')), 0, 200);
    $rodzaj = (string)($in['rodzaj'] ?? '');
    $kod = mb_strtoupper(mb_substr(trim((string)($in['kod'] ?? '')), 0, 20));
    if ($nazwa === '') return [0, 'Wpisz nazwę działania.'];
    if (!isset(EDOK_DZ_PREFIX[$rodzaj])) return [0, 'Wybierz rodzaj działalności.'];
    if ($kod !== '' && !preg_match('/^[A-Z0-9][A-Z0-9\-\/._]*$/', $kod)) return [0, 'Kod może mieć litery, cyfry i znaki - / . _'];
    $inna = edokDzByName($nazwa, $rodzaj);
    if ($inna && (int)$inna['id'] !== $id) return [0, 'Działanie o tej nazwie w tym rodzaju już jest: ' . $inna['kod'] . '. Użyj scalania.'];
    $od = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['data_od'] ?? '')) ? $in['data_od'] : '';
    $do = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['data_do'] ?? '')) ? $in['data_do'] : '';
    $um = mb_substr(trim((string)($in['numer_umowy'] ?? '')), 0, 80);
    $st = isset(EDOK_DZ_STATUS[$in['status'] ?? '']) ? $in['status'] : '';
    if ($kod !== '' && ($k = db_one("SELECT id FROM edok_dzialania WHERE kod = ?", [$kod])) && (int)$k['id'] !== $id) return [0, 'Kod ' . $kod . ' jest już zajęty.'];
    $ctype = trim((string)($in['contract_type'] ?? '')) ?: null;
    $cid = (int)($in['contract_id'] ?? 0) ?: null;
    if ($id > 0) {
        $old = db_one("SELECT * FROM edok_dzialania WHERE id = ?", [$id]);
        if (!$old) return [0, 'Nie ma takiego działania.'];
        db_exec("UPDATE edok_dzialania SET kod = ?, nazwa = ?, rodzaj = ?, numer_umowy = ?, data_od = ?, data_do = ?, status = ?, contract_type = ?, contract_id = ?, opis = ?, aktywne = ?, updated_at = ? WHERE id = ?",
            [$kod ?: $old['kod'], $nazwa, $rodzaj, $um, $od, $do, $st, $ctype, $cid, mb_substr(trim((string)($in['opis'] ?? '')), 0, 500), !empty($in['aktywne']) ? 1 : 0, date('Y-m-d H:i:s'), $id]);
        edokDzByName('', '', true);
        if ($old['nazwa'] !== $nazwa || $old['rodzaj'] !== $rodzaj) edokDzRelink($old['nazwa'], $nazwa, $rodzaj, 'zmiana nazwy działania', $old['rodzaj']);
        return [$id, null];
    }
    return [edokDzCreate($rodzaj, $nazwa, $kod, $ctype, $cid, mb_substr(trim((string)($in['opis'] ?? '')), 0, 500), $um, $od, $do, $st), null];
}

/** Scalenie: działanie $fromId znika, jego dokumenty i przeniesienia dostają nazwę działania $toId. Zwraca [liczba dok., błąd]. */
function edokDzMerge(int $fromId, int $toId): array {
    edokDzMigrate();
    if ($fromId === $toId) return [0, 'Wybierz dwa różne działania.'];
    $a = db_one("SELECT * FROM edok_dzialania WHERE id = ?", [$fromId]);
    $b = db_one("SELECT * FROM edok_dzialania WHERE id = ?", [$toId]);
    if (!$a || !$b) return [0, 'Nie ma takiego działania.'];
    $n = edokDzRelink($a['nazwa'], $b['nazwa'], $b['rodzaj'], 'scalenie z ' . $b['kod'] . ',', $a['rodzaj']);
    db_exec("DELETE FROM edok_dzialania WHERE id = ?", [$fromId]);
    edokDzByName('', '', true);
    return [$n, null];
}

/**
 * Nazwa spoza słownika (z dokumentów): przypięcie do działania $toId (dokumenty dostają jego nazwę i rodzaj)
 * albo — gdy $toId = 0 — dopisanie jako nowe działanie. Zwraca [liczba dok., błąd].
 */
function edokDzResolveSpoza(string $nazwa, string $rodzaj, int $toId): array {
    edokDzMigrate();
    if ($toId > 0) {
        $b = db_one("SELECT * FROM edok_dzialania WHERE id = ?", [$toId]);
        if (!$b) return [0, 'Nie ma takiego działania.'];
        return [edokDzRelink($nazwa, $b['nazwa'], $b['rodzaj'], 'przypięcie do ' . $b['kod'] . ',', $rodzaj), null];
    }
    [, $err] = edokDzSave(0, ['nazwa' => $nazwa, 'rodzaj' => isset(EDOK_DZ_PREFIX[$rodzaj]) ? $rodzaj : 'projekt']);
    return [0, $err];
}

/**
 * Wspólny wybór działania na stronach EODoK: każde pole tekstowe projektu (name: projekt, f_projekt, bq_projekt, projekt_do, projekt_z)
 * zamienia się w listę wyboru ze słownika, zawężoną do rodzaju działalności wybranego w tym samym formularzu; wybór działania
 * ustawia też rodzaj. Wartość pola = nazwa działania, więc zapis po stronie serwera się nie zmienia.
 */
function edokDzialaniaPickerHtml(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    try { $all = edokDzAll(); } catch (\Throwable $e) { return ''; }
    $list = array_map(fn($d) => ['k' => $d['kod'], 'n' => $d['nazwa'], 'r' => $d['rodzaj']], array_filter($all, fn($d) => ($d['status'] ?? '') !== 'zakonczony' || true));
    $labels = ['projekt' => 'Zadania publiczne / projekty', 'nieodplatna' => 'Działalność nieodpłatna', 'odplatna' => 'Działalność odpłatna', 'pozostala' => 'Pozostała działalność'];
    return '<script>(function(){var DZ=' . json_encode($list, JSON_UNESCAPED_UNICODE) . ',GR=' . json_encode($labels, JSON_UNESCAPED_UNICODE) . ',ADM=' . json_encode(rtrim(APP_URL, '/') . '/modules/edok_dzialania/router.php') . ';'
        . <<<'JS'
var NAMES=['projekt','f_projekt','bq_projekt','projekt_do','projekt_z'],RODZ=['rodzaj_dzialalnosci','f_rodzaj','bq_rodzaj','rodzaj_do','rodzaj_z'];
function rodzajEl(form,name){if(!form)return null;var m=name.match(/^(f_|bq_)/),pre=m?m[1]:'';var cand=name==='projekt_do'?'rodzaj_do':(name==='projekt_z'?'rodzaj_z':(pre?pre+'rodzaj':'rodzaj_dzialalnosci'));var els=form.querySelectorAll('[name="'+cand+'"]');return els.length?els:null;}
function rodzajVal(els){if(!els)return '';for(var i=0;i<els.length;i++){var e=els[i];if(e.type==='radio'){if(e.checked)return e.value;}else return e.value;}return '';}
function setRodzaj(els,v){if(!els||!v)return;for(var i=0;i<els.length;i++){var e=els[i];if(e.type==='radio'){if(e.value===v&&!e.checked){e.checked=true;e.dispatchEvent(new Event('change',{bubbles:true}));}}else if(e.value!==v&&!e.disabled){e.value=v;e.dispatchEvent(new Event('change',{bubbles:true}));}}}
function build(inp){
  if(inp.dataset.dzDone||inp.readOnly||inp.type==='hidden')return;inp.dataset.dzDone='1';
  var sel=document.createElement('select');sel.className=(inp.className||'').replace('form-control','form-select');
  ['id','name','required','disabled'].forEach(function(a){if(inp[a])sel[a]=inp[a];});
  if(inp.getAttribute('aria-label'))sel.setAttribute('aria-label',inp.getAttribute('aria-label'));
  var cur=(inp.value||'').trim(),form=inp.form,rEls=rodzajEl(form,inp.name);
  function fill(){var r=rodzajVal(rEls),v=sel.value||cur;sel.innerHTML='';sel.add(new Option('(bez działania)',''));var found=false;
    Object.keys(GR).forEach(function(g){if(r&&r!==g)return;var og=document.createElement('optgroup');og.label=GR[g];
      DZ.filter(function(d){return d.r===g;}).forEach(function(d){var o=new Option(d.k+' '+d.n,d.n);o.dataset.r=d.r;if(!found&&d.n.toLowerCase()===v.toLowerCase()&&(!r||d.r===r)){o.selected=true;found=true;}og.appendChild(o);});
      if(og.children.length)sel.appendChild(og);});
    if(v&&!found){var o=new Option(v+' (spoza słownika)',v,true,true);sel.add(o);}
  }
  fill();inp.replaceWith(sel);
  if(rEls)for(var i=0;i<rEls.length;i++)rEls[i].addEventListener('change',function(){cur=sel.value;fill();});
  sel.addEventListener('change',function(){var o=sel.options[sel.selectedIndex];if(o&&o.dataset.r)setRodzaj(rEls,o.dataset.r);cur=sel.value;});
  var a=document.createElement('a');a.href=ADM;a.target='_blank';a.rel='noopener';a.className='small d-inline-block mt-1';a.textContent='Słownik działań';
  var hint=document.createElement('span');hint.className='visually-hidden';hint.textContent=' (otwiera się w nowej karcie)';a.appendChild(hint);
  if(!sel.nextElementSibling||!sel.nextElementSibling.classList||!sel.nextElementSibling.classList.contains('dz-adm')){a.classList.add('dz-adm');sel.after(a);}
}
function scan(root){NAMES.forEach(function(n){(root||document).querySelectorAll('input[name="'+n+'"]').forEach(build);});}
document.addEventListener('DOMContentLoaded',function(){scan();});
window.edokDzScan=scan;window.EDOK_DZ=DZ;window.EDOK_DZ_GR=GR;
})();</script>
JS;
}
