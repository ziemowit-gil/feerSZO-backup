<?php
declare(strict_types=1);

/**
 * tasks/lib/tasksActionWorkspaces.php — obszar Zadań dla każdego Działania (projektu) z /dzialania.
 * Polecenie 2026-11-30: „ogarnij jakoś te obszary i utwórz obszar per projekt”; decyzje: członkowie = koordynator
 * (rola admin, czyli lider obszaru) + wolontariusze z aktywnych umów z kontem SZO (rola member), skład uzgadnia się sam.
 *
 *   • task_workspaces.action_id wiąże obszar z działaniem (jeden obszar na działanie);
 *   • obszar zakładamy dla działania, które trwa (status inny niż zakończone/anulowane); nazwa obszaru = nazwa działania,
 *     zmiana nazwy działania zmienia nazwę obszaru; zakończone albo anulowane → obszar nieaktywny (nic nie kasujemy),
 *     wznowione → znowu aktywny;
 *   • członków dopisanych automatycznie znaczy task_workspace_members.auto_action = 1 — tylko ich wypisujemy, gdy przestaną
 *     pasować (zmiana koordynatora, koniec umowy); osób dopisanych ręcznie nie ruszamy;
 *   • pliki obszaru leżą w folderze działania na Atlasie „Projekty/{działanie}” (CloudActionFolders podpina go jako folder
 *     obszaru w ws_cloud_roots), dostęp w chmurze daje grupa działania, więc WsCloud nie udostępnia go osobom.
 * Wywołuje CloudTeamsSync::run() na początku (CRON sso_cloud_teams co 2 min), działa też bez chmury.
 */

final class TasksActionWorkspaces
{
    public const COLOR = '#0E7490';
    public const ICON  = 'bi-rocket-takeoff';

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        foreach ([
            "ALTER TABLE task_workspaces ADD COLUMN action_id INTEGER DEFAULT NULL",
            "ALTER TABLE task_workspace_members ADD COLUMN auto_action INTEGER NOT NULL DEFAULT 0",
        ] as $sql) {
            try { db()->exec($sql); } catch (\Throwable $e) {}   // kolumna już jest
        }
        try { db()->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_task_workspaces_action ON task_workspaces(action_id) WHERE action_id IS NOT NULL"); } catch (\Throwable $e) {}
    }

    /** Obszar działania: ['id','name','is_active'] albo null. */
    public static function forAction(int $actionId): ?array
    {
        try {
            self::migrate();
            return db_one("SELECT id, name, is_active FROM task_workspaces WHERE action_id = ?", [$actionId]) ?: null;
        } catch (\Throwable $e) { return null; }
    }

    /** Numer działania obszaru albo 0. */
    public static function actionOf(int $wsId): int
    {
        try {
            self::migrate();
            return (int)(db_one("SELECT action_id FROM task_workspaces WHERE id = ?", [$wsId])['action_id'] ?? 0);
        } catch (\Throwable $e) { return 0; }
    }

    /** Osoby, które powinny być w obszarze działania: [user_id => rola]. */
    public static function wanted(array $a): array
    {
        $want = [];
        $today = date('Y-m-d');
        $in = function_exists('contractStatusSqlList') ? contractStatusSqlList('active') : "'podpisana','w realizacji','aneks'";
        try {
            $rows = db_all("SELECT DISTINCT u.id FROM umowy_wolontariat w JOIN users u ON lower(u.email) = lower(w.email) AND COALESCE(u.is_active, 1) = 1
                             WHERE w.action_id = ? AND COALESCE(w.email, '') <> '' AND w.status IN ($in)
                               AND (COALESCE(w.data_zakonczenia, '') = '' OR w.data_zakonczenia >= ?)", [(int)$a['id'], $today]);
            foreach ($rows as $r) $want[(int)$r['id']] = 'member';
        } catch (\Throwable $e) {}   // bez umów wolontariackich: sam koordynator
        $k = (int)($a['koordynator_id'] ?? 0);
        if ($k > 0 && db_one("SELECT 1 AS x FROM users WHERE id = ? AND COALESCE(is_active, 1) = 1", [$k])) $want[$k] = 'admin';
        return $want;
    }

    /**
     * Uzgodnienie wszystkich działań. Zwraca list<['id','name','ws','state','added','removed']>,
     * state: 'utworzony' | 'do utworzenia' | 'jest' | 'nowa nazwa' | 'wyłączony' | 'włączony'.
     */
    public static function sync(bool $dry = false): array
    {
        self::migrate();
        try {
            $actions = db_all("SELECT id, nazwa, status, koordynator_id FROM actions ORDER BY id");
        } catch (\Throwable $e) { return []; }   // bez modułu Działania
        $out = [];
        $now = date('Y-m-d H:i:s');
        foreach ($actions as $a) {
            $id = (int)$a['id'];
            $name = trim(preg_replace('/\s+/u', ' ', (string)$a['nazwa']) ?? '') ?: 'Działanie ' . $id;
            $active = !in_array((string)$a['status'], ['zakończone', 'anulowane'], true);
            $ws = db_one("SELECT id, name, is_active FROM task_workspaces WHERE action_id = ?", [$id]);
            if (!$ws && !$active) continue;
            $row = ['id' => $id, 'name' => $name, 'ws' => (int)($ws['id'] ?? 0), 'state' => 'jest', 'added' => [], 'removed' => []];
            if (!$ws) {
                $row['state'] = $dry ? 'do utworzenia' : 'utworzony';
                if (!$dry) $row['ws'] = self::create($id, $name, $a, $now);
            } else {
                if ($ws['name'] !== $name) {
                    $row['state'] = 'nowa nazwa';
                    if (!$dry) db_exec("UPDATE task_workspaces SET name = ?, updated_at = ? WHERE id = ?", [$name, $now, (int)$ws['id']]);
                }
                if ((int)$ws['is_active'] !== ($active ? 1 : 0)) {
                    $row['state'] = $active ? 'włączony' : 'wyłączony';
                    if (!$dry) db_exec("UPDATE task_workspaces SET is_active = ?, updated_at = ? WHERE id = ?", [$active ? 1 : 0, $now, (int)$ws['id']]);
                }
            }
            if ($row['ws'] && $active) self::members($row, self::wanted($a), $dry, $now);
            $out[] = $row;
        }
        return $out;
    }

    private static function create(int $actionId, string $name, array $a, string $now): int
    {
        $base = preg_replace('/-+/', '-', trim(preg_replace('/[^a-z0-9\-]/', '-', strtr(mb_strtolower($name), ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z'])) ?? '', '-')) ?: 'dzialanie';
        $slug = 'projekt-' . $base;
        for ($n = 2; db_one("SELECT id FROM task_workspaces WHERE slug = ?", [$slug]); $n++) $slug = 'projekt-' . $base . '-' . $n;
        $by = (int)($a['koordynator_id'] ?? 0)
            ?: (int)(db_one("SELECT id FROM users WHERE role = 'admin' AND COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 1")['id'] ?? 1);
        $id = (int)db_insert('task_workspaces', [
            'slug' => $slug, 'name' => $name,
            'description' => 'Projekt z modułu Działania. Pliki są w chmurze w folderze Projekty, skład uzgadnia się z działaniem.',
            'color' => self::COLOR, 'icon' => self::ICON, 'is_active' => 1, 'created_by' => $by,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        db_exec("UPDATE task_workspaces SET action_id = ? WHERE id = ?", [$actionId, $id]);
        foreach ([['Do zrobienia', 1, 0, '#e2e8f0'], ['W trakcie', 2, 0, '#2563eb'], ['Do sprawdzenia', 3, 0, '#f59e0b'], ['Gotowe', 4, 1, '#16a34a']] as [$ln, $lp, $ld, $lc]) {
            db_insert('task_lists', ['workspace_id' => $id, 'name' => $ln, 'position' => $lp, 'color' => $lc, 'is_done_state' => $ld, 'created_at' => $now, 'updated_at' => $now]);
        }
        return $id;
    }

    /** Członkowie automatyczni: dopisuje brakujących, wypisuje niepasujących (tylko auto_action = 1). */
    private static function members(array &$row, array $want, bool $dry, string $now): void
    {
        $ws = $row['ws'];
        $cur = [];
        foreach (db_all("SELECT user_id, role, auto_action FROM task_workspace_members WHERE workspace_id = ?", [$ws]) as $m) $cur[(int)$m['user_id']] = $m;
        foreach ($want as $uid => $role) {
            $m = $cur[$uid] ?? null;
            if (!$m) {
                $row['added'][] = $uid;
                if (!$dry) db_exec("INSERT INTO task_workspace_members (workspace_id, user_id, role, added_by, added_at, auto_action) VALUES (?, ?, ?, 0, ?, 1)", [$ws, $uid, $role, $now]);
            } elseif ((int)$m['auto_action'] === 1 && $m['role'] !== $role) {
                if (!$dry) db_exec("UPDATE task_workspace_members SET role = ? WHERE workspace_id = ? AND user_id = ?", [$role, $ws, $uid]);
            }
        }
        foreach ($cur as $uid => $m) {
            if ((int)$m['auto_action'] !== 1 || isset($want[$uid])) continue;
            $row['removed'][] = $uid;
            if (!$dry) db_exec("DELETE FROM task_workspace_members WHERE workspace_id = ? AND user_id = ? AND auto_action = 1", [$ws, $uid]);
        }
    }

    public static function summary(array $rows): string
    {
        $n = fn(array $st) => count(array_filter($rows, fn($r) => in_array($r['state'], $st, true)));
        return 'obszary działań: ' . count($rows) . ', nowe: ' . $n(['utworzony', 'do utworzenia']) . ', zmienione: ' . $n(['nowa nazwa', 'wyłączony', 'włączony'])
             . ', dopisani: ' . array_sum(array_map(fn($r) => count($r['added']), $rows)) . ', wypisani: ' . array_sum(array_map(fn($r) => count($r['removed']), $rows));
    }
}
