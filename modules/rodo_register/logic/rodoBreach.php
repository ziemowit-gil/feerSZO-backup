<?php
/**
 * Naruszenia: kalkulator dotkliwości (uproszczona metoda ENISA 2013: SE = DPC × EI + CB),
 * flaga „bliska wpadka” (near-miss — zdarzenie bez naruszenia, nie zgłaszane do UODO) i dziennik działań naprawczych.
 */

/** DPC — kontekst przetwarzania (rodzaj danych). */
const RODO_ENISA_DPC = [
    '1' => '1 — dane podstawowe (imię, nazwisko, kontakt)',
    '2' => '2 — dane behawioralne / zawodowe (frekwencja, oceny, historia)',
    '3' => '3 — dane finansowe, PESEL, numer dokumentu',
    '4' => '4 — dane szczególne: zdrowie, niepełnosprawność, karalność, dane dzieci',
];
/** EI — łatwość identyfikacji osób. */
const RODO_ENISA_EI = [
    '0.25' => 'znikoma (dane bez identyfikatorów, zaszyfrowane, klucz bezpieczny)',
    '0.5'  => 'ograniczona (trzeba połączyć z innymi danymi)',
    '0.75' => 'znaczna (np. imię i nazwisko w nietypowym kontekście)',
    '1'    => 'pełna (np. PESEL, imię i nazwisko z adresem)',
];
/** CB — okoliczności naruszenia (sumowane). */
const RODO_ENISA_CB = [
    'poufnosc'   => ['Utrata poufności (dane trafiły do osób nieuprawnionych)', 0.5],
    'integralnosc' => ['Utrata integralności (dane zmienione, nieodwracalnie)', 0.5],
    'dostepnosc' => ['Utrata dostępności (dane niedostępne lub utracone)', 0.25],
    'celowe'     => ['Działanie celowe / złośliwe (kradzież, atak)', 0.5],
];

/** @return array{se:float, poziom:string, etykieta:string, klasa:string, ryzyko:string, zalecenie:string} */
function rodoBreachScore(array $in): array {
    $dpc = (float)($in['dpc'] ?? 0); $ei = (float)($in['ei'] ?? 0);
    if (!isset(RODO_ENISA_DPC[(string)(int)$dpc]) || !isset(RODO_ENISA_EI[rtrim(rtrim(number_format($ei, 2, '.', ''), '0'), '.')])) {
        return ['se' => 0.0, 'poziom' => 'brak', 'etykieta' => 'nieoceniono', 'klasa' => 'text-bg-light border', 'ryzyko' => 'nieoceniono', 'zalecenie' => 'Uzupełnij kalkulator.'];
    }
    $cb = 0.0;
    foreach (RODO_ENISA_CB as $k => [, $w]) if (!empty($in['cb'][$k])) $cb += $w;
    $se = round($dpc * $ei + $cb, 2);
    return match (true) {
        $se < 2  => ['se' => $se, 'poziom' => 'niski', 'etykieta' => 'niska dotkliwość', 'klasa' => 'text-bg-success', 'ryzyko' => 'nieprawdopodobne',
                     'zalecenie' => 'Ryzyko naruszenia praw osób nieprawdopodobne — odnotuj w rejestrze, zgłoszenie do UODO zwykle niepotrzebne (wpisz uzasadnienie).'],
        $se < 3  => ['se' => $se, 'poziom' => 'sredni', 'etykieta' => 'średnia dotkliwość', 'klasa' => 'text-bg-info', 'ryzyko' => 'ryzyko',
                     'zalecenie' => 'Istnieje ryzyko — zgłoś naruszenie do UODO w ciągu 72 godzin od stwierdzenia.'],
        $se < 4  => ['se' => $se, 'poziom' => 'wysoki', 'etykieta' => 'wysoka dotkliwość', 'klasa' => 'text-bg-warning', 'ryzyko' => 'wysokie',
                     'zalecenie' => 'Wysokie ryzyko — zgłoś do UODO w 72 godziny i zawiadom osoby, których dane dotyczą (art. 34).'],
        default  => ['se' => $se, 'poziom' => 'bardzo_wysoki', 'etykieta' => 'bardzo wysoka dotkliwość', 'klasa' => 'text-bg-danger', 'ryzyko' => 'wysokie',
                     'zalecenie' => 'Bardzo wysokie ryzyko — niezwłocznie zgłoś do UODO i zawiadom osoby (art. 34); rozważ dodatkowe środki ochrony osób.'],
    };
}

function rodoBreachMigrate(PDO $db): void {
    $have = array_column($db->query("PRAGMA table_info(rodo_breaches)")->fetchAll(), 'name');
    foreach (['near_miss' => 'INTEGER NOT NULL DEFAULT 0', 'ocena' => "TEXT NOT NULL DEFAULT ''", 'ocena_se' => 'REAL'] as $c => $t) {
        if (!in_array($c, $have, true)) $db->exec("ALTER TABLE rodo_breaches ADD COLUMN $c $t");
    }
    $db->exec("CREATE TABLE IF NOT EXISTS rodo_breach_actions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, breach_id INTEGER NOT NULL, opis TEXT NOT NULL, odpowiedzialny TEXT NOT NULL DEFAULT '',
        termin TEXT, status TEXT NOT NULL DEFAULT 'otwarte', wykonano_at TEXT, created_by INTEGER,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_rodo_breach_actions ON rodo_breach_actions(breach_id)");
}

function rodoBreachActions(int $breachId): array {
    return db_all("SELECT a.*, u.name AS autor FROM rodo_breach_actions a LEFT JOIN users u ON u.id = a.created_by WHERE a.breach_id = ? ORDER BY a.id", [$breachId]);
}
