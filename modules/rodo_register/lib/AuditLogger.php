<?php
/**
 * Niezmienny dziennik RODO w osobnej bazie SQLite (rodo_audit.sqlite obok umowy.db, chronionej .htaccess).
 * Zapisy: odsłonięcie / podgląd / edycja / eksport danych z art. 9 RODO i numeru PESEL.
 * Niezmienność: wyzwalacze blokują UPDATE i DELETE, a każdy wiersz ma skrót łańcucha (hash poprzedniego + treść),
 * więc ręczna zmiana pliku jest wykrywalna przez verify().
 */
final class AuditLogger
{
    private static ?PDO $pdo = null;

    public static function path(): string
    {
        return (defined('RODO_AUDIT_DB') ? RODO_AUDIT_DB : dirname(DB_PATH) . '/rodo_audit.sqlite');
    }

    public static function db(): PDO
    {
        if (self::$pdo) return self::$pdo;
        $pdo = new PDO('sqlite:' . self::path(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec("CREATE TABLE IF NOT EXISTS rodo_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER,
            target_person_id INTEGER,
            target_table TEXT NOT NULL DEFAULT '',
            target_id INTEGER,
            action TEXT NOT NULL,
            field_name TEXT NOT NULL DEFAULT '',
            details TEXT NOT NULL DEFAULT '',
            ip_address TEXT NOT NULL DEFAULT '',
            user_agent TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            prev_hash TEXT NOT NULL DEFAULT '',
            hash TEXT NOT NULL)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rodo_audit_created ON rodo_audit(created_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rodo_audit_user ON rodo_audit(user_id, created_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rodo_audit_target ON rodo_audit(target_table, target_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rodo_audit_person ON rodo_audit(target_person_id)");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS rodo_audit_no_update BEFORE UPDATE ON rodo_audit BEGIN SELECT RAISE(ABORT, 'rodo_audit: wpisy są niezmienne'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS rodo_audit_no_delete BEFORE DELETE ON rodo_audit BEGIN SELECT RAISE(ABORT, 'rodo_audit: wpisy są niezmienne'); END");
        @chmod(self::path(), 0600);
        return self::$pdo = $pdo;
    }

    /**
     * Zapis zdarzenia. $action: reveal | view | edit | export | erase …; $field: np. 'pesel', 'orzeczenie'.
     * Nie przerywa żądania przy błędzie zapisu (trafia do error_log), chyba że $strict.
     */
    public static function log(string $action, string $table = '', ?int $targetId = null, string $field = '', ?int $personId = null, array|string $details = [], bool $strict = false): void
    {
        try {
            $pdo = self::db();
            $uid = null;
            if (function_exists('current_user')) { $u = current_user(); $uid = $u ? ((int)($u['id'] ?? 0) ?: null) : null; }
            $row = [
                'user_id' => $uid, 'target_person_id' => $personId, 'target_table' => mb_substr($table, 0, 64), 'target_id' => $targetId,
                'action' => mb_substr($action, 0, 32), 'field_name' => mb_substr($field, 0, 64),
                'details' => is_array($details) ? ($details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : '') : mb_substr($details, 0, 2000),
                'ip_address' => PHP_SAPI === 'cli' ? 'cli' : mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? (PHP_SAPI === 'cli' ? 'cli' : '')), 0, 255),
                'created_at' => date('Y-m-d H:i:s'),
            ];
            $pdo->exec('BEGIN IMMEDIATE');
            $prev = (string)($pdo->query("SELECT hash FROM rodo_audit ORDER BY id DESC LIMIT 1")->fetchColumn() ?: '');
            $row['prev_hash'] = $prev;
            $row['hash'] = self::hashRow($row);
            $st = $pdo->prepare("INSERT INTO rodo_audit (" . implode(',', array_keys($row)) . ") VALUES (" . rtrim(str_repeat('?,', count($row)), ',') . ")");
            $st->execute(array_values($row));
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try { self::$pdo?->exec('ROLLBACK'); } catch (\Throwable) {}
            error_log('[AuditLogger] ' . $e->getMessage());
            if ($strict) throw $e;
        }
    }

    private static function hashRow(array $r): string
    {
        $keys = ['user_id', 'target_person_id', 'target_table', 'target_id', 'action', 'field_name', 'details', 'ip_address', 'user_agent', 'created_at', 'prev_hash'];
        return hash('sha256', implode("\x1f", array_map(fn($k) => (string)($r[$k] ?? ''), $keys)));
    }

    /** Sprawdza łańcuch skrótów. @return array{ok:bool, rows:int, broken_at:?int} */
    public static function verify(): array
    {
        $prev = ''; $n = 0;
        foreach (self::db()->query("SELECT * FROM rodo_audit ORDER BY id") as $r) {
            $n++;
            if ($r['prev_hash'] !== $prev || self::hashRow($r) !== $r['hash']) return ['ok' => false, 'rows' => $n, 'broken_at' => (int)$r['id']];
            $prev = $r['hash'];
        }
        return ['ok' => true, 'rows' => $n, 'broken_at' => null];
    }

    /** Wyszukiwanie do podglądu w module RODO. */
    public static function search(array $f, int $limit = 100, int $offset = 0): array
    {
        $w = ['1=1']; $p = [];
        if (!empty($f['action'])) { $w[] = 'action = ?'; $p[] = $f['action']; }
        if (!empty($f['user_id'])) { $w[] = 'user_id = ?'; $p[] = (int)$f['user_id']; }
        if (!empty($f['table'])) { $w[] = 'target_table = ?'; $p[] = $f['table']; }
        if (!empty($f['from'])) { $w[] = 'created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
        if (!empty($f['to'])) { $w[] = 'created_at <= ?'; $p[] = $f['to'] . ' 23:59:59'; }
        $where = implode(' AND ', $w);
        $st = self::db()->prepare("SELECT COUNT(*) FROM rodo_audit WHERE $where"); $st->execute($p);
        $total = (int)$st->fetchColumn();
        $st = self::db()->prepare("SELECT * FROM rodo_audit WHERE $where ORDER BY id DESC LIMIT " . (int)$limit . " OFFSET " . (int)$offset); $st->execute($p);
        return ['rows' => $st->fetchAll(), 'total' => $total];
    }
}
