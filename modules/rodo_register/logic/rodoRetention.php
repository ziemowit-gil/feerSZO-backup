<?php
/**
 * Retencja z wykonaniem: reguła (tabela + kolumna daty + okres) ma akcję — tylko raport, anonimizacja (kolumny z mapy
 * rodoDataMap) albo usunięcie wierszy (dzienniki techniczne, poza zbiorami trzymanymi z mocy prawa).
 * Blokada prawna (legal hold) wyłącza wskazane rekordy z retencji. Każde wykonanie: historia + niezmienny dziennik RODO.
 * Automatycznie (CRON raz na dobę) tylko gdy włączono wyłącznik globalny ORAZ „auto” przy regule.
 */
const RODO_RET_AKCJE = ['raport' => 'tylko raport', 'anonimizuj' => 'anonimizuj dane osobowe', 'usun' => 'usuń wiersze'];
const RODO_RET_BATCH = 5000;

function rodoRetentionMigrate(PDO $db): void {
    $have = array_column($db->query("PRAGMA table_info(rodo_retention_rules)")->fetchAll(), 'name');
    foreach (['akcja' => "TEXT NOT NULL DEFAULT 'raport'", 'auto' => 'INTEGER NOT NULL DEFAULT 0', 'ostatnio_at' => 'TEXT'] as $c => $t)
        if (!in_array($c, $have, true)) $db->exec("ALTER TABLE rodo_retention_rules ADD COLUMN $c $t");
    $db->exec("CREATE TABLE IF NOT EXISTS rodo_legal_holds (
        id INTEGER PRIMARY KEY AUTOINCREMENT, tabela TEXT NOT NULL, row_id INTEGER NOT NULL, powod TEXT NOT NULL, do_dnia TEXT,
        created_by INTEGER, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, zdjeto_at TEXT, zdjal INTEGER)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_rodo_holds ON rodo_legal_holds(tabela, row_id)");
    $db->exec("CREATE TABLE IF NOT EXISTS rodo_retention_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INTEGER NOT NULL, tabela TEXT NOT NULL, akcja TEXT NOT NULL, liczba INTEGER NOT NULL,
        pominieto_blokada INTEGER NOT NULL DEFAULT 0, tryb TEXT NOT NULL, user_id INTEGER, at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
}

function rodoRetentionAutoOn(): bool {
    return (string)(db_one("SELECT value FROM settings WHERE key_ = 'rodo_retention_auto'")['value'] ?? '') === '1';
}

/** Wpis mapy danych dla tabeli (rodoDataMap) albo null. */
function rodoMapEntry(string $table): ?array {
    foreach (rodoDataMap() as $e) if ($e['table'] === $table) return $e;
    return null;
}

/** Dzienniki techniczne (logi, kolejki) — po okresie retencji można je usuwać, także gdy mapa danych chroni je przed usunięciem na wniosek. */
function rodoIsTechLog(string $table): bool {
    return (bool)preg_match('/(_log|_logs|_queue)$|^log_/', $table);
}

/**
 * Dozwolone akcje dla tabeli: anonimizacja — tabela z mapy danych z kolumnami do wyczyszczenia; usunięcie — te same tabele
 * oraz dzienniki techniczne. Tabele spoza mapy i zbiory trzymane z mocy prawa (umowy, księgowość) — tylko raport.
 */
function rodoRetentionAllowed(string $table): array {
    $e = rodoMapEntry($table);
    $a = ['raport'];
    if ($e && $e['erasable'] !== null) $a[] = 'anonimizuj';
    if (($e && $e['erasable'] !== null) || rodoIsTechLog($table)) $a[] = 'usun';
    return $a;
}

/** Id rekordów z aktywną blokadą prawną. */
function rodoHeldIds(string $table): array {
    return array_map('intval', array_column(db_all("SELECT row_id FROM rodo_legal_holds WHERE tabela = ? AND zdjeto_at IS NULL AND (do_dnia IS NULL OR do_dnia = '' OR do_dnia >= ?)", [$table, date('Y-m-d')]), 'row_id'));
}

/** Kandydaci do retencji: [ids, pominięte przez blokadę]. */
function rodoRetentionCandidates(array $rule): array {
    $t = $rule['tabela']; $c = $rule['kolumna_daty'];
    $cols = rodoTableCols($t);
    if (!in_array($c, $cols, true) || !in_array('id', $cols, true)) return [[], 0];
    $limit = date('Y-m-d H:i:s', strtotime('-' . (int)$rule['miesiecy'] . ' months'));
    $ids = array_map('intval', array_column(db_all("SELECT id FROM `$t` WHERE `$c` IS NOT NULL AND `$c` <> '' AND `$c` < ? ORDER BY id LIMIT " . RODO_RET_BATCH, [$limit]), 'id'));
    $held = array_flip(rodoHeldIds($t));
    $out = array_values(array_filter($ids, fn($i) => !isset($held[$i])));
    return [$out, count($ids) - count($out)];
}

/** Anonimizacja wskazanych wierszy wg mapy danych (te same reguły co wniosek o usunięcie). Zwraca liczbę wierszy. */
function rodoAnonymizeRows(string $table, array $ids): int {
    $e = rodoMapEntry($table);
    if (!$e || $e['erasable'] === null || !$ids) return 0;
    $cols = rodoTableCols($table);
    $set = []; $p = [];
    foreach ($e['erasable'] as $c) if (in_array($c, $cols, true)) $set[] = "`{$c}` = ''";
    foreach ($e['names'] as $c) if (in_array($c, $cols, true)) { $set[] = "`{$c}` = ?"; $p[] = '[usunięto]'; }
    if (!$set) return 0;
    $n = 0;
    foreach (array_chunk(array_map('intval', $ids), 500) as $ch) {
        $st = db()->prepare("UPDATE `$table` SET " . implode(', ', $set) . " WHERE id IN (" . implode(',', $ch) . ")");
        $st->execute($p); $n += $st->rowCount();
    }
    return $n;
}

/** Wykonanie reguły. $tryb: reczny|cron. Zwraca [liczba, pominięte, komunikat]. */
function rodoRetentionExecute(array $rule, string $tryb, ?int $uid): array {
    $akcja = (string)$rule['akcja'];
    if ($akcja === 'raport') return [0, 0, 'Reguła ma akcję „tylko raport”.'];
    if (!in_array($akcja, rodoRetentionAllowed($rule['tabela']), true)) return [0, 0, 'Ta akcja nie jest dozwolona dla tabeli ' . $rule['tabela'] . '.'];
    [$ids, $skip] = rodoRetentionCandidates($rule);
    $n = 0;
    db()->beginTransaction();
    try {
        if ($ids) {
            if ($akcja === 'anonimizuj') $n = rodoAnonymizeRows($rule['tabela'], $ids);
            else foreach (array_chunk($ids, 500) as $ch) { $st = db()->prepare("DELETE FROM `{$rule['tabela']}` WHERE id IN (" . implode(',', $ch) . ")"); $st->execute(); $n += $st->rowCount(); }
        }
        db_insert('rodo_retention_runs', ['rule_id' => (int)$rule['id'], 'tabela' => $rule['tabela'], 'akcja' => $akcja, 'liczba' => $n, 'pominieto_blokada' => $skip, 'tryb' => $tryb, 'user_id' => $uid]);
        db_exec("UPDATE rodo_retention_rules SET ostatnio_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), (int)$rule['id']]);
        db()->commit();
    } catch (\Throwable $e) { db()->rollBack(); throw $e; }
    try {
        require_once dirname(__DIR__) . '/lib/AuditLogger.php';
        AuditLogger::log('retention', $rule['tabela'], null, $rule['kolumna_daty'], null, ['akcja' => $akcja, 'wierszy' => $n, 'blokada' => $skip, 'miesiecy' => (int)$rule['miesiecy'], 'tryb' => $tryb]);
    } catch (\Throwable $e) { error_log('[rodo] retencja — dziennik: ' . $e->getMessage()); }
    if (function_exists('audit_log')) audit_log('rodo.retention.run', ['tabela' => $rule['tabela'], 'akcja' => $akcja, 'wierszy' => $n, 'tryb' => $tryb]);
    return [$n, $skip, ''];
}

/** CRON: reguły z auto=1 (gdy wyłącznik globalny włączony). */
function rodoRetentionCron(): array {
    if (!rodoRetentionAutoOn()) return ['wylaczone' => true];
    $out = [];
    foreach (db_all("SELECT * FROM rodo_retention_rules WHERE aktywna = 1 AND auto = 1 AND akcja <> 'raport'") as $r) {
        try { [$n, $s, $msg] = rodoRetentionExecute($r, 'cron', null); $out[$r['tabela']] = $msg ?: "$n (blokada: $s)"; }
        catch (\Throwable $e) { $out[$r['tabela']] = 'błąd: ' . $e->getMessage(); }
    }
    return $out;
}
