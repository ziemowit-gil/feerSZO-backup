<?php
/**
 * Kolumny raportów RODO do wyboru przed wydrukiem (?kol[]=…): wspólne dla wydruku HTML, PDF i Word.
 * typ => [klucz => [etykieta, domyślnie zaznaczona]]. Raport „dostep” (kilka tabel) nie ma wyboru kolumn.
 */
require_once __DIR__ . '/rodoRegister.php';

const RODO_REPORT_COLS = [
    'czynnosci' => [
        'zbior' => ['Zbiór / czynność', true], 'forma' => ['Forma zbioru i miejsce przechowywania', true], 'rola' => ['Rola organizacji', true],
        'cel' => ['Cel przetwarzania', true], 'podstawa' => ['Podstawa prawna', true], 'kategorie_osob' => ['Kategorie osób', true],
        'kategorie_danych' => ['Kategorie danych', true], 'szczegolne' => ['Dane szczególnych kategorii (art. 9–10)', true], 'odbiorcy' => ['Odbiorcy', true],
        'transfer_poza_eog' => ['Przekazanie poza EOG', true], 'retencja' => ['Planowany termin usunięcia', true], 'srodki' => ['Środki techniczne i organizacyjne (art. 32)', true],
        'dpia' => ['Ocena skutków (DPIA)', false], 'wlasciciel' => ['Właściciel merytoryczny', false], 'moduly' => ['Moduły / tabele w SZO', false], 'status' => ['Status wpisu', false],
        'podstawa_art9' => ['Podstawa z art. 9 ust. 2', false], 'retencja_mies' => ['Okres przechowywania (mies.)', false],
        'ryzyko' => ['Ocena ryzyka (P × S)', false], 'toms_txt' => ['Wdrożone środki (TOMs)', false],
    ],
    'ryzyko' => [
        'zbior' => ['Czynność / zbiór', true], 'szczegolne' => ['Dane szczególne', true], 'ryzyko_p' => ['Prawdopodobieństwo (1–5)', true], 'ryzyko_s' => ['Skutek (1–5)', true],
        'wynik' => ['Wynik', true], 'poziom_txt' => ['Poziom ryzyka', true], 'ryzyko_opis' => ['Zagrożenia i uzasadnienie', true], 'toms_txt' => ['Środki ograniczające ryzyko', true],
        'dpia' => ['DPIA', false],
    ],
    'toms' => [
        'nazwa' => ['Środek', true], 'typ' => ['Rodzaj', true], 'opis' => ['Opis', true], 'status' => ['Stan wdrożenia', true],
        'odpowiedzialny' => ['Odpowiedzialny', true], 'czynnosci' => ['Liczba czynności', true], 'zbiory' => ['Czynności objęte środkiem', false], 'przeglad_at' => ['Ostatni przegląd', false],
    ],
    'zbiory' => [
        'zbior' => ['Zbiór', true], 'lokalizacja' => ['Miejsce przechowywania', true], 'moduly' => ['Moduły / tabele w SZO', true], 'kategorie_danych' => ['Kategorie danych', true],
        'szczegolne' => ['Dane szczególne', true], 'wlasciciel' => ['Właściciel', true], 'status' => ['Status', true],
        'cel' => ['Cel przetwarzania', false], 'podstawa' => ['Podstawa prawna', false], 'retencja' => ['Termin usunięcia', false], 'srodki' => ['Środki bezpieczeństwa', false],
    ],
    'podmioty' => [
        'nazwa' => ['Podmiot', true], 'zakres' => ['Zakres powierzenia', true], 'kraj' => ['Kraj', true], 'transfer_podstawa' => ['Podstawa transferu', true],
        'umowa_status' => ['Umowa powierzenia', true], 'umowa_data' => ['Data umowy', true],
        'umowa_do' => ['Obowiązuje do', false], 'umowa_stan' => ['Stan umowy', false], 'poza_eog' => ['Transfer poza EOG', false], 'transfer_mech' => ['Mechanizm transferu', false],
    ],
    'naruszenia' => [
        'id' => ['Nr', true], 'wykryto_at' => ['Stwierdzono', true], 'opis' => ['Opis naruszenia', true], 'kategorie_danych' => ['Kategorie danych / osób', true],
        'liczba_osob' => ['Liczba osób', true], 'skutki' => ['Skutki', true], 'srodki_zaradcze' => ['Środki zaradcze', true], 'ryzyko' => ['Ryzyko', true],
        'uodo' => ['Zgłoszono do UODO', true], 'powiadomiono_osoby_at' => ['Powiadomiono osoby', true], 'status' => ['Status', true],
        'near_miss' => ['Bliska wpadka', false], 'ocena_se' => ['Wynik ENISA', false], 'dzialania' => ['Działania naprawcze', false],
    ],
    'wnioski' => [
        'id' => ['Nr', true], 'typ' => ['Rodzaj wniosku', true], 'kanal' => ['Kanał', true], 'data_wplywu' => ['Data wpłynięcia', true], 'termin' => ['Termin odpowiedzi', true],
        'termin_przedluzony' => ['Termin przedłużony', true], 'tozsamosc' => ['Tożsamość zweryfikowana', true], 'zamkniete_at' => ['Data zamknięcia', true], 'status' => ['Status', true],
    ],
    'lokalizacje' => [
        'lokalizacja' => ['Lokalizacja (miejsce przechowywania)', true], 'forma' => ['Forma zbioru', true], 'zbiory' => ['Zbiory w tej lokalizacji', true],
        'liczba' => ['Liczba zbiorów', true], 'szczegolne' => ['Dane szczególne', true], 'wlasciciel' => ['Właściciel merytoryczny', true],
        'kategorie_danych' => ['Kategorie danych (wg zbiorów)', false],
    ],
    'retencja' => [
        'zbior' => ['Zbiór', true], 'kolumna' => ['Tabela.kolumna daty', true], 'miesiecy' => ['Okres (mies.)', true], 'razem' => ['Wierszy', true],
        'kandydatow' => ['Po terminie', true], 'uwagi' => ['Uwagi', true],
    ],
];

/** Zaznaczone kolumny raportu (klucze w kolejności definicji); bez ?kol[] — domyślne. [] dla raportu bez wyboru kolumn. */
function rodoSelectedCols(string $typ, $kol = null): array {
    $def = RODO_REPORT_COLS[$typ] ?? null;
    if (!$def) return [];
    $kol = $kol ?? ($_GET['kol'] ?? null);
    if (is_string($kol)) $kol = explode(',', $kol);
    $want = is_array($kol) ? array_map('strval', $kol) : [];
    $sel = array_values(array_filter(array_keys($def), fn($k) => in_array($k, $want, true)));
    return $sel ?: array_keys(array_filter($def, fn($c) => $c[1]));
}

/** Wydruk poziomo: szerokie raporty z więcej niż 5 kolumnami oraz „dostep”. */
function rodoReportWide(string $typ, array $kol): bool {
    return $typ === 'dostep' || (in_array($typ, ['czynnosci', 'zbiory', 'naruszenia', 'ryzyko', 'toms'], true) && count($kol) > 5);
}

/** Parametry adresu z wybranymi kolumnami (do linków między wydrukami). */
function rodoColsParam(string $typ, array $sel): array {
    return isset(RODO_REPORT_COLS[$typ]) ? ['kol' => implode(',', $sel)] : [];
}

/** Wartość komórki jako tekst (wiele linii = \n). */
function rodoColText(string $typ, string $k, array $r): string {
    $tak = fn($v) => $v ? 'tak' : 'nie';
    $s = fn($v) => (string)($v ?? '');
    return match ($typ) {
        'czynnosci', 'zbiory' => match ($k) {
            'forma'      => (RODO_FORMY[$r['forma'] ?? ''] ?? $s($r['forma'] ?? '')) . (($r['lokalizacja'] ?? '') !== '' && $typ === 'czynnosci' ? "\n" . $r['lokalizacja'] : ''),
            'szczegolne' => $tak($r['szczegolne'] ?? 0),
            'dpia'       => str_replace('_', ' ', $s($r['dpia'] ?? '')),
            'transfer_poza_eog', 'wlasciciel' => $s($r[$k] ?? '') ?: '—',
            'podstawa_art9' => ($r['szczegolne'] ?? 0) ? (rodoArt9Text($s($r['podstawa_art9'] ?? '')) ?: 'nie wskazano') : '—',
            'retencja_mies' => ($r['retencja_mies'] ?? null) === null ? '—' : (string)(int)$r['retencja_mies'],
            'ryzyko'     => rodoRiskText(($r['ryzyko_p'] ?? null) ? (int)$r['ryzyko_p'] : null, ($r['ryzyko_s'] ?? null) ? (int)$r['ryzyko_s'] : null),
            'toms_txt'   => $s($r['toms_txt'] ?? '') ?: '—',
            default      => $s($r[$k] ?? ''),
        },
        'podmioty' => match ($k) {
            'umowa_status' => ['brak' => 'brak umowy', 'w_toku' => 'w toku', 'podpisana' => 'podpisana', 'nie_dotyczy' => 'nie dotyczy (odrębny administrator)'][$r['umowa_status'] ?? ''] ?? $s($r['umowa_status'] ?? ''),
            'transfer_podstawa', 'umowa_data', 'umowa_do' => $s($r[$k] ?? '') ?: '—',
            'umowa_stan' => rodoDpaState($r)[1],
            'poza_eog'   => $tak($r['poza_eog'] ?? 0),
            'transfer_mech' => ($r['transfer_mech'] ?? '') === '' ? '—' : (RODO_TRANSFER_MECH[$r['transfer_mech']] ?? $r['transfer_mech']),
            default => $s($r[$k] ?? ''),
        },
        'naruszenia' => match ($k) {
            'near_miss'  => $tak($r['near_miss'] ?? 0),
            'ocena_se'   => ($r['ocena_se'] ?? null) === null ? '—' : (string)$r['ocena_se'],
            'dzialania'  => implode("\n", array_map(fn($x) => ($x['status'] === 'wykonane' ? '✓ ' : '○ ') . $x['opis'] . ($x['termin'] ? ' (do ' . $x['termin'] . ')' : ''), rodoBreachActions((int)$r['id']))) ?: '—',
            'liczba_osob' => $s($r['liczba_osob'] ?? '') ?: '—',
            'uodo'        => $s($r['zgloszono_uodo_at'] ?? '') ?: (($r['uzasadnienie_braku_zgloszenia'] ?? '') !== '' ? 'nie — ' . $r['uzasadnienie_braku_zgloszenia'] : 'nie'),
            'powiadomiono_osoby_at' => $s($r[$k] ?? '') ?: '—',
            'status'      => RODO_BREACH_STATUS[$r['status'] ?? ''][0] ?? $s($r['status'] ?? ''),
            default       => $s($r[$k] ?? ''),
        },
        'wnioski' => match ($k) {
            'typ'                => RODO_REQUEST_TYPES[$r['typ'] ?? ''] ?? $s($r['typ'] ?? ''),
            'termin_przedluzony' => $tak($r['termin_przedluzony'] ?? 0),
            'tozsamosc'          => ($r['tozsamosc_zweryfikowana_at'] ?? '') ? substr($r['tozsamosc_zweryfikowana_at'], 0, 10) : 'nie',
            'zamkniete_at'       => ($r['zamkniete_at'] ?? '') ? substr($r['zamkniete_at'], 0, 10) : '—',
            'status'             => RODO_REQUEST_STATUS[$r['status'] ?? ''][0] ?? $s($r['status'] ?? ''),
            default              => $s($r[$k] ?? ''),
        },
        'ryzyko' => match ($k) {
            'szczegolne' => $tak($r['szczegolne'] ?? 0),
            'ryzyko_p'   => ($r['ryzyko_p'] ?? null) ? (int)$r['ryzyko_p'] . ' — ' . (RODO_RISK_P[(int)$r['ryzyko_p']] ?? '') : '—',
            'ryzyko_s'   => ($r['ryzyko_s'] ?? null) ? (int)$r['ryzyko_s'] . ' — ' . (RODO_RISK_S[(int)$r['ryzyko_s']] ?? '') : '—',
            'wynik'      => ($r['ryzyko_p'] ?? null) && ($r['ryzyko_s'] ?? null) ? (string)((int)$r['ryzyko_p'] * (int)$r['ryzyko_s']) : '—',
            'dpia'       => str_replace('_', ' ', $s($r['dpia'] ?? '')),
            'ryzyko_opis', 'toms_txt' => $s($r[$k] ?? '') ?: '—',
            default      => $s($r[$k] ?? ''),
        },
        'toms' => match ($k) {
            'status'     => RODO_TOM_STATUS[$r['status'] ?? ''] ?? $s($r['status'] ?? ''),
            'czynnosci'  => (string)(int)($r['czynnosci'] ?? 0),
            'odpowiedzialny', 'przeglad_at', 'zbiory' => $s($r[$k] ?? '') ?: '—',
            default      => $s($r[$k] ?? ''),
        },
        'lokalizacje' => match ($k) {
            'szczegolne' => $tak($r['szczegolne'] ?? 0),
            'liczba'     => (string)(int)($r['liczba'] ?? 0),
            'wlasciciel' => $s($r['wlasciciel'] ?? '') ?: '—',
            default      => $s($r[$k] ?? ''),
        },
        'retencja' => match ($k) {
            'kolumna'    => $s($r['tabela'] ?? '') . '.' . $s($r['kolumna_daty'] ?? ''),
            'razem'      => ($r['blad'] ?? '') ? $s($r['blad']) : (string)(int)($r['razem'] ?? 0),
            'kandydatow' => ($r['blad'] ?? '') ? '—' : (string)(int)($r['kandydatow'] ?? 0),
            default      => $s($r[$k] ?? ''),
        },
        default => $s($r[$k] ?? ''),
    };
}

/** Filtry raportów (kreator wzorów): typ => [pole => [etykieta, [wartość => opis]]]. W adresie jako f_<pole>=wartość. */
function rodoReportFilters(string $typ): array {
    $tn = ['1' => 'tak', '0' => 'nie'];
    $st = fn(array $c) => array_map(fn($v) => is_array($v) ? $v[0] : $v, $c);
    $act = [
        'forma' => ['Forma zbioru', RODO_FORMY], 'status' => ['Status wpisu', ['szkic' => 'szkic', 'zatwierdzone' => 'zatwierdzone']],
        'szczegolne' => ['Dane szczególnych kategorii', $tn], 'dpia' => ['Ocena skutków (DPIA)', ['nie_dotyczy' => 'nie dotyczy', 'wymagane' => 'wymagana', 'wykonana' => 'wykonana']],
        'rola' => ['Rola organizacji', ['administrator' => 'administrator', 'procesor' => 'procesor', 'wspoladministrator' => 'współadministrator']],
    ];
    return match ($typ) {
        'czynnosci', 'zbiory' => $act,
        'podmioty'   => ['poza_eog' => ['Transfer poza EOG', $tn], 'umowa_status' => ['Umowa powierzenia', ['brak' => 'brak umowy', 'w_toku' => 'w toku', 'podpisana' => 'podpisana', 'nie_dotyczy' => 'nie dotyczy']]],
        'naruszenia' => ['near_miss' => ['Bliska wpadka', $tn], 'status' => ['Status', $st(RODO_BREACH_STATUS)], 'ryzyko' => ['Ryzyko', ['nieoceniono' => 'nieocenione', 'nieprawdopodobne' => 'nieprawdopodobne', 'ryzyko' => 'ryzyko', 'wysokie' => 'wysokie']]],
        'wnioski'    => ['status' => ['Status', $st(RODO_REQUEST_STATUS)], 'typ' => ['Rodzaj wniosku', RODO_REQUEST_TYPES]],
        'ryzyko'     => ['poziom' => ['Poziom ryzyka', ['krytyczne' => 'bardzo wysokie', 'wysokie' => 'wysokie', 'srednie' => 'średnie', 'niskie' => 'niskie', 'brak' => 'nieocenione']], 'szczegolne' => ['Dane szczególnych kategorii', $tn]],
        'toms'       => ['typ' => ['Rodzaj', ['techniczny' => 'techniczny', 'organizacyjny' => 'organizacyjny']], 'status' => ['Stan wdrożenia', RODO_TOM_STATUS]],
        'lokalizacje' => ['forma' => ['Forma zbioru', RODO_FORMY], 'szczegolne' => ['Dane szczególnych kategorii', $tn]],
        'retencja'   => ['po_terminie' => ['Tylko reguły z wierszami po terminie', ['1' => 'tak']]],
        default      => [],
    };
}

/** Raporty, w których można wybrać pojedyncze pozycje (?ids=): typ => [tabela, pole z nazwą]. */
const RODO_REPORT_ROWS = [
    'czynnosci' => ['rodo_activities', 'zbior'],
    'zbiory'    => ['rodo_activities', 'zbior'],
    'podmioty'  => ['rodo_processors', 'nazwa'],
];

/** Pozycje do wyboru: [id => nazwa]. */
function rodoRowChoices(string $typ): array {
    if (!isset(RODO_REPORT_ROWS[$typ])) return [];
    [$t, $c] = RODO_REPORT_ROWS[$typ];
    $out = [];
    foreach (db_all("SELECT id, $c AS n FROM $t ORDER BY $c") as $r) $out[(int)$r['id']] = (string)$r['n'];
    return $out;
}

/** Lista id z wartości ?ids= (tablica albo „1,2,3”). */
function rodoIds($v): array {
    if (is_string($v)) $v = explode(',', $v);
    return is_array($v) ? array_values(array_unique(array_filter(array_map('intval', $v), fn($i) => $i > 0))) : [];
}

/** Zapisany wzór raportu albo null. */
function rodoTemplate(int $id): ?array {
    return $id > 0 ? (db_one("SELECT * FROM rodo_report_templates WHERE id = ?", [$id]) ?: null) : null;
}

/**
 * Ustawienia wydruku z adresu: kolumny (?kol=), filtry (?f_pole=) i wzór (?wzor=id — jego kolumny i filtry,
 * gdy adres ich nie podaje). Zwraca ['kol' => [...], 'f' => [pole => wartość], 'wzor' => wiersz|null, 'params' => do linków].
 */
function rodoReportCtx(string $typ): array {
    $wzor = rodoTemplate((int)($_GET['wzor'] ?? 0));
    if ($wzor && $wzor['typ'] !== $typ) $wzor = null;
    $tf = $wzor ? (json_decode((string)$wzor['filtry'], true) ?: []) : [];
    $hasKol = isset($_GET['kol']) && $_GET['kol'] !== '';
    $kol = rodoSelectedCols($typ, $hasKol ? $_GET['kol'] : ($wzor ? (string)$wzor['kol'] : []));
    $f = [];
    $hasF = false;
    foreach ($_GET as $k => $_) if (str_starts_with((string)$k, 'f_')) $hasF = true;
    foreach (rodoReportFilters($typ) as $pole => [, $opts]) {
        $v = $hasF ? (string)($_GET['f_' . $pole] ?? '') : (string)($tf[$pole] ?? '');
        if ($v !== '' && isset($opts[$v])) $f[$pole] = $v;
    }
    $ids = [];
    if (isset(RODO_REPORT_ROWS[$typ])) $ids = rodoIds(isset($_GET['ids']) && $_GET['ids'] !== '' ? $_GET['ids'] : ($tf['ids'] ?? []));
    $params = rodoColsParam($typ, $kol);
    if ($ids) $params['ids'] = implode(',', $ids);
    foreach ($f as $p => $v) $params['f_' . $p] = $v;
    if ($wzor) $params['wzor'] = (int)$wzor['id'];
    return ['kol' => $kol, 'f' => $f, 'ids' => $ids, 'wzor' => $wzor, 'params' => $params];
}

/** Wiersze raportu po filtrach. */
function rodoApplyFilters(string $typ, array $rows, array $f): array {
    if (!$f) return $rows;
    return array_values(array_filter($rows, function ($r) use ($f) {
        foreach ($f as $p => $v) {
            if ($p === 'po_terminie') { if (!empty($r['blad']) || (int)($r['kandydatow'] ?? 0) === 0) return false; continue; }
            if ($p === 'forma' && isset($r['formy'])) { if (!in_array($v, $r['formy'], true)) return false; continue; }
            if ((string)($r[$p] ?? '') !== (string)$v) return false;
        }
        return true;
    }));
}

/** Opis filtrów do nagłówka wydruku: „Forma zbioru: papierowa; Status: zatwierdzone”. */
function rodoFiltersText(string $typ, array $f): string {
    $defs = rodoReportFilters($typ);
    return implode('; ', array_map(fn($p, $v) => $defs[$p][0] . ': ' . ($defs[$p][1][$v] ?? $v), array_keys($f), $f));
}
