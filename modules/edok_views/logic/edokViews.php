<?php
/**
 * modules/edok_views/logic/edokViews.php — zapisane widoki listy EODoK (polecenie 2026-11-30 „możliwość tworzenia różnych widoków”).
 *
 * Widok = nazwa + filtry listy (zapytanie GET edok/index.php bez stronicowania) + ukryte kolumny tabeli.
 * Każdy ma własne widoki; administrator może udostępnić widok wszystkim. Jeden widok użytkownika może być domyślny:
 * otwiera się, gdy wchodzisz na listę bez filtrów (?v=0 pokazuje listę standardową).
 */

/** Kolumny listy, które można ukryć: klucz => [etykieta, numer kolumny w tabeli (nth-child)]. */
const EDOK_VIEW_COLS = [
    'kp'         => ['K/P', 2],
    'kontrahent' => ['Kontrahent', 4],
    'tytul'      => ['Tytuł', 5],
    'klasyf'     => ['Klasyfikacja', 6],
    'kwota'      => ['Kwota brutto', 7],
    'zaplacone'  => ['Zapłacone', 8],
    'status'     => ['Status', 9],
    'etapy'      => ['Etapy M·F·R·D·Z', 10],
    'dodano'     => ['Dodano', 11],
    'uepik'      => ['UEPIK', 12],
];

function edokViewsMigrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS edok_views (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id     INTEGER NOT NULL,
        name        TEXT    NOT NULL DEFAULT '',
        query       TEXT    NOT NULL DEFAULT '',
        hidden_cols TEXT    NOT NULL DEFAULT '[]',
        shared      INTEGER NOT NULL DEFAULT 0,
        is_default  INTEGER NOT NULL DEFAULT 0,
        created_at  TEXT    NOT NULL DEFAULT '',
        updated_at  TEXT    NOT NULL DEFAULT ''
    )");
}

/** Widoki dostępne dla użytkownika: własne, potem udostępnione przez innych. */
function edokViewsFor(int $uid): array {
    edokViewsMigrate();
    return db_all("SELECT * FROM edok_views WHERE user_id = ? OR shared = 1 ORDER BY (user_id = ?) DESC, name COLLATE NOCASE", [$uid, $uid]);
}

/** Widok, jeśli użytkownik ma do niego dostęp. */
function edokViewGet(int $id, int $uid): ?array {
    edokViewsMigrate();
    return db_one("SELECT * FROM edok_views WHERE id = ? AND (user_id = ? OR shared = 1)", [$id, $uid]) ?: null;
}

/** Domyślny widok użytkownika (tylko własny). */
function edokViewDefault(int $uid): ?array {
    edokViewsMigrate();
    return db_one("SELECT * FROM edok_views WHERE user_id = ? AND is_default = 1 LIMIT 1", [$uid]) ?: null;
}

/** Zapytanie listy bez stronicowania, eksportu i numeru widoku. */
function edokViewCleanQuery(string $query): string {
    parse_str(ltrim($query, '?'), $q);
    $q = array_diff_key($q, ['page' => 1, 'export' => 1, 'v' => 1, '_csrf' => 1]);
    return http_build_query($q);
}

/** Adres listy z widokiem. */
function edokViewUrl(array $v): string {
    $q = $v['query'] !== '' ? $v['query'] . '&' : '';
    return rtrim(APP_URL, '/') . '/edok/index.php?' . $q . 'v=' . (int)$v['id'];
}

/** Ukryte kolumny widoku (tylko znane klucze). */
function edokViewHidden(?array $v): array {
    if (!$v) return [];
    return array_values(array_intersect((array)json_decode((string)$v['hidden_cols'], true), array_keys(EDOK_VIEW_COLS)));
}

/** CSS ukrywający kolumny tabeli listy. */
function edokViewCss(array $hidden): string {
    if (!$hidden) return '';
    $sel = [];
    foreach ($hidden as $k) { $n = EDOK_VIEW_COLS[$k][1]; $sel[] = ".edl-table tr > th:nth-child({$n})"; $sel[] = ".edl-table tr > td:nth-child({$n}):not([colspan])"; }
    return '<style id="edvServerCols">' . implode(',', $sel) . '{display:none}</style>';
}

/**
 * Zapis widoku (nowy albo nadpisanie własnego $id). Zwraca [id, błąd].
 * $shared tylko dla administratora; $default — zdejmuje znacznik z pozostałych widoków użytkownika.
 */
function edokViewSave(int $uid, int $id, string $name, string $query, array $hidden, bool $shared, bool $default): array {
    edokViewsMigrate();
    $name = mb_substr(trim($name), 0, 60);
    if ($name === '') return [0, 'Wpisz nazwę widoku.'];
    $hidden = array_values(array_intersect($hidden, array_keys(EDOK_VIEW_COLS)));
    $row = ['name' => $name, 'query' => edokViewCleanQuery($query), 'hidden_cols' => json_encode($hidden),
            'shared' => $shared && is_admin() ? 1 : 0, 'is_default' => $default ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')];
    if ($id > 0) {
        if (!db_one("SELECT 1 FROM edok_views WHERE id = ? AND user_id = ?", [$id, $uid])) return [0, 'Możesz zmieniać tylko własne widoki.'];
        $cols = implode(', ', array_map(fn($c) => $c . ' = ?', array_keys($row)));
        db_exec("UPDATE edok_views SET {$cols} WHERE id = ?", array_merge(array_values($row), [$id]));
    } else {
        $id = (int)db_insert('edok_views', $row + ['user_id' => $uid, 'created_at' => date('Y-m-d H:i:s')]);
    }
    if ($default) db_exec("UPDATE edok_views SET is_default = 0 WHERE user_id = ? AND id <> ?", [$uid, $id]);
    return [$id, null];
}

function edokViewDelete(int $uid, int $id): ?string {
    edokViewsMigrate();
    if (!db_one("SELECT 1 FROM edok_views WHERE id = ? AND user_id = ?", [$id, $uid])) return 'Możesz usuwać tylko własne widoki.';
    db_exec("DELETE FROM edok_views WHERE id = ?", [$id]);
    return null;
}

/** Ustaw jako domyślny (własny widok) albo wyłącz domyślny ($id = 0). */
function edokViewSetDefault(int $uid, int $id): ?string {
    edokViewsMigrate();
    if ($id > 0 && !db_one("SELECT 1 FROM edok_views WHERE id = ? AND user_id = ?", [$id, $uid])) return 'Domyślny może być tylko własny widok.';
    db_exec("UPDATE edok_views SET is_default = CASE WHEN id = ? THEN 1 ELSE 0 END WHERE user_id = ?", [$id, $uid]);
    return null;
}

/** Ukryte kolumny widoku standardowego użytkownika (bez zapisanego widoku). */
function edokViewStdHidden(int $uid): array {
    edokViewsMigrate();
    db()->exec("CREATE TABLE IF NOT EXISTS edok_view_prefs (user_id INTEGER PRIMARY KEY, hidden_cols TEXT NOT NULL DEFAULT '[]', updated_at TEXT NOT NULL DEFAULT '')");
    $r = db_one("SELECT hidden_cols FROM edok_view_prefs WHERE user_id = ?", [$uid]);
    return $r ? array_values(array_intersect((array)json_decode((string)$r['hidden_cols'], true), array_keys(EDOK_VIEW_COLS))) : [];
}

/** Zapis kolumn: w otwartym własnym widoku — w widoku, inaczej — w ustawieniach standardowego. Zwraca błąd albo null. */
function edokViewSaveCols(int $uid, int $viewId, array $hidden): ?string {
    edokViewStdHidden($uid);   // tabela ustawień
    $hidden = array_values(array_intersect($hidden, array_keys(EDOK_VIEW_COLS)));
    if ($viewId > 0) {
        if (!db_one("SELECT 1 FROM edok_views WHERE id = ? AND user_id = ?", [$viewId, $uid])) return 'Kolumny zmienisz tylko we własnym widoku.';
        db_exec("UPDATE edok_views SET hidden_cols = ?, updated_at = ? WHERE id = ?", [json_encode($hidden), date('Y-m-d H:i:s'), $viewId]);
        return null;
    }
    db_exec("INSERT INTO edok_view_prefs (user_id, hidden_cols, updated_at) VALUES (?, ?, ?) ON CONFLICT(user_id) DO UPDATE SET hidden_cols = excluded.hidden_cols, updated_at = excluded.updated_at",
        [$uid, json_encode($hidden), date('Y-m-d H:i:s')]);
    return null;
}
