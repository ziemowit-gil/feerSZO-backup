<?php
/**
 * includes/crm_todoist.php — zadania CRM i terminy spraw w osobistym Todoist (2026-12-04).
 *
 * Korzysta z tego samego połączenia co Zadania SZO (includes/task_todoist.php: token użytkownika zaszyfrowany APP_KEY,
 * wybrany projekt). Użytkownik włącza to sam w CRM → Ustawienia → Todoist (crm/settings/todoist.php):
 *   - zadania CRM, których jest wykonawcą (crm_tasks.owner_id), w obie strony: odhaczenie w Todoist odhacza zadanie w CRM,
 *     ponowne otwarcie w Todoist otwiera je w CRM; zmiana tytułu, terminu i pilności w CRM idzie do Todoist;
 *   - terminy otwartych spraw, których jest opiekunem (crm_cases.owner_id + due_date), tylko SZO → Todoist:
 *     zamknięcie sprawy zamyka zadanie w Todoist; odhaczenie w Todoist sprawy NIE zamyka (zamknięcie sprawy ma swój powód).
 * Zadanie usunięte w CRM, przekazane komuś innemu albo sprawa bez terminu znika z Todoist tego użytkownika.
 * Zadanie usunięte w Todoist nie wraca (state='deleted'). Cron: cron/tasks_todoist_sync.php (co 15 min).
 */

require_once __DIR__ . '/task_todoist.php';

function crm_todoist_migrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    task_todoist_migrate();
    foreach (["ALTER TABLE task_todoist_tokens ADD COLUMN crm_tasks INTEGER NOT NULL DEFAULT 0",
              "ALTER TABLE task_todoist_tokens ADD COLUMN crm_cases INTEGER NOT NULL DEFAULT 0"] as $sql) {
        try { db()->exec($sql); } catch (\Throwable $e) {}
    }
    db()->exec("CREATE TABLE IF NOT EXISTS crm_todoist_links (
        kind            TEXT    NOT NULL,              -- 'task' (crm_tasks) | 'case' (termin sprawy)
        item_id         INTEGER NOT NULL,
        user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        todoist_task_id TEXT    NOT NULL,
        sig             TEXT    NOT NULL DEFAULT '',
        remote_done     INTEGER NOT NULL DEFAULT 0,
        state           TEXT    NOT NULL DEFAULT 'active',
        pushed_at       TEXT    NOT NULL DEFAULT (datetime('now','localtime')),
        updated_at      TEXT    NOT NULL DEFAULT (datetime('now','localtime')),
        PRIMARY KEY (kind, item_id, user_id)
    )");
}

/** @return array{tasks:bool, cases:bool} */
function crm_todoist_prefs(int $user_id): array {
    crm_todoist_migrate();
    $r = db_one("SELECT crm_tasks, crm_cases FROM task_todoist_tokens WHERE user_id=?", [$user_id]);
    return ['tasks' => (bool)($r['crm_tasks'] ?? 0), 'cases' => (bool)($r['crm_cases'] ?? 0)];
}

function crm_todoist_set_prefs(int $user_id, bool $tasks, bool $cases): void {
    crm_todoist_migrate();
    db()->prepare("UPDATE task_todoist_tokens SET crm_tasks=?, crm_cases=?, updated_at=datetime('now','localtime') WHERE user_id=?")
        ->execute([(int)$tasks, (int)$cases, $user_id]);
}

/** Pola zadania Todoist. Pilność CRM: niski i zwykły → bez flagi, pilne → p1. */
function crm_todoist_payload(string $kind, array $r): array {
    $base = rtrim(APP_URL, '/');
    $lines = [];
    if ($kind === 'task') {
        $content = (string)$r['title'];
        if (trim((string)($r['description'] ?? '')) !== '') $lines[] = trim((string)$r['description']);
        if (!empty($r['contact_name'])) $lines[] = 'Kontakt: ' . $r['contact_name'] . ' — ' . $base . '/crm/contact/view.php?id=' . (int)$r['contact_id'];
        if (!empty($r['case_id'])) $lines[] = 'Sprawa: ' . ($r['case_title'] ?? '') . ' — ' . $base . '/crm/cases/view.php?id=' . (int)$r['case_id'];
        $lines[] = 'Zadanie w CRM: ' . $base . '/crm/tasks.php?keep=1&contact_id=' . (int)$r['contact_id'];
        $priority = ($r['priority'] ?? '') === 'high' ? 4 : 1;
    } else {
        $content = 'Termin sprawy: ' . $r['title'];
        if (!empty($r['contact_name'])) $lines[] = 'Kontakt: ' . $r['contact_name'];
        $lines[] = 'Sprawa w CRM: ' . $base . '/crm/cases/view.php?id=' . (int)$r['id'];
        $priority = ($r['priority'] ?? '') === 'high' ? 4 : 1;
    }
    $body = [
        'content'     => mb_substr($content, 0, 500),
        'description' => mb_substr(implode("\n", $lines), 0, 16000),
        'priority'    => $priority,
    ];
    if (!empty($r['due_date'])) $body['due_date'] = substr((string)$r['due_date'], 0, 10);
    else $body['due_string'] = 'no date';
    return $body;
}

/** Elementy, które powinny być w Todoist użytkownika: [kind][item_id] => wiersz (z 'is_done'). */
function crm_todoist_wanted(int $user_id, array $prefs): array {
    $out = ['task' => [], 'case' => []];
    if ($prefs['tasks']) {
        try {
            foreach (db_all("SELECT t.*, ct.imie_nazwisko AS contact_name, cs.title AS case_title
                               FROM crm_tasks t
                          LEFT JOIN crm_contacts ct ON ct.id = t.contact_id
                          LEFT JOIN crm_cases    cs ON cs.id = t.case_id
                              WHERE t.owner_id=?", [$user_id]) as $r) {
                $r['is_done'] = ($r['status'] ?? 'open') === 'done';
                $out['task'][(int)$r['id']] = $r;
            }
        } catch (\Throwable $e) {}   // brak tabeli crm_tasks = brak zadań
    }
    if ($prefs['cases']) {
        try {
            foreach (db_all("SELECT cs.id, cs.title, cs.priority, cs.due_date, cs.closed_at, cs.contact_id, ct.imie_nazwisko AS contact_name
                               FROM crm_cases cs LEFT JOIN crm_contacts ct ON ct.id = cs.contact_id
                              WHERE cs.owner_id=? AND cs.due_date IS NOT NULL AND cs.due_date<>''", [$user_id]) as $r) {
                $r['is_done'] = !empty($r['closed_at']);
                $out['case'][(int)$r['id']] = $r;
            }
        } catch (\Throwable $e) {}   // starsza baza bez owner_id / due_date
    }
    return $out;
}

/** Odhaczenie / otwarcie zadania CRM z Todoist (jak crm_task_set_done, z wykonawcą jako autorem). */
function crm_todoist_task_set_done_local(int $task_id, bool $done, int $user_id): void {
    db()->prepare("UPDATE crm_tasks SET status=?, done_at=?, done_by=? WHERE id=?")
        ->execute([$done ? 'done' : 'open', $done ? date('Y-m-d H:i:s') : null, $done ? $user_id : null, $task_id]);
}

/** @return array{ok:bool, pushed:int, updated:int, closed:int, pulled:int, removed:int, error:string} */
function crm_todoist_sync_user(int $user_id): array {
    crm_todoist_migrate();
    $st = ['ok' => false, 'pushed' => 0, 'updated' => 0, 'closed' => 0, 'pulled' => 0, 'removed' => 0, 'error' => ''];
    $cfg = task_todoist_get($user_id);
    $api = $cfg && (int)$cfg['is_active'] === 1 ? task_todoist_api($user_id) : null;
    if (!$api) { $st['error'] = 'Nie połączono z Todoist.'; return $st; }
    $prefs = crm_todoist_prefs($user_id);
    $proj = (string)$cfg['project_id'];
    $setLink = fn(string $k, int $id, array $f) => db()->prepare("UPDATE crm_todoist_links SET "
        . implode(', ', array_map(fn($c) => "$c=?", array_keys($f)))
        . ", updated_at=datetime('now','localtime') WHERE kind=? AND item_id=? AND user_id=?")->execute([...array_values($f), $k, $id, $user_id]);

    try {
        $wanted = crm_todoist_wanted($user_id, $prefs);
        $links = db_all("SELECT * FROM crm_todoist_links WHERE user_id=? AND state='active'", [$user_id]);
        if (!$links && !$wanted['task'] && !$wanted['case']) { $st['ok'] = true; return $st; }

        $remote = [];
        foreach ($api->all('/tasks', $proj !== '' ? ['project_id' => $proj] : []) as $r) $remote[(string)$r['id']] = $r;
        $isOpen = function (string $rid) use ($api, &$remote): ?bool {   // null = usunięte w Todoist
            if (isset($remote[$rid])) return true;
            try { $r = $api->call('GET', '/tasks/' . rawurlencode($rid)); }
            catch (\RuntimeException $e) { if ($e->getCode() === 404) return null; throw $e; }
            return !empty($r['is_deleted']) ? null : empty($r['checked']);
        };

        // 1) Powiązania, których element już nie należy do użytkownika (usunięty, przekazany, wyłączony, bez terminu)
        $linked = [];
        foreach ($links as $l) {
            $k = (string)$l['kind']; $id = (int)$l['item_id'];
            if (isset($wanted[$k][$id])) { $linked[$k][$id] = $l; continue; }
            try { $api->call('DELETE', '/tasks/' . rawurlencode((string)$l['todoist_task_id'])); }
            catch (\RuntimeException $e) { if ($e->getCode() !== 404) throw $e; }
            db()->prepare("DELETE FROM crm_todoist_links WHERE kind=? AND item_id=? AND user_id=?")->execute([$k, $id, $user_id]);
            $st['removed']++;
        }
        $deleted = [];
        foreach (db_all("SELECT kind, item_id FROM crm_todoist_links WHERE user_id=? AND state<>'active'", [$user_id]) as $d)
            $deleted[$d['kind']][(int)$d['item_id']] = true;

        // 2) Elementy do wysłania / uzgodnienia
        foreach ($wanted as $k => $items) {
            foreach ($items as $id => $r) {
                if (isset($deleted[$k][$id])) continue;                  // usunięte w Todoist — nie wraca
                $body = crm_todoist_payload($k, $r);
                $sig = sha1(json_encode($body));
                $localDone = (bool)$r['is_done'];
                $link = $linked[$k][$id] ?? null;

                if (!$link) {
                    if ($localDone) continue;
                    $res = $api->call('POST', '/tasks', $body + ($proj !== '' ? ['project_id' => $proj] : []));
                    $rid = (string)($res['id'] ?? '');
                    if ($rid === '') continue;
                    db()->prepare("INSERT INTO crm_todoist_links (kind, item_id, user_id, todoist_task_id, sig) VALUES (?, ?, ?, ?, ?)")
                        ->execute([$k, $id, $user_id, $rid, $sig]);
                    $st['pushed']++;
                    continue;
                }
                $rid = (string)$link['todoist_task_id'];
                $open = $isOpen($rid);
                if ($open === null) { $setLink($k, $id, ['state' => 'deleted']); continue; }
                $wasDone = (int)$link['remote_done'] !== 0;

                if ($open && !$localDone) {
                    if ($link['sig'] !== $sig) { $api->call('POST', '/tasks/' . rawurlencode($rid), $body); $setLink($k, $id, ['sig' => $sig]); $st['updated']++; }
                    if ($wasDone) $setLink($k, $id, ['remote_done' => 0]);
                } elseif (!$open && $localDone) {
                    if (!$wasDone) $setLink($k, $id, ['remote_done' => $k === 'case' ? 2 : 1]);
                } elseif (!$open && !$localDone) {
                    if ($k === 'case') {
                        // remote_done: 2 = zamknęliśmy, bo sprawa była zamknięta; 1 = odhaczone w Todoist (sprawa zostaje otwarta).
                        // Sprawa otwarta znowu albo z nowym terminem → zadanie wraca w Todoist.
                        if ((int)$link['remote_done'] === 2 || ((int)$link['remote_done'] === 1 && $link['sig'] !== $sig)) {
                            $api->call('POST', '/tasks/' . rawurlencode($rid) . '/reopen');
                            if ($link['sig'] !== $sig) $api->call('POST', '/tasks/' . rawurlencode($rid), $body);
                            $setLink($k, $id, ['remote_done' => 0, 'sig' => $sig]); $st['updated']++;
                        } elseif (!$wasDone) $setLink($k, $id, ['remote_done' => 1]);
                    } elseif ($wasDone) {   // zadanie otwarte znowu w CRM
                        $api->call('POST', '/tasks/' . rawurlencode($rid) . '/reopen'); $setLink($k, $id, ['remote_done' => 0]); $st['updated']++;
                    } else {                // odhaczone w Todoist
                        crm_todoist_task_set_done_local($id, true, $user_id); $setLink($k, $id, ['remote_done' => 1]); $st['pulled']++;
                    }
                } else { // otwarte w Todoist, zamknięte w CRM
                    if ($wasDone && $k === 'task') { crm_todoist_task_set_done_local($id, false, $user_id); $setLink($k, $id, ['remote_done' => 0]); $st['pulled']++; }
                    else { $api->call('POST', '/tasks/' . rawurlencode($rid) . '/close'); $setLink($k, $id, ['remote_done' => $k === 'case' ? 2 : 1]); $st['closed']++; }
                }
            }
        }
        $st['ok'] = true;
    } catch (\Throwable $e) {
        $st['error'] = mb_substr($e->getMessage(), 0, 300);
        try { db()->prepare("UPDATE task_todoist_tokens SET last_error=? WHERE user_id=?")->execute(['CRM: ' . $st['error'], $user_id]); } catch (\Throwable $e2) {}
    }
    return $st;
}

/** Użytkownicy z połączeniem Todoist i włączonym CRM. */
function crm_todoist_user_ids(): array {
    crm_todoist_migrate();
    return array_map('intval', array_column(db_all(
        "SELECT user_id FROM task_todoist_tokens WHERE is_active=1 AND api_token<>''
            AND (crm_tasks=1 OR crm_cases=1 OR user_id IN (SELECT user_id FROM crm_todoist_links WHERE state='active'))"), 'user_id'));
}
