<?php
/**
 * includes/workspaces.php — Serwis plików obszarów roboczych zadań (dawniej „Koszulki”).
 *
 * Foldery i pliki obszarów (task_workspaces) leżą w chmurze Nextcloud (od 2026-11-13 zamiast SharePointa, polecenie
 * „w zadaniach wywal Microsoft i dodaj Nextcloud”); lokalna baza trzyma metadane, uprawnienia i powiązania z zadaniami.
 * Układ w chmurze i udostępnienia członkom: modules/wsCloud/lib/WsCloud.php.
 * Stare wiersze z provider='sharepoint' (sprzed zmiany): foldery przenoszą się do chmury same przy pierwszym użyciu
 * (ws_cloud_folder), pliki przenosi cli/wsSharepointToCloud.php.
 *
 * ACL: delegowane do task_workspace_role() — te same role co moduł Zadania.
 */

require_once __DIR__ . '/tasks.php';
require_once dirname(__DIR__) . '/modules/wsCloud/lib/WsCloud.php';

// ── Auto-migracja schematu ────────────────────────────────────────────────────
(function () {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo  = db();

    // ws_folders — koszulki per workspace + metadane SP
    $pdo->exec("CREATE TABLE IF NOT EXISTS ws_folders (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id     INTEGER NOT NULL REFERENCES task_workspaces(id) ON DELETE CASCADE,
        name             TEXT    NOT NULL,
        description      TEXT    NOT NULL DEFAULT '',
        provider         TEXT    NOT NULL DEFAULT 'sharepoint',
        remote_folder_id TEXT,
        remote_path      TEXT    NOT NULL DEFAULT '',
        drive_id         TEXT    NOT NULL DEFAULT '',
        created_by       INTEGER REFERENCES users(id),
        created_at       TEXT    NOT NULL DEFAULT (datetime('now')),
        updated_at       TEXT    NOT NULL DEFAULT (datetime('now'))
    )");

    // ws_files — metadane plików (bajty są w SP)
    $pdo->exec("CREATE TABLE IF NOT EXISTS ws_files (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        folder_id       INTEGER NOT NULL REFERENCES ws_folders(id) ON DELETE CASCADE,
        workspace_id    INTEGER NOT NULL,
        name            TEXT    NOT NULL,
        original_name   TEXT    NOT NULL DEFAULT '',
        mime_type       TEXT    NOT NULL DEFAULT '',
        file_size       INTEGER NOT NULL DEFAULT 0,
        provider        TEXT    NOT NULL DEFAULT 'sharepoint',
        remote_item_id  TEXT,
        remote_path     TEXT    NOT NULL DEFAULT '',
        drive_id        TEXT    NOT NULL DEFAULT '',
        web_url         TEXT    NOT NULL DEFAULT '',
        uploaded_by     INTEGER REFERENCES users(id),
        created_at      TEXT    NOT NULL DEFAULT (datetime('now')),
        updated_at      TEXT    NOT NULL DEFAULT (datetime('now')),
        deleted_at      TEXT
    )");

    // ws_task_files — relacja wiele-do-wielu: zadanie ↔ plik
    $pdo->exec("CREATE TABLE IF NOT EXISTS ws_task_files (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        task_id   INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE,
        file_id   INTEGER NOT NULL REFERENCES ws_files(id) ON DELETE CASCADE,
        linked_by INTEGER REFERENCES users(id),
        linked_at TEXT    NOT NULL DEFAULT (datetime('now')),
        UNIQUE(task_id, file_id)
    )");

    // Przyrostowe kolumny (bezpieczne ALTER TABLE)
    foreach ([
        "ALTER TABLE ws_folders ADD COLUMN site_id TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE ws_files   ADD COLUMN description TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE ws_folders ADD COLUMN task_id INTEGER REFERENCES tasks(id) ON DELETE SET NULL",
    ] as $sql) {
        try { $pdo->exec($sql); } catch (\Throwable $e) {}
    }
})();

// ── Chmura ────────────────────────────────────────────────────────────────────

/**
 * Czy pliki obszarów są dostępne: chmura plików skonfigurowana (SsoConfig: adres + konto API).
 * Bez niej strony modułu pokazują panel ws_render_unavailable(), a API odmawia (503).
 */
function ws_available(): bool {
    static $ok = null;
    return $ok ??= WsCloud::available();
}

/** Powód niedostępności (tekst dla użytkownika). */
function ws_unavailable_reason(): string {
    return 'Chmura plików (' . WsCloud::label() . ') nie jest skonfigurowana w SZO.';
}

/**
 * Panel „pliki obszaru niedostępne” (Bootstrap + ikony; działa w układzie administracji i w module Zadań).
 * Administrator dostaje link do ustawień chmury (/ssoadmin#chmura).
 */
function ws_render_unavailable(string $feature, string $detail = ''): void {
    $admin = function_exists('is_admin') && is_admin();
    $url = rtrim(defined('APP_URL') ? APP_URL : '', '/') . '/ssoadmin#chmura';
    echo '<section class="card border-warning shadow-sm my-3" aria-labelledby="wsc-blocked-h"><div class="card-body text-center py-4 px-3">'
       . '<i class="bi bi-cloud-slash text-warning-emphasis d-block mb-2" style="font-size:2.4rem" aria-hidden="true"></i>'
       . '<h2 class="h5 fw-bold mb-2" id="wsc-blocked-h">' . h($feature) . ': chmura plików niedostępna</h2>'
       . '<p class="mb-2">' . h(ws_unavailable_reason()) . '</p>'
       . ($detail !== '' ? '<p class="small text-body-secondary mb-3">' . h($detail) . '</p>' : '')
       . ($admin ? '<a class="btn btn-primary btn-sm" href="' . h($url) . '"><i class="bi bi-gear me-1" aria-hidden="true"></i>Ustawienia chmury</a>'
                 : '<p class="small mb-0">Poproś administratora o podłączenie chmury plików.</p>')
       . '</div></section>';
}

/**
 * Folder w chmurze dla wiersza ws_folders. Stary wiersz z SharePointa (provider ≠ 'nextcloud') dostaje folder w chmurze
 * o tej samej nazwie (folder zadania: „Zadania/…”), a wiersz jest przepisywany na chmurę. Zwraca zaktualizowany wiersz.
 */
function ws_cloud_folder(array $folder): array {
    if (($folder['provider'] ?? '') === 'nextcloud' && (string)($folder['remote_path'] ?? '') !== '') return $folder;
    $rel = !empty($folder['task_id'])
        ? 'Zadania/' . mb_substr(WsCloud::name((string)$folder['name'], 'Zadanie'), 0, 90) . ' (ZAD-' . (int)$folder['task_id'] . ')'
        : WsCloud::name((string)$folder['name']);
    $nc = WsCloud::ensureFolder((int)$folder['workspace_id'], $rel);
    db()->prepare("UPDATE ws_folders SET provider='nextcloud', remote_folder_id=?, remote_path=?, drive_id=?, site_id='', updated_at=datetime('now') WHERE id=?")
        ->execute([(string)$nc['fileid'], $nc['path'], WsCloud::api()->apiUid(), (int)$folder['id']]);
    return db_one("SELECT * FROM ws_folders WHERE id = ?", [(int)$folder['id']]);
}

/** Link do folderu albo pliku w chmurze ('' gdy brak). */
function ws_cloud_link(array $row): string {
    if (($row['provider'] ?? '') !== 'nextcloud') return '';
    return WsCloud::webUrl((int)($row['remote_item_id'] ?? $row['remote_folder_id'] ?? 0));
}

// ── ACL — delegowane do task_workspace_role ───────────────────────────────────

/**
 * Rola użytkownika w workspace (deleguje do task_workspace_role).
 * Zwraca: 'admin'|'editor'|'member'|'viewer'|null (brak dostępu).
 */
function ws_user_role(int $workspace_id, ?int $user_id = null): ?string {
    return task_workspace_role($workspace_id, $user_id);
}

// ── Macierz uprawnień do plików (tylko moduł Pliki / Koszulki) ───────────────
//
// Role w obszarze (task_workspace_role): viewer = podgląd, member = członek, editor = lider, admin = administrator
// obszaru (i administrator systemu). Macierz „działanie × rola” ma typowe ustawienia poniżej; administrator systemu
// zmienia ją w Zadania → Ustawienia → Uprawnienia do plików (tasks/router.php?_route=/uprawnienia-plikow), zapis
// w org_setting('ws_file_perms') jako JSON. Administrator obszaru ma zawsze wszystkie działania (bez ryzyka blokady).

/** Role obszaru w kolejności uprawnień — etykiety do macierzy. */
function ws_file_roles(): array {
    return ['viewer' => 'Podgląd', 'member' => 'Członek', 'editor' => 'Lider', 'admin' => 'Administrator obszaru'];
}

/** Działania na plikach: klucz => [etykieta, opis, role w typowej macierzy]. */
function ws_file_actions(): array {
    return [
        'view'          => ['Przeglądanie folderów wspólnych', 'Foldery wspólne obszaru i ich pliki. Pliki zadań widzą zawsze wszyscy z dostępem do obszaru.', ['viewer', 'member', 'editor', 'admin']],
        'download'      => ['Pobieranie z folderów wspólnych', 'Pobranie, podgląd PDF i obrazów, otwarcie w chmurze. Pliki zadań pobierają zawsze wszyscy z dostępem do obszaru.', ['viewer', 'member', 'editor', 'admin']],
        'upload'        => ['Wgrywanie plików', 'Do folderów obszaru i do folderu zadania (także z okna zadania).', ['member', 'editor', 'admin']],
        'link'          => ['Przypinanie do zadań', 'Przypięcie pliku z dowolnego folderu do zadania i odpięcie.', ['member', 'editor', 'admin']],
        'delete_own'    => ['Usuwanie własnych plików', 'Tylko pliki wgrane przez tę osobę.', ['member', 'editor', 'admin']],
        'delete_any'    => ['Usuwanie plików innych osób', 'Każdy plik w obszarze.', ['editor', 'admin']],
        'create_folder' => ['Tworzenie folderów', 'Nowe foldery wspólne obszaru.', ['editor', 'admin']],
        'task_folders'  => ['Foldery dla wszystkich zadań', 'Przycisk „Foldery dla zadań” — tworzy brakujące foldery zadań naraz.', ['editor', 'admin']],
        'delete_folder' => ['Usuwanie folderów', 'Usunięcie folderu razem z plikami.', ['editor', 'admin']],
    ];
}

/** Bieżąca macierz: zapisana przez administratora albo typowa; administrator obszaru zawsze ma wszystko. */
function ws_file_matrix(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $saved = json_decode(org_setting('ws_file_perms') ?: '', true);
    $roles = array_keys(ws_file_roles());
    $out = [];
    foreach (ws_file_actions() as $key => [, , $def]) {
        $list = is_array($saved[$key] ?? null) ? array_values(array_intersect($roles, $saved[$key])) : $def;
        if (!in_array('admin', $list, true)) $list[] = 'admin';
        $out[$key] = $list;
    }
    return $cache = $out;
}

/** Zapis macierzy (administrator systemu). $in: [działanie => [role…]]. */
function ws_file_matrix_save(array $in): void {
    $roles = array_keys(ws_file_roles());
    $out = [];
    foreach (array_keys(ws_file_actions()) as $key) {
        $list = array_values(array_intersect($roles, array_map('strval', (array)($in[$key] ?? []))));
        if (!in_array('admin', $list, true)) $list[] = 'admin';
        $out[$key] = $list;
    }
    org_setting_set('ws_file_perms', json_encode($out));
}

/**
 * Czy użytkownik może wykonać działanie na plikach obszaru. 'delete_file' rozstrzyga się na delete_any albo
 * delete_own (wtedy $file musi być wgrany przez tę osobę).
 */
function ws_can(string $action, int $workspace_id, ?int $user_id = null, ?array $file = null): bool {
    $user_id = $user_id ?: (int)(current_user()['id'] ?? 0);
    $role = ws_user_role($workspace_id, $user_id);
    if ($role === null) return false;
    if ($role === 'admin') return true;
    $m = ws_file_matrix();
    if ($action === 'delete_file') {
        if (in_array($role, $m['delete_any'], true)) return true;
        return $file !== null && (int)($file['uploaded_by'] ?? 0) === $user_id && in_array($role, $m['delete_own'], true);
    }
    return in_array($role, $m[$action] ?? [], true);
}

/**
 * Plik zadania: leży w folderze zadania (ws_folders.task_id) albo jest przypięty do zadania (ws_task_files).
 * Pliki zadań widzi i pobiera KAŻDY, kto ma dostęp do obszaru (i tym samym do jego zadań) — macierz uprawnień
 * ogranicza tylko foldery wspólne oraz działania (wgrywanie, przypinanie, usuwanie, foldery).
 */
function ws_is_task_file(array $file): bool {
    $fld = ws_get_folder((int)($file['folder_id'] ?? 0));
    if ($fld && !empty($fld['task_id'])) return true;
    return (bool)db_one("SELECT 1 FROM ws_task_files WHERE file_id = ? LIMIT 1", [(int)$file['id']]);
}

/** Czy użytkownik może zobaczyć/pobrać plik: plik zadania — każdy z dostępem do obszaru; inny — wg macierzy. */
function ws_can_file(string $action, array $file, ?int $user_id = null): bool {
    $ws = (int)$file['workspace_id'];
    if (ws_user_role($ws, $user_id) === null) return false;
    return ws_can($action, $ws, $user_id) || ws_is_task_file($file);
}

/** Wymusza uprawnienie w API (JSON 403 z nazwą brakującego działania). */
function ws_require_perm(string $action, int $workspace_id, ?array $file = null): void {
    if (ws_can($action, $workspace_id, null, $file)) return;
    $lbl = $action === 'delete_file' ? 'Usuwanie tego pliku' : (ws_file_actions()[$action][0] ?? $action);
    if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); http_response_code(403); }
    echo json_encode(['ok' => false, 'error' => 'Brak uprawnienia: ' . $lbl . '. O zmianę poproś lidera lub administratora obszaru.'], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Czy użytkownik może wgrywać pliki — wg macierzy uprawnień do plików (typowo: członek i wyżej).
 */
function ws_can_upload(int $workspace_id, ?int $user_id = null): bool {
    return ws_can('upload', $workspace_id, $user_id);
}

/**
 * Czy użytkownik może zarządzać folderami i usuwać pliki (minimum: editor).
 */
function ws_can_manage(int $workspace_id, ?int $user_id = null): bool {
    $role = ws_user_role($workspace_id, $user_id);
    return in_array($role, ['admin', 'editor'], true);
}

/**
 * Wymusza dostęp (min. viewer). HTTP 403 + JSON jeśli brak.
 */
function ws_require_access(int $workspace_id, string $min_role = 'viewer'): void {
    $order = ['viewer' => 1, 'member' => 2, 'editor' => 3, 'admin' => 4];
    $role  = ws_user_role($workspace_id);
    if ($role === null || ($order[$role] ?? 0) < ($order[$min_role] ?? 1)) {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Brak uprawnień do tego obszaru roboczego.']);
        } else {
            http_response_code(403);
            echo '<p>Brak uprawnień.</p>';
        }
        exit;
    }
}

// ── Operacje folderów ─────────────────────────────────────────────────────────

/**
 * Bezpieczna nazwa (ASCII) — dawniej dla SharePointa; nowe foldery w chmurze nazywa WsCloud::name() z polskimi znakami.
 */
function ws_sanitize_folder_name(string $name): string {
    // Zamień polskie znaki, usuń znaki niedozwolone w SP
    $map = ['ą'=>'a','ć'=>'c','ę'=>'e','ł'=>'l','ń'=>'n','ó'=>'o','ś'=>'s','ź'=>'z','ż'=>'z',
            'Ą'=>'A','Ć'=>'C','Ę'=>'E','Ł'=>'L','Ń'=>'N','Ó'=>'O','Ś'=>'S','Ź'=>'Z','Ż'=>'Z'];
    $name = strtr($name, $map);
    // SP nie pozwala na: " * : < > ? / \ | #
    $name = preg_replace('/["*:<>?\/\\\\|#]+/', '-', $name);
    $name = trim($name, '. ');
    return $name ?: 'Folder';
}

/**
 * Tworzy folder wspólny w obszarze: w chmurze „{root}/{obszar}/{nazwa}”, w bazie wiersz ws_folders (provider 'nextcloud').
 * Przy okazji uzgadnia udostępnienia folderu obszaru dla członków.
 *
 * @return array  ['ok'=>bool, 'folder'=>row|null, 'error'=>string]
 */
function ws_create_folder(int $workspace_id, string $name, string $description = '', ?int $user_id = null): array {
    if (!ws_available()) {
        return ['ok' => false, 'folder' => null, 'error' => ws_unavailable_reason()];
    }
    $workspace = db_one("SELECT id, name, slug FROM task_workspaces WHERE id = ?", [$workspace_id]);
    if (!$workspace) {
        return ['ok' => false, 'folder' => null, 'error' => 'Nie znaleziono obszaru roboczego.'];
    }
    $user_id = $user_id ?? (current_user()['id'] ?? null);

    try {
        $nc = WsCloud::ensureFolder($workspace_id, WsCloud::name($name));   // ukośnik w nazwie nie tworzy podfolderu
        $id = db_insert('ws_folders', [
            'workspace_id'     => $workspace_id,
            'name'             => trim($name),
            'description'      => trim($description),
            'provider'         => 'nextcloud',
            'remote_folder_id' => (string)$nc['fileid'],
            'remote_path'      => $nc['path'],
            'drive_id'         => WsCloud::api()->apiUid(),
            'created_by'       => $user_id,
        ]);
        WsCloud::syncQuiet($workspace_id);
        $folder = db_one("SELECT * FROM ws_folders WHERE id = ?", [$id]);
        return ['ok' => true, 'folder' => $folder, 'error' => ''];
    } catch (\Throwable $e) {
        return ['ok' => false, 'folder' => null, 'error' => $e->getMessage()];
    }
}

function ws_get_folder(int $folder_id): ?array {
    return db_one("SELECT * FROM ws_folders WHERE id = ?", [$folder_id]);
}

function ws_list_folders(int $workspace_id): array {
    return db_all("SELECT * FROM ws_folders WHERE workspace_id = ? ORDER BY name", [$workspace_id]);
}

function ws_delete_folder(int $folder_id): array {
    $folder = ws_get_folder($folder_id);
    if (!$folder) return ['ok' => false, 'error' => 'Nie znaleziono folderu.'];

    // Soft-delete plików (folder i pliki zostają w chmurze — dane historyczne)
    db()->prepare("UPDATE ws_files SET deleted_at = datetime('now') WHERE folder_id = ? AND deleted_at IS NULL")
        ->execute([$folder_id]);
    db()->prepare("DELETE FROM ws_folders WHERE id = ?")->execute([$folder_id]);

    return ['ok' => true, 'error' => ''];
}

// ── Operacje plików ───────────────────────────────────────────────────────────

/**
 * Wgrywa plik do folderu obszaru (chmura + metadane w DB). Nazwa w chmurze = oryginalna, przy kolizji „nazwa (2).ext”.
 *
 * @param  int   $folder_id   ID koszulki (ws_folders.id)
 * @param  array $file_upload Jeden wpis z $_FILES['file'] lub ['name','tmp_name','type','size','error']
 * @param  int|null $user_id
 * @return array ['ok'=>bool, 'file'=>row|null, 'error'=>string]
 */
function ws_upload_file(int $folder_id, array $file_upload, ?int $user_id = null): array {
    $folder = ws_get_folder($folder_id);
    if (!$folder) return ['ok' => false, 'file' => null, 'error' => 'Nie znaleziono folderu.'];
    if (!ws_available()) return ['ok' => false, 'file' => null, 'error' => ws_unavailable_reason()];

    $user_id = $user_id ?? (current_user()['id'] ?? null);

    // Walidacja pliku
    $upload_err   = (int)($file_upload['error'] ?? UPLOAD_ERR_NO_FILE);
    $tmp_path     = $file_upload['tmp_name'] ?? '';
    $orig_name    = basename($file_upload['name'] ?? '');
    $file_size    = (int)($file_upload['size'] ?? 0);
    $mime         = $file_upload['type'] ?? 'application/octet-stream';

    if ($upload_err !== UPLOAD_ERR_OK || !$tmp_path || !is_uploaded_file($tmp_path)) {
        return ['ok' => false, 'file' => null, 'error' => 'Błąd przesyłania pliku (kod ' . $upload_err . ').'];
    }
    if ($file_size > 500 * 1024 * 1024) {
        return ['ok' => false, 'file' => null, 'error' => 'Plik przekracza limit 500 MB.'];
    }
    $allowed_ext = ['pdf','docx','doc','xlsx','xls','pptx','ppt','odt','ods','odp',
                    'txt','csv','jpg','jpeg','png','gif','webp','zip','7z','tar','gz',
                    'msg','eml','mp4','mov','avi','mkv'];
    $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed_ext, true)) {
        return ['ok' => false, 'file' => null, 'error' => "Typ pliku .{$ext} nie jest dozwolony."];
    }

    try {
        $folder  = ws_cloud_folder($folder);
        $name    = WsCloud::freeName((string)$folder['remote_path'], $orig_name);
        $path    = $folder['remote_path'] . '/' . $name;
        WsCloud::api()->ownPut($path, $tmp_path);
        $st = WsCloud::api()->ownStat($path);
        if (!$st || empty($st['fileid'])) {
            return ['ok' => false, 'file' => null, 'error' => 'Chmura nie potwierdziła zapisu pliku.'];
        }

        $id = db_insert('ws_files', [
            'folder_id'      => $folder_id,
            'workspace_id'   => $folder['workspace_id'],
            'name'           => $name,
            'original_name'  => $orig_name,
            'mime_type'      => $mime,
            'file_size'      => (int)($st['size'] ?: $file_size),
            'provider'       => 'nextcloud',
            'remote_item_id' => (string)$st['fileid'],
            'remote_path'    => $path,
            'drive_id'       => WsCloud::api()->apiUid(),
            'web_url'        => WsCloud::webUrl((int)$st['fileid']),
            'uploaded_by'    => $user_id,
        ]);

        $file = db_one("SELECT * FROM ws_files WHERE id = ?", [$id]);
        return ['ok' => true, 'file' => $file, 'error' => ''];

    } catch (\Throwable $e) {
        return ['ok' => false, 'file' => null, 'error' => $e->getMessage()];
    }
}

function ws_get_file(int $file_id): ?array {
    return db_one("SELECT * FROM ws_files WHERE id = ? AND deleted_at IS NULL", [$file_id]);
}

function ws_list_files(int $folder_id): array {
    return db_all(
        "SELECT f.*, u.name AS uploader_name
         FROM ws_files f
         LEFT JOIN users u ON u.id = f.uploaded_by
         WHERE f.folder_id = ? AND f.deleted_at IS NULL
         ORDER BY f.created_at DESC",
        [$folder_id]
    );
}

/** Usuwa plik z obszaru (soft delete w bazie); $hard_delete = true przenosi go też do kosza chmury. */
function ws_delete_file(int $file_id, bool $hard_delete = false): array {
    $file = ws_get_file($file_id);
    if (!$file) return ['ok' => false, 'error' => 'Nie znaleziono pliku.'];

    // Usuń powiązania z zadaniami
    db()->prepare("DELETE FROM ws_task_files WHERE file_id = ?")->execute([$file_id]);

    // Soft delete w DB
    db()->prepare("UPDATE ws_files SET deleted_at = datetime('now') WHERE id = ?")->execute([$file_id]);

    if ($hard_delete && ($file['provider'] ?? '') === 'nextcloud' && $file['remote_path'] !== '' && ws_available()) {
        try {
            if (($file['drive_id'] ?? '') === WsCloud::api()->apiUid()) WsCloud::api()->ownDelete((string)$file['remote_path']);
        } catch (\Throwable $e) {
            // non-fatal — lokalny soft-delete wystarczy (plik zostaje w chmurze)
        }
    }

    return ['ok' => true, 'error' => ''];
}

function ws_link_file_to_task(int $file_id, int $task_id, ?int $user_id = null): array {
    $file = ws_get_file($file_id);
    if (!$file) return ['ok' => false, 'error' => 'Nie znaleziono pliku.'];

    $task = db_one("SELECT id, workspace_id FROM tasks WHERE id = ? AND deleted_at IS NULL", [$task_id]);
    if (!$task) return ['ok' => false, 'error' => 'Nie znaleziono zadania.'];

    if ((int)$task['workspace_id'] !== (int)$file['workspace_id']) {
        return ['ok' => false, 'error' => 'Plik i zadanie należą do różnych obszarów roboczych.'];
    }

    $user_id = $user_id ?? (current_user()['id'] ?? null);

    try {
        db()->prepare(
            "INSERT OR IGNORE INTO ws_task_files (task_id, file_id, linked_by) VALUES (?, ?, ?)"
        )->execute([$task_id, $file_id, $user_id]);
        return ['ok' => true, 'error' => ''];
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function ws_unlink_file_from_task(int $file_id, int $task_id): array {
    db()->prepare("DELETE FROM ws_task_files WHERE file_id = ? AND task_id = ?")->execute([$file_id, $task_id]);
    return ['ok' => true, 'error' => ''];
}

/**
 * Zwraca pliki powiązane z zadaniem (z metadanymi).
 */
function ws_files_for_task(int $task_id): array {
    return db_all(
        "SELECT f.*, tf.linked_at, u.name AS uploader_name, fld.name AS folder_name, fld.task_id AS folder_task_id
         FROM ws_task_files tf
         JOIN ws_files f ON f.id = tf.file_id
         LEFT JOIN ws_folders fld ON fld.id = f.folder_id
         LEFT JOIN users u ON u.id = f.uploaded_by
         WHERE tf.task_id = ? AND f.deleted_at IS NULL
         ORDER BY tf.linked_at DESC",
        [$task_id]
    );
}

/**
 * Folder zadania (ws_folders.task_id — tworzony przez ws_cloud_create_task_folder) albo null.
 * Pliki wgrane do tego folderu należą do zadania bez osobnego przypinania (ws_task_files).
 */
function ws_task_folder(int $task_id): ?array {
    return db_one("SELECT * FROM ws_folders WHERE task_id = ? ORDER BY id LIMIT 1", [$task_id]) ?: null;
}

/**
 * Zwraca zadania powiązane z plikiem.
 */
function ws_tasks_for_file(int $file_id): array {
    return db_all(
        "SELECT t.id, t.title, t.workspace_id, tl.name AS list_name, tf.linked_at
         FROM ws_task_files tf
         JOIN tasks t ON t.id = tf.task_id
         LEFT JOIN task_lists tl ON tl.id = t.list_id
         WHERE tf.file_id = ? AND t.deleted_at IS NULL
         ORDER BY tf.linked_at DESC",
        [$file_id]
    );
}

// ── Proxy / bezpieczne pobieranie ─────────────────────────────────────────────

/**
 * Weryfikuje uprawnienia i przekazuje plik z chmury do przeglądarki (przez plik tymczasowy).
 * Osoby z kontem w chmurze mogą też otworzyć plik wprost w Nextcloudzie (web_url), jeśli folder obszaru jest im udostępniony.
 */
function ws_proxy_download(int $file_id, ?int $user_id = null, bool $inline = false): void {
    $file = ws_get_file($file_id);
    if (!$file) {
        http_response_code(404);
        echo 'Plik nie został znaleziony.';
        exit;
    }

    // Weryfikacja dostępu przez workspace
    $role = ws_user_role((int)$file['workspace_id'], $user_id);
    if ($role === null) {
        http_response_code(403);
        echo 'Brak uprawnień do tego pliku.';
        exit;
    }

    if (($file['provider'] ?? '') !== 'nextcloud') {
        http_response_code(410);
        echo 'Ten plik został w SharePoincie i nie przeniesiono go jeszcze do chmury. Administrator przenosi go poleceniem php cli/wsSharepointToCloud.php.';
        exit;
    }
    if (!ws_available()) {
        http_response_code(503);
        echo ws_unavailable_reason();
        exit;
    }

    $tmp = tempnam(sys_get_temp_dir(), 'wsdl');
    try {
        WsCloud::api()->ownDownload((string)$file['remote_path'], $tmp);
        $filename = $file['original_name'] ?: $file['name'] ?: 'plik';
        $mime     = $file['mime_type'] ?: 'application/octet-stream';
        $disp     = $inline ? 'inline' : 'attachment';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($tmp));
        header('Content-Disposition: ' . $disp . "; filename*=UTF-8''" . rawurlencode($filename));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($tmp);
        @unlink($tmp);
        exit;
    } catch (\Throwable $e) {
        @unlink($tmp);
        http_response_code(502);
        echo 'Błąd pobierania z chmury: ' . htmlspecialchars($e->getMessage());
        exit;
    }
}

// ── Folder obszaru i foldery zadań w chmurze ──────────────────────────────────

/**
 * Zakłada folder obszaru w chmurze „{root}/{obszar}” i udostępnia go członkom. Idempotentne.
 * Nie rzuca wyjątków — błędy chmury są logowane, obszar istnieje niezależnie od chmury.
 */
function ws_cloud_init_workspace(int $ws_id): void {
    if (!ws_available()) return;
    try {
        WsCloud::workspaceRoot($ws_id);
        WsCloud::syncShares($ws_id);
    } catch (\Throwable $e) {
        error_log('[ws_cloud_init_workspace] ws=' . $ws_id . ' ' . $e->getMessage());
    }
}

/**
 * Folder zadania w chmurze: „{root}/{obszar}/Zadania/{tytuł} (ZAD-{id})”. Idempotentne — gdy wiersz już jest
 * (task_id w ws_folders), zwraca go (stary wiersz z SharePointa przenosi do chmury). Null przy błędzie.
 */
function ws_cloud_create_task_folder(int $task_id, ?int $user_id = null): ?array {
    if (!ws_available()) return null;

    $existing = db_one("SELECT * FROM ws_folders WHERE task_id = ?", [$task_id]);
    try {
        if ($existing) return ws_cloud_folder($existing);

        $task = db_one("SELECT id, title, workspace_id FROM tasks WHERE id = ? AND deleted_at IS NULL", [$task_id]);
        if (!$task || !(int)$task['workspace_id']) return null;
        $ws_id = (int)$task['workspace_id'];
        $name  = mb_substr(WsCloud::name((string)$task['title'], 'Zadanie'), 0, 90) . ' (ZAD-' . $task_id . ')';
        $nc    = WsCloud::ensureFolder($ws_id, 'Zadania/' . $name);
        $fid = db_insert('ws_folders', [
            'workspace_id'     => $ws_id,
            'task_id'          => $task_id,
            'name'             => $task['title'],
            'description'      => '',
            'provider'         => 'nextcloud',
            'remote_folder_id' => (string)$nc['fileid'],
            'remote_path'      => $nc['path'],
            'drive_id'         => WsCloud::api()->apiUid(),
            'created_by'       => $user_id ?? (current_user()['id'] ?? null),
        ]);
        $taskUrl = rtrim(APP_URL, '/') . '/tasks/index.php?ws=' . $ws_id . '&task=' . $task_id;
        WsCloud::readme($nc['path'], "# " . trim((string)$task['title']) . "\n\nPliki zadania ZAD-" . $task_id . " z modułu Zadania w SZO.\n\n"
            . "- [Otwórz zadanie w SZO](" . $taskUrl . ")\n- [Tablica obszaru](" . rtrim(APP_URL, '/') . '/tasks/index.php?ws=' . $ws_id . ")\n\n"
            . "Pliki dodane tutaj nie pojawią się same na liście plików zadania w SZO. Żeby je tam mieć, dodaj je w oknie zadania.\n");
        WsCloud::syncQuiet($ws_id);
        return db_one("SELECT * FROM ws_folders WHERE id = ?", [$fid]);
    } catch (\Throwable $e) {
        error_log('[ws_cloud_create_task_folder] task=' . $task_id . ' ' . $e->getMessage());
        return null;
    }
}

/**
 * Zakłada foldery w chmurze dla wszystkich zadań obszaru, które jeszcze ich nie mają.
 * Zwraca liczbę nowo utworzonych folderów.
 */
function ws_init_task_folders(int $ws_id, ?int $user_id = null): int {
    if (!ws_available()) return 0;
    $tasks = db_all(
        "SELECT t.id FROM tasks t WHERE t.workspace_id = ? AND t.deleted_at IS NULL
           AND NOT EXISTS (SELECT 1 FROM ws_folders f WHERE f.task_id = t.id) ORDER BY t.created_at",
        [$ws_id]
    );
    $created = 0;
    foreach ($tasks as $t) {
        if (ws_cloud_create_task_folder((int)$t['id'], $user_id)) $created++;
    }
    return $created;
}

// ── Listowanie workspaces per użytkownik ──────────────────────────────────────

/**
 * Zwraca workspace'y, do których bieżący użytkownik ma dostęp (z rolą),
 * razem z licznikiem folderów i plików.
 */
function ws_list_user_workspaces(?int $user_id = null): array {
    $user_id = $user_id ?? (current_user()['id'] ?? 0);
    if (!$user_id) return [];

    $uid = (int)$user_id;

    // Admin systemowy widzi wszystko
    if (is_admin()) {
        return db_all(
            "SELECT tw.id, tw.name, tw.color, tw.icon, tw.slug, 'admin' AS ws_role,
                    (SELECT COUNT(*) FROM ws_folders wf WHERE wf.workspace_id = tw.id) AS folder_count,
                    (SELECT COUNT(*) FROM ws_files f
                       JOIN ws_folders wf2 ON wf2.id = f.folder_id
                      WHERE wf2.workspace_id = tw.id AND f.deleted_at IS NULL) AS file_count
             FROM task_workspaces tw
             WHERE tw.is_active = 1
             ORDER BY tw.name"
        );
    }

    return db_all(
        "SELECT tw.id, tw.name, tw.color, tw.icon, tw.slug, twm.role AS ws_role,
                (SELECT COUNT(*) FROM ws_folders wf WHERE wf.workspace_id = tw.id) AS folder_count,
                (SELECT COUNT(*) FROM ws_files f
                   JOIN ws_folders wf2 ON wf2.id = f.folder_id
                  WHERE wf2.workspace_id = tw.id AND f.deleted_at IS NULL) AS file_count
         FROM task_workspace_members twm
         JOIN task_workspaces tw ON tw.id = twm.workspace_id
         WHERE twm.user_id = ? AND tw.is_active = 1
         ORDER BY tw.name",
        [$uid]
    );
}

/**
 * Formatuje rozmiar pliku czytelnie dla użytkownika.
 */
function ws_format_size(int $bytes): string {
    if ($bytes < 1024)           return $bytes . ' B';
    if ($bytes < 1024 * 1024)    return round($bytes / 1024, 1) . ' KB';
    if ($bytes < 1024 ** 3)      return round($bytes / 1024 / 1024, 1) . ' MB';
    return round($bytes / 1024 ** 3, 2) . ' GB';
}
