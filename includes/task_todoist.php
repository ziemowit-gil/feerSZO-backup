<?php
/**
 * includes/task_todoist.php — Zadania SZO ↔ Todoist, osobno dla każdego użytkownika (2026-12-04).
 *
 * Każdy wkleja własny token API Todoist (Todoist → Ustawienia → Integracje → Dla programistów) w tasks/todoist_settings.php.
 * Token jest zaszyfrowany (AES-256-GCM, klucz z APP_KEY). Zadania, do których użytkownik jest przypisany (task_assignments),
 * trafiają do wybranego projektu Todoist (domyślnie Skrzynka). Synchronizacja w obie strony:
 *   SZO → Todoist: nowe zadania, zmiana tytułu, opisu, terminu i priorytetu, zakończenie i wznowienie;
 *   Todoist → SZO: zamknięcie zadania kończy je w SZO (jak „Oznacz jako ukończone”), ponowne otwarcie wznawia je w SZO.
 * Zadanie usunięte w Todoist nie wraca (link dostaje state='deleted'). Cron: cron/tasks_todoist_sync.php.
 * Wzór: includes/task_nozbe.php (Nozbe jest jednostronne i zostaje bez zmian).
 */

const TODOIST_API = 'https://api.todoist.com/api/v1';

function task_todoist_migrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS task_todoist_tokens (
        user_id      INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
        api_token    TEXT    NOT NULL,
        project_id   TEXT    NOT NULL DEFAULT '',
        project_name TEXT    NOT NULL DEFAULT '',
        is_active    INTEGER NOT NULL DEFAULT 1,
        last_sync_at TEXT,
        last_error   TEXT,
        created_at   TEXT    NOT NULL DEFAULT (datetime('now','localtime')),
        updated_at   TEXT    NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS task_todoist_links (
        task_id         INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE,
        user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        todoist_task_id TEXT    NOT NULL,
        sig             TEXT    NOT NULL DEFAULT '',
        remote_done     INTEGER NOT NULL DEFAULT 0,
        state           TEXT    NOT NULL DEFAULT 'active',
        pushed_at       TEXT    NOT NULL DEFAULT (datetime('now','localtime')),
        updated_at      TEXT    NOT NULL DEFAULT (datetime('now','localtime')),
        PRIMARY KEY (task_id, user_id)
    )");
}

// ── Szyfrowanie tokenu ─────────────────────────────────────────────────────

function _task_todoist_key(): string {
    return hash('sha256', 'todoist|' . (defined('APP_KEY') ? APP_KEY : ''), true);
}

function task_todoist_encrypt(string $plain): string {
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', _task_todoist_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'g1:' . base64_encode($iv . $tag . $ct);
}

function task_todoist_decrypt(string $enc): ?string {
    if (!str_starts_with($enc, 'g1:')) return null;
    $raw = base64_decode(substr($enc, 3), true);
    if ($raw === false || strlen($raw) < 29) return null;
    $out = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', _task_todoist_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $out === false ? null : $out;
}

// ── Klient API v1 ──────────────────────────────────────────────────────────

final class TodoistApi
{
    public function __construct(private string $token) {}

    /** @return array|null odpowiedź JSON (null przy 204); wyjątek z kodem HTTP przy błędzie */
    public function call(string $method, string $path, ?array $body = null, array $query = []): ?array
    {
        $url = (getenv('SZO_TODOIST_API') ?: TODOIST_API) . $path   // zmienna tylko do testów (atrapa API)
               . ($query ? '?' . http_build_query($query) : '');
        $ch = curl_init($url);
        $h = ['Authorization: Bearer ' . $this->token, 'Accept: application/json'];
        if ($body !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE)); }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true,
                                CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new \RuntimeException('Todoist nie odpowiada: ' . $err, 0);
        if ($code === 401 || $code === 403) throw new \RuntimeException('Todoist odrzucił token. Wklej nowy token API.', $code);
        if ($code === 404) throw new \RuntimeException('Nie znaleziono w Todoist.', 404);
        if ($code === 429) throw new \RuntimeException('Todoist ogranicza liczbę zapytań. Spróbujemy przy następnej synchronizacji.', 429);
        if ($code >= 400) throw new \RuntimeException('Todoist zwrócił błąd ' . $code . ': ' . mb_substr((string)$res, 0, 200), $code);
        if ($code === 204 || trim((string)$res) === '') return null;
        $j = json_decode((string)$res, true);
        return is_array($j) ? $j : null;
    }

    /** Wszystkie strony listy (API v1: {results, next_cursor}). */
    public function all(string $path, array $query = []): array
    {
        $out = []; $cursor = null; $guard = 0;
        do {
            $r = $this->call('GET', $path, null, $query + ['limit' => 200] + ($cursor ? ['cursor' => $cursor] : []));
            foreach ((array)($r['results'] ?? []) as $x) $out[] = $x;
            $cursor = $r['next_cursor'] ?? null;
        } while ($cursor && ++$guard < 50);
        return $out;
    }

    public function projects(): array { return $this->all('/projects'); }
}

// ── Konfiguracja użytkownika ───────────────────────────────────────────────

function task_todoist_get(int $user_id): ?array {
    task_todoist_migrate();
    return db_one("SELECT * FROM task_todoist_tokens WHERE user_id=?", [$user_id]) ?: null;
}

function task_todoist_configured(int $user_id): bool {
    $r = task_todoist_get($user_id);
    return $r && (int)$r['is_active'] === 1 && $r['api_token'] !== '';
}

function task_todoist_api(int $user_id): ?TodoistApi {
    $r = task_todoist_get($user_id);
    $tok = $r ? task_todoist_decrypt((string)$r['api_token']) : null;
    return $tok ? new TodoistApi($tok) : null;
}

/** Zapisuje token po sprawdzeniu go w Todoist; projekt domyślny = Skrzynka. @return string|null błąd */
function task_todoist_connect(int $user_id, string $token): ?string {
    task_todoist_migrate();
    $token = trim($token);
    if (!preg_match('/^[A-Za-z0-9]{20,80}$/', $token)) return 'To nie wygląda na token API Todoist (ciąg liter i cyfr).';
    try { $projects = (new TodoistApi($token))->projects(); } catch (\Throwable $e) { return $e->getMessage(); }
    $inbox = null;
    foreach ($projects as $p) if (!empty($p['inbox_project'])) { $inbox = $p; break; }
    $inbox ??= $projects[0] ?? ['id' => '', 'name' => ''];
    db()->prepare("INSERT INTO task_todoist_tokens (user_id, api_token, project_id, project_name, is_active, created_at, updated_at)
                   VALUES (?, ?, ?, ?, 1, datetime('now','localtime'), datetime('now','localtime'))
                   ON CONFLICT(user_id) DO UPDATE SET api_token=excluded.api_token, project_id=excluded.project_id,
                     project_name=excluded.project_name, is_active=1, last_error=NULL, updated_at=datetime('now','localtime')")
        ->execute([$user_id, task_todoist_encrypt($token), (string)$inbox['id'], (string)$inbox['name']]);
    return null;
}

function task_todoist_set_project(int $user_id, string $project_id, string $name): void {
    db()->prepare("UPDATE task_todoist_tokens SET project_id=?, project_name=?, updated_at=datetime('now','localtime') WHERE user_id=?")
        ->execute([$project_id, $name, $user_id]);
}

function task_todoist_disconnect(int $user_id): void {
    task_todoist_migrate();
    db()->prepare("DELETE FROM task_todoist_tokens WHERE user_id=?")->execute([$user_id]);
    db()->prepare("DELETE FROM task_todoist_links WHERE user_id=?")->execute([$user_id]);
    try { db()->prepare("DELETE FROM crm_todoist_links WHERE user_id=?")->execute([$user_id]); } catch (\Throwable $e) {}   // CRM (includes/crm_todoist.php)
}

function task_todoist_active_user_ids(): array {
    task_todoist_migrate();
    return array_map('intval', array_column(db_all("SELECT user_id FROM task_todoist_tokens WHERE is_active=1 AND api_token<>''"), 'user_id'));
}

// ── Mapowanie zadania ──────────────────────────────────────────────────────

/** Pola zadania Todoist z zadania SZO. Priorytet SZO: niski i normalny → bez flagi, wysoki → p2, pilny → p1. */
function task_todoist_payload(array $t): array {
    $url = rtrim(APP_URL, '/') . '/tasks/detail.php?id=' . (int)$t['id'];
    $desc = trim((string)($t['description'] ?? ''));
    $body = [
        'content'     => mb_substr((string)$t['title'], 0, 500),
        'description' => mb_substr(($desc !== '' ? $desc . "\n\n" : '') . 'Zadanie w SZO: ' . $url, 0, 16000),
        'priority'    => [1 => 1, 2 => 1, 3 => 3, 4 => 4][(int)($t['priority'] ?? 2)] ?? 1,   // normalny = bez flagi
    ];
    $time = task_normalize_due_time($t['due_time'] ?? '');
    if (!empty($t['due_date'])) {
        if ($time) $body['due_datetime'] = substr((string)$t['due_date'], 0, 10) . 'T' . $time . ':00';
        else $body['due_date'] = substr((string)$t['due_date'], 0, 10);
    } else {
        $body['due_string'] = 'no date';
    }
    return $body;
}

/** Zakończ albo wznów zadanie w SZO tak jak tasks/api/task.php (complete / reopen). */
function task_todoist_set_done_local(array $task, bool $done, int $uid): void {
    $id = (int)$task['id'];
    $now = date('Y-m-d H:i:s');
    if ($done) {
        $list = db_one("SELECT id FROM task_lists WHERE workspace_id=? AND is_done_state=1 ORDER BY position LIMIT 1", [$task['workspace_id']]);
        if ($list && (int)$task['list_id'] !== (int)$list['id']) { task_move($id, (int)$list['id'], 9999, $uid); }
        else {
            db()->prepare("UPDATE tasks SET completed_at=?, updated_at=? WHERE id=?")->execute([$now, $now, $id]);
            task_log($id, $uid, 'completed', null, null, ['via' => 'todoist']);
            task_rules_fire('completed', $id, $uid);
        }
        return;
    }
    task_review_schema_heal();
    $list = db_one("SELECT id, name FROM task_lists WHERE workspace_id=? AND is_done_state=0 ORDER BY position LIMIT 1", [$task['workspace_id']]);
    $clr = ", confirmed_at=NULL, confirmed_by=NULL, rejected_at=NULL, rejected_by=NULL, rejection_reason=NULL";
    if ($list) {
        db()->prepare("UPDATE tasks SET list_id=?, completed_at=NULL{$clr}, updated_at=? WHERE id=?")->execute([$list['id'], $now, $id]);
        task_log($id, $uid, 'reopened', null, $list['name'], ['via' => 'todoist']);
    } else {
        db()->prepare("UPDATE tasks SET completed_at=NULL{$clr}, updated_at=? WHERE id=?")->execute([$now, $id]);
        task_log($id, $uid, 'reopened', null, null, ['via' => 'todoist']);
    }
}

// ── Synchronizacja ─────────────────────────────────────────────────────────

/** @return array{ok:bool, pushed:int, updated:int, closed:int, pulled:int, error:string} */
function task_todoist_sync_user(int $user_id): array {
    task_todoist_migrate();
    $st = ['ok' => false, 'pushed' => 0, 'updated' => 0, 'closed' => 0, 'pulled' => 0, 'error' => ''];
    $cfg = task_todoist_get($user_id);
    $api = $cfg && (int)$cfg['is_active'] === 1 ? task_todoist_api($user_id) : null;
    if (!$api) { $st['error'] = 'Nie połączono z Todoist.'; return $st; }
    $proj = (string)$cfg['project_id'];
    $setLink = fn(int $tid, array $f) => db()->prepare("UPDATE task_todoist_links SET " . implode(', ', array_map(fn($k) => "$k=?", array_keys($f)))
        . ", updated_at=datetime('now','localtime') WHERE task_id=? AND user_id=?")->execute([...array_values($f), $tid, $user_id]);

    try {
        // aktywne (niezamknięte) zadania w projekcie Todoist
        $remote = [];
        foreach ($api->all('/tasks', $proj !== '' ? ['project_id' => $proj] : []) as $r) $remote[(string)$r['id']] = $r;

        $tasks = db_all("SELECT t.* FROM tasks t JOIN task_assignments ta ON ta.task_id=t.id AND ta.user_id=?
                         WHERE t.deleted_at IS NULL AND t.archived_at IS NULL", [$user_id]);
        foreach ($tasks as $t) {
            $tid = (int)$t['id'];
            $link = db_one("SELECT * FROM task_todoist_links WHERE task_id=? AND user_id=?", [$tid, $user_id]);
            $localDone = !empty($t['completed_at']);
            $body = task_todoist_payload($t);
            $sig = sha1(json_encode($body));

            if (!$link) {
                if ($localDone) continue;
                $r = $api->call('POST', '/tasks', $body + ($proj !== '' ? ['project_id' => $proj] : []));
                $rid = (string)($r['id'] ?? '');
                if ($rid === '') continue;
                db()->prepare("INSERT INTO task_todoist_links (task_id, user_id, todoist_task_id, sig) VALUES (?, ?, ?, ?)")->execute([$tid, $user_id, $rid, $sig]);
                $st['pushed']++;
                continue;
            }
            if ($link['state'] !== 'active') continue;
            $rid = (string)$link['todoist_task_id'];
            $remoteOpen = isset($remote[$rid]);

            if (!$remoteOpen) {
                // zamknięte, usunięte albo przeniesione do innego projektu — sprawdź pojedynczo
                try { $r = $api->call('GET', '/tasks/' . rawurlencode($rid)); }
                catch (\RuntimeException $e) { if ($e->getCode() === 404) { $setLink($tid, ['state' => 'deleted']); continue; } throw $e; }
                if (!empty($r['is_deleted'])) { $setLink($tid, ['state' => 'deleted']); continue; }
                $remoteOpen = empty($r['checked']);
            }

            if ($remoteOpen && !$localDone) {
                if ($link['sig'] !== $sig) { $api->call('POST', '/tasks/' . rawurlencode($rid), $body); $setLink($tid, ['sig' => $sig]); $st['updated']++; }
                if ((int)$link['remote_done']) $setLink($tid, ['remote_done' => 0]);
            } elseif (!$remoteOpen && $localDone) {
                if (!(int)$link['remote_done']) $setLink($tid, ['remote_done' => 1]);
            } elseif (!$remoteOpen && !$localDone) {
                if ((int)$link['remote_done']) { $api->call('POST', '/tasks/' . rawurlencode($rid) . '/reopen'); $setLink($tid, ['remote_done' => 0]); $st['updated']++; }  // wznowione w SZO
                else { task_todoist_set_done_local($t, true, $user_id); $setLink($tid, ['remote_done' => 1]); $st['pulled']++; }                        // zamknięte w Todoist
            } else { // otwarte w Todoist, zakończone w SZO
                if ((int)$link['remote_done']) { task_todoist_set_done_local($t, false, $user_id); $setLink($tid, ['remote_done' => 0]); $st['pulled']++; } // wznowione w Todoist
                else { $api->call('POST', '/tasks/' . rawurlencode($rid) . '/close'); $setLink($tid, ['remote_done' => 1]); $st['closed']++; }
            }
        }
        db()->prepare("UPDATE task_todoist_tokens SET last_sync_at=datetime('now','localtime'), last_error=NULL WHERE user_id=?")->execute([$user_id]);
        $st['ok'] = true;
    } catch (\Throwable $e) {
        $st['error'] = mb_substr($e->getMessage(), 0, 300);
        try { db()->prepare("UPDATE task_todoist_tokens SET last_sync_at=datetime('now','localtime'), last_error=? WHERE user_id=?")->execute([$st['error'], $user_id]); } catch (\Throwable $e2) {}
    }
    return $st;
}
