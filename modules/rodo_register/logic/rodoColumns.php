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
    ],
    'zbiory' => [
        'zbior' => ['Zbiór', true], 'lokalizacja' => ['Miejsce przechowywania', true], 'moduly' => ['Moduły / tabele w SZO', true], 'kategorie_danych' => ['Kategorie danych', true],
        'szczegolne' => ['Dane szczególne', true], 'wlasciciel' => ['Właściciel', true], 'status' => ['Status', true],
        'cel' => ['Cel przetwarzania', false], 'podstawa' => ['Podstawa prawna', false], 'retencja' => ['Termin usunięcia', false], 'srodki' => ['Środki bezpieczeństwa', false],
    ],
    'podmioty' => [
        'nazwa' => ['Podmiot', true], 'zakres' => ['Zakres powierzenia', true], 'kraj' => ['Kraj', true], 'transfer_podstawa' => ['Podstawa transferu', true],
        'umowa_status' => ['Umowa powierzenia', true], 'umowa_data' => ['Data umowy', true],
    ],
    'naruszenia' => [
        'id' => ['Nr', true], 'wykryto_at' => ['Stwierdzono', true], 'opis' => ['Opis naruszenia', true], 'kategorie_danych' => ['Kategorie danych / osób', true],
        'liczba_osob' => ['Liczba osób', true], 'skutki' => ['Skutki', true], 'srodki_zaradcze' => ['Środki zaradcze', true], 'ryzyko' => ['Ryzyko', true],
        'uodo' => ['Zgłoszono do UODO', true], 'powiadomiono_osoby_at' => ['Powiadomiono osoby', true], 'status' => ['Status', true],
    ],
    'wnioski' => [
        'id' => ['Nr', true], 'typ' => ['Rodzaj wniosku', true], 'kanal' => ['Kanał', true], 'data_wplywu' => ['Data wpłynięcia', true], 'termin' => ['Termin odpowiedzi', true],
        'termin_przedluzony' => ['Termin przedłużony', true], 'tozsamosc' => ['Tożsamość zweryfikowana', true], 'zamkniete_at' => ['Data zamknięcia', true], 'status' => ['Status', true],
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
    return $typ === 'dostep' || (in_array($typ, ['czynnosci', 'zbiory', 'naruszenia'], true) && count($kol) > 5);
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
            default      => $s($r[$k] ?? ''),
        },
        'podmioty' => match ($k) {
            'umowa_status' => ['brak' => 'brak umowy', 'w_toku' => 'w toku', 'podpisana' => 'podpisana', 'nie_dotyczy' => 'nie dotyczy (odrębny administrator)'][$r['umowa_status'] ?? ''] ?? $s($r['umowa_status'] ?? ''),
            'transfer_podstawa', 'umowa_data' => $s($r[$k] ?? '') ?: '—',
            default => $s($r[$k] ?? ''),
        },
        'naruszenia' => match ($k) {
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
        'retencja' => match ($k) {
            'kolumna'    => $s($r['tabela'] ?? '') . '.' . $s($r['kolumna_daty'] ?? ''),
            'razem'      => ($r['blad'] ?? '') ? $s($r['blad']) : (string)(int)($r['razem'] ?? 0),
            'kandydatow' => ($r['blad'] ?? '') ? '—' : (string)(int)($r['kandydatow'] ?? 0),
            default      => $s($r[$k] ?? ''),
        },
        default => $s($r[$k] ?? ''),
    };
}
