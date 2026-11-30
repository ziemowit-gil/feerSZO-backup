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
 * Obszary Zadań mają własne foldery „Obszary zadań/{obszar}” z udostępnieniami według roli (modules/wsCloud), tu ich nie ruszamy.
 * Wywołuje CloudTeamsSync::run() po grupach (CRON sso_cloud_teams co 2 min, /ssoadmin#zespoly, cli/ssoCloudTeamsSync.php).
 */
require_once dirname(__DIR__) . '/lib/CloudGroupFolders.php';
require_once dirname(__DIR__) . '/lib/SsoConfig.php';

final class CloudActionFolders
{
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
        if (!$dry) self::ensureTable();

        foreach ($actions as $a) {
            $id = (int)$a['id'];
            $gid = CloudTeamsSync::ACTION_PREFIX . $id;
            $f = $byAction[$id] ?? null;
            if (!$f && (!$a['active'] || !isset($have[$gid]))) continue;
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
                        $gf->grant($fid, $gid);
                        $f = ['id' => $fid, 'mount' => $want, 'groups' => [$gid => CloudGroupFolders::PERM_ALL]];
                    }
                    $taken[mb_strtolower($want)] = $f['id'] ?? -$id;
                } else {
                    if (!$a['active']) $row['state'] = 'zakończone';
                    elseif ($f['mount'] !== $want) {
                        $row['state'] = $dry ? 'do zmiany nazwy' : 'nowa nazwa';
                        if (!$dry) { $gf->rename($f['id'], $want); unset($taken[mb_strtolower($f['mount'])]); $f['mount'] = $want; }
                        $taken[mb_strtolower($want)] = $f['id'];
                        $row['mount'] = $want;
                    }
                    if ($a['active'] && ($f['groups'][$gid] ?? 0) !== CloudGroupFolders::PERM_ALL && !$dry) {
                        $gf->grant($f['id'], $gid, CloudGroupFolders::PERM_ALL, isset($f['groups'][$gid]));
                    }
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
