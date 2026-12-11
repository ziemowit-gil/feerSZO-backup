<?php
/**
 * Polityka bezpieczeństwa z wersjami: kolejne wersje (szkic → opublikowana) i akceptacja każdej opublikowanej wersji
 * przez konta w zakresie (wszyscy / kadra: admin i redaktor) — data, IP, przeglądarka. Bramka w firstLoginGate().
 */
final class SecurityPolicy {
    public const SCOPES = ['wszyscy' => 'wszystkie konta w SZO', 'kadra' => 'kadra (administratorzy i redaktorzy)'];
    public const URL = '/modules/rodo_register/polityka.php';

    public static function migrate(): void {
        static $done = false; if ($done) return; $done = true;
        db()->exec("CREATE TABLE IF NOT EXISTS rodo_policies (
            id INTEGER PRIMARY KEY AUTOINCREMENT, wersja TEXT NOT NULL, tytul TEXT NOT NULL, tresc TEXT NOT NULL DEFAULT '',
            dotyczy TEXT NOT NULL DEFAULT 'wszyscy', opublikowano_at TEXT, created_by INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        db()->exec("CREATE TABLE IF NOT EXISTS rodo_policy_acceptances (
            id INTEGER PRIMARY KEY AUTOINCREMENT, policy_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
            accepted_at TEXT NOT NULL, ip TEXT NOT NULL DEFAULT '', user_agent TEXT NOT NULL DEFAULT '', UNIQUE(policy_id, user_id))");
    }

    /** Obowiązująca (ostatnio opublikowana) wersja albo null. */
    public static function current(): ?array {
        self::migrate();
        return db_one("SELECT * FROM rodo_policies WHERE opublikowano_at IS NOT NULL ORDER BY opublikowano_at DESC, id DESC LIMIT 1") ?: null;
    }

    public static function inScope(array $user, array $p): bool {
        if (($p['dotyczy'] ?? 'wszyscy') === 'kadra') return in_array((string)($user['role'] ?? ''), ['admin', 'editor'], true);
        return true;
    }

    public static function accepted(int $policyId, int $userId): ?array {
        self::migrate();
        return db_one("SELECT * FROM rodo_policy_acceptances WHERE policy_id = ? AND user_id = ?", [$policyId, $userId]) ?: null;
    }

    /** Polityka do zaakceptowania przez to konto albo null. */
    public static function pendingFor(array $user): ?array {
        $p = self::current();
        if (!$p || !self::inScope($user, $p)) return null;
        return self::accepted((int)$p['id'], (int)$user['id']) ? null : $p;
    }

    public static function accept(array $p, array $user): void {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        db_exec("INSERT OR IGNORE INTO rodo_policy_acceptances (policy_id, user_id, accepted_at, ip, user_agent) VALUES (?, ?, ?, ?, ?)",
            [(int)$p['id'], (int)$user['id'], date('Y-m-d H:i:s'), mb_substr($ip, 0, 64), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300)]);
        try {
            require_once __DIR__ . '/ConsentLog.php';
            ConsentLog::migrate();
            // Nowa wersja = nowe zdarzenie: poprzednią akceptację „zamyka” wpis z odnośnikiem do wersji
            db_insert('rodo_consent_events', ['subject_type' => 'konto', 'subject_id' => (int)$user['id'], 'subject_name' => (string)($user['name'] ?? ''), 'kind' => 'polityka', 'granted' => 1,
                'source' => 'polityka bezpieczeństwa', 'source_ref' => 'wersja ' . $p['wersja'], 'actor' => (string)($user['name'] ?? ''), 'ip' => mb_substr($ip, 0, 64), 'note' => '', 'event_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) { error_log('[polityka] historia zgód: ' . $e->getMessage()); }
        try {
            require_once __DIR__ . '/AuditLogger.php';
            AuditLogger::log('policy_accept', 'rodo_policies', (int)$p['id'], 'wersja', null, ['wersja' => $p['wersja']]);
        } catch (\Throwable $e) { error_log('[polityka] dziennik: ' . $e->getMessage()); }
    }

    /** Bramka: przekierowanie na stronę akceptacji (tylko zwykłe wejścia GET). */
    public static function gate(array $user): void {
        if (PHP_SAPI === 'cli' || headers_sent() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_GET['_ajax']) || isset($_GET['ajax']) || !empty($_SESSION['_admin_original'])) return;
        $path = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '');
        foreach ([self::URL, '/auth/', '/api/', '/admin/api/', '/user/verify_reset.php', '/panel/password.php'] as $p) if (str_contains($path, $p)) return;
        try { $pend = self::pendingFor($user); } catch (\Throwable $e) { error_log('[polityka] bramka: ' . $e->getMessage()); return; }
        if (!$pend) return;
        header('Location: ' . APP_URL . self::URL . '?next=' . rawurlencode((string)($_SERVER['REQUEST_URI'] ?? '/')));
        exit;
    }

    /** Statystyka akceptacji obowiązującej wersji: [wymagane, zaakceptowane, brak => [users]]. */
    public static function stats(array $p): array {
        $users = db_all("SELECT id, name, email, role FROM users WHERE is_active = 1 AND merged_into_id IS NULL AND email <> 'serwis@local' ORDER BY name");
        $users = array_values(array_filter($users, fn($u) => self::inScope($u, $p)));
        $acc = array_column(db_all("SELECT user_id, accepted_at, ip FROM rodo_policy_acceptances WHERE policy_id = ?", [(int)$p['id']]), null, 'user_id');
        $ok = []; $brak = [];
        foreach ($users as $u) { if (isset($acc[$u['id']])) $ok[] = $u + $acc[$u['id']]; else $brak[] = $u; }
        return ['wymagane' => count($users), 'ok' => $ok, 'brak' => $brak];
    }
}
