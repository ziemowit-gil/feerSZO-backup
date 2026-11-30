<?php
declare(strict_types=1);

/**
 * modules/sso_logto/logic/CloudActionFolders.php — każde Działanie z SZO (/dzialania) ma w chmurze folder zespołowy
 * „Projekty/{nazwa działania}” (polecenie 2026-11-30: „połącz przenoszenie działań i obszarów z SZO … na nowy dysk”).
 *
 * Zasady:
 *   • folder dostaje grupa szo-dzialanie-{id} (CloudTeamsSync: koordynator + wolontariusze z aktywnych umów) z pełnymi prawami,
 *     więc w „Projekty” każdy widzi tylko swoje działania obok wspólnych plików folderu „Projekty”;
 *   • folder zakładamy, gdy w chmurze jest już grupa działania (czyli ktoś z niej ma konto) i działanie trwa;
 *   • zmiana nazwy działania w SZO = zmiana nazwy folderu; działanie zakończone albo anulowane: folder zostaje, a grupa jest
 *     pusta (pliki nie giną, administrator chmury je widzi);
 *   • folder działania rozpoznajemy po grupie szo-dzialanie-{id} w folderze pod „Projekty/”, bez zapamiętanych numerów;
 *     tabela cloud_action_folders trzyma tylko adres do pokazania na karcie działania.
 * Folder nadrzędny: ustawienie cloud_actions_root (domyślnie „Projekty”; „-” wyłącza foldery działań).
 * Obszar Zadań działania (tasks/lib/tasksActionWorkspaces.php) używa tego samego folderu (ws_cloud_roots, grupa admin daje dostęp
 * kontu API SZO); pozostałe obszary mają własne foldery „Obszary zadań/{obszar}” (modules/wsCloud).
 * Wywołuje CloudTeamsSync::run() po grupach (CRON sso_cloud_teams co 2 min, /ssoadmin#zespoly, cli/ssoCloudTeamsSync.php).
 */
require_once dirname(__DIR__) . '/lib/CloudGroupFolders.php';
require_once dirname(__DIR__) . '/lib/SsoConfig.php';

final class CloudActionFolders
{
    /** Grupa administratorów chmury (należy do niej konto API SZO). */
    public const ADMIN_GROUP = 'admin';

    /**
     * Folder działania = folder obszaru Zadań tego działania (ws_cloud_roots, właściciel = konto API). Po zmianie nazwy folderu
     * przepisuje zapamiętane ścieżki folderów i plików obszaru (ws_folders, ws_files), bo WsCloud pobiera pliki po ścieżce.
     */
    private static function linkWorkspace(CloudApi $api, int $wsId, string $mount, ?string $oldMount): void
    {
        require_once dirname(__DIR__, 3) . '/modules/wsCloud/lib/WsCloud.php';
        WsCloud::migrate();
        $row = db_one("SELECT path, owner FROM ws_cloud_roots WHERE workspace_id = ?", [$wsId]);
        if ($row && $row['path'] === $mount) return;
        $st = $api->ownStat($mount);
        if (!$st) return;   // konto API jeszcze nie widzi folderu (grupa admin dodana przed chwilą): następny przebieg
        $old = $row ? (string)$row['path'] : (string)$oldMount;
        db()->beginTransaction();
        try {
            db_exec("INSERT OR REPLACE INTO ws_cloud_roots (workspace_id, path, fileid, owner, shares_at, shares_error, created_at)
                     VALUES (?, ?, ?, ?, NULL, '', COALESCE((SELECT created_at FROM ws_cloud_roots WHERE workspace_id = ?), datetime('now','localtime')))",
                    [$wsId, $mount, (int)($st['fileid'] ?? 0), $api->apiUid(), $wsId]);
            if ($old !== '' && $old !== $mount) {
                foreach (['ws_folders', 'ws_files'] as $t) {
                    db_exec("UPDATE {$t} SET remote_path = ? || substr(remote_path, ?) WHERE workspace_id = ? AND (remote_path = ? OR remote_path LIKE ?)",
                            [$mount, mb_strlen($old) + 1, $wsId, $old, $old . '/%']);
                }
            }
            db()->commit();
        } catch (\Throwable $e) {
            db()->rollBack();
            throw $e;
        }
        if (!$row) {
            // pierwsze podpięcie: Readme.md z linkami do karty działania i tablicy projektu
            $app = rtrim(APP_URL, '/');
            $actionId = (int)(db_one("SELECT action_id FROM task_workspaces WHERE id = ?", [$wsId])['action_id'] ?? 0);
            WsCloud::readme($mount, "# " . basename($mount) . "\n\nFolder projektu z modułu Działania w SZO. Widzą go koordynator i wolontariusze działania.\n\n"
                . "- [Karta działania](" . $app . '/dzialania/' . $actionId . ")\n- [Tablica projektu w Zadaniach](" . $app . '/tasks/index.php?ws=' . $wsId . ")\n\n"
                . "Pliki zadań są w podfolderze Zadania.\n");
        }
    }


    public static function root(): string
    {
        $r = function_exists('org_setting') ? trim((string)org_setting('cloud_actions_root')) : '';
        if ($r === '-') return '';
        $r = trim($r !== '' ? $r : 'Projekty', " /");
        return $r;
    }

    /** Nazwa folderu z nazwy działania: bez ukośników i znaków sterujących, pojedyncze spacje, do 80 znaków. */
    public static function folderName(string $name, int $id): string
    {
        $n = preg_replace('/[\/\\\\:*?"<>|\x00-\x1F]+/u', ' ', $name) ?? '';
        $n = trim(preg_replace('/\s+/u', ' ', $n) ?? '', " .");
        if (mb_strlen($n) > 80) $n = rtrim(mb_substr($n, 0, 80), " .");
        return $n !== '' ? $n : 'Działanie ' . $id;
    }

    private static function ensureTable(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        db()->exec("CREATE TABLE IF NOT EXISTS cloud_action_folders (
            action_id  INTEGER PRIMARY KEY,
            folder_id  INTEGER NOT NULL,
            mount      TEXT NOT NULL,
            synced_at  TEXT NOT NULL DEFAULT (datetime('now','localtime'))
        )");
    }

    /** Folder działania do pokazania na jego karcie: ['mount', 'url'] albo null. */
    public static function forAction(int $actionId): ?array
    {
        try {
            self::ensureTable();
            $r = db_one("SELECT mount FROM cloud_action_folders WHERE action_id = ?", [$actionId]);
        } catch (\Throwable $e) { return null; }
        if (!$r) return null;
        require_once dirname(__DIR__) . '/lib/SsoConfig.php';
        $base = SsoConfig::cloudUrl();
        if ($base === '') return null;
        $mount = (string)$r['mount'];
        return ['mount' => $mount, 'url' => $base . '/apps/files/files?dir=' . rawurlencode('/' . $mount)];
    }

    /**
     * @param array $actions  CloudTeamsSync::actions() (id, name, active)
     * @param array $groupIds gid grup działań, które są (albo w podglądzie będą) w chmurze
     * @return array ['rows' => list<['id','name','mount','state','error']>, 'error' => '']
     *   state: 'utworzony' | 'do utworzenia' | 'jest' | 'nowa nazwa' | 'do zmiany nazwy' | 'zakończone'
     */
    public static function run(CloudApi $api, array $actions, array $groupIds, bool $dry = false): array
    {
        $res = ['rows' => [], 'error' => ''];
        $root = self::root();
        if ($root === '' || SsoConfig::cloudKind() === 'owncloud') return $res;   // groupfolders tylko w Nextcloudzie
        $gf = new CloudGroupFolders($api);
        try {
            $all = $gf->all();
        } catch (\Throwable $e) {
            // brak aplikacji groupfolders albo chmura niedostępna: grupy działają dalej, foldery w następnym przebiegu
            $res['error'] = $e->getMessage();
            return $res;
        }
        $byAction = [];
        $taken = [];
        foreach ($all as $f) {
            $taken[mb_strtolower($f['mount'])] = $f['id'];
            if (!str_starts_with($f['mount'], $root . '/')) continue;
            foreach ($f['groups'] as $gid => $perm) {
                if (preg_match('/^' . preg_quote(CloudTeamsSync::ACTION_PREFIX, '/') . '(\d+)$/', $gid, $m)) $byAction[(int)$m[1]] = $f;
            }
        }
        $have = array_flip($groupIds);
        self::ensureTable();
        // folder założony, zanim powstała grupa działania (sam obszar Zadań): rozpoznajemy po zapamiętanym numerze
        foreach (db_all("SELECT action_id, folder_id FROM cloud_action_folders") as $k) {
            if (!isset($byAction[(int)$k['action_id']]) && isset($all[(int)$k['folder_id']])) $byAction[(int)$k['action_id']] = $all[(int)$k['folder_id']];
        }
        require_once dirname(__DIR__, 3) . '/tasks/lib/tasksActionWorkspaces.php';

        foreach ($actions as $a) {
            $id = (int)$a['id'];
            $gid = CloudTeamsSync::ACTION_PREFIX . $id;
            $f = $byAction[$id] ?? null;
            $ws = TasksActionWorkspaces::forAction($id);
            $hasGroup = isset($have[$gid]);
            if (!$f && (!$a['active'] || (!$hasGroup && !$ws))) continue;
            $want = $root . '/' . self::folderName((string)$a['name'], $id);
            // ta sama nazwa u innego folderu (dwa działania o jednej nazwie): dopisujemy numer działania
            $owner = $taken[mb_strtolower($want)] ?? null;
            if ($owner !== null && (!$f || $owner !== $f['id'])) $want .= ' (' . $id . ')';
            $row = ['id' => $id, 'name' => (string)$a['name'], 'mount' => $f['mount'] ?? $want, 'state' => 'jest', 'error' => ''];
            try {
                if (!$f) {
                    $row['state'] = $dry ? 'do utworzenia' : 'utworzony';
                    if (!$dry) {
                        $fid = $gf->create($want);
                        $f = ['id' => $fid, 'mount' => $want, 'groups' => []];
                    }
                    $taken[mb_strtolower($want)] = $f['id'] ?? -$id;
                    $oldMount = null;
                } else {
                    $oldMount = $f['mount'];
                    if (!$a['active']) $row['state'] = 'zakończone';
                    elseif ($f['mount'] !== $want) {
                        $row['state'] = $dry ? 'do zmiany nazwy' : 'nowa nazwa';
                        if (!$dry) { $gf->rename($f['id'], $want); unset($taken[mb_strtolower($f['mount'])]); $f['mount'] = $want; }
                        $taken[mb_strtolower($want)] = $f['id'];
                        $row['mount'] = $want;
                    }
                }
                if ($f && !$dry) {
                    // grupa działania (gdy już jest w chmurze) i grupa administratorów chmury (konto API SZO zapisuje pliki zadań)
                    foreach (array_filter([$a['active'] && $hasGroup ? $gid : '', $ws ? self::ADMIN_GROUP : '']) as $g) {
                        if (($f['groups'][$g] ?? 0) !== CloudGroupFolders::PERM_ALL) {
                            $gf->grant($f['id'], $g, CloudGroupFolders::PERM_ALL, isset($f['groups'][$g]));
                            $f['groups'][$g] = CloudGroupFolders::PERM_ALL;
                        }
                    }
                    if ($ws) self::linkWorkspace($api, (int)$ws['id'], $f['mount'], $oldMount);
                }
                if (!$dry && $f) {
                    db_exec("INSERT INTO cloud_action_folders (action_id, folder_id, mount, synced_at) VALUES (?, ?, ?, datetime('now','localtime'))
                             ON CONFLICT(action_id) DO UPDATE SET folder_id = excluded.folder_id, mount = excluded.mount, synced_at = excluded.synced_at",
                            [$id, $f['id'], $f['mount']]);
                }
            } catch (\Throwable $e) {
                $row['error'] = $e->getMessage();
            }
            $res['rows'][] = $row;
        }
        return $res;
    }
}
