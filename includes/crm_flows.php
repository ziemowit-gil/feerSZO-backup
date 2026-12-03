<?php
/**
 * includes/crm_flows.php — automatyzacje w stylu Flow: wyzwalacz → kroki (warunki, akcje, oczekiwanie).
 *
 * Przepływ to wiersz crm_automations z action_type='flow' i listą kroków w flow_json.
 * Wyzwalacze są te same co w prostych regułach (crm_automation_fire), plus „ręcznie”
 * (uruchomienie dla grupy albo jednego kontaktu z kreatora).
 *
 * Kroki (flow_json = [{type, …}, …]):
 *   if      {field, op, value}   — warunek; niespełniony kończy przepływ dla kontaktu
 *   wait    {days, hours}        — odkłada resztę kroków do crm_flow_queue (cron crm_flows co 5 min)
 *   send_email_template {template_id} · add_tag/remove_tag {tag} · add_group/remove_group {group_id}
 *   change_contact_status {status} · set_owner {user_id} · create_task {title, due_days, owner}
 *   add_note {body} · notify_user {user, title} · stop
 * Teksty (tytuł zadania, notatka, powiadomienie) przyjmują pola szablonu, np. {imie_nazwisko}.
 */

require_once __DIR__ . '/crm.php';
require_once __DIR__ . '/crm_automation.php';

const CRM_FLOW_TRIGGERS = [
    'contact_created'        => ['Nowy kontakt', 'bi-person-plus'],
    'contact_status_changed' => ['Zmiana statusu kontaktu', 'bi-arrow-left-right'],
    'tag_added'              => ['Dodano tag', 'bi-tag'],
    'case_created'           => ['Nowa sprawa', 'bi-briefcase'],
    'case_status_changed'    => ['Zmiana statusu sprawy', 'bi-kanban'],
    'offer_sent'             => ['Oferta wysłana', 'bi-send'],
    'offer_accepted'         => ['Oferta zaakceptowana', 'bi-hand-thumbs-up'],
    'offer_rejected'         => ['Oferta odrzucona', 'bi-hand-thumbs-down'],
    'manual'                 => ['Ręcznie (dla grupy lub kontaktu)', 'bi-hand-index'],
];

/** Rodzaje kroków: [etykieta, ikona, kolor, grupa w palecie]. */
const CRM_FLOW_STEPS = [
    'if'                    => ['Warunek', 'bi-signpost-split', '#7C3AED', 'Logika'],
    'wait'                  => ['Odczekaj', 'bi-hourglass-split', '#B45309', 'Logika'],
    'stop'                  => ['Zakończ', 'bi-stop-circle', '#6B7280', 'Logika'],
    'send_email_template'   => ['Wyślij e-mail z szablonu', 'bi-envelope', '#0176D3', 'Komunikacja'],
    'notify_user'           => ['Powiadom osobę z zespołu', 'bi-bell', '#0176D3', 'Komunikacja'],
    'create_task'           => ['Utwórz zadanie', 'bi-check2-square', '#047857', 'Praca'],
    'add_note'              => ['Dodaj notatkę', 'bi-sticky', '#047857', 'Praca'],
    'set_owner'             => ['Ustaw opiekuna', 'bi-person-badge', '#047857', 'Praca'],
    'change_contact_status' => ['Zmień status kontaktu', 'bi-arrow-left-right', '#BE185D', 'Dane'],
    'add_tag'               => ['Dodaj tag', 'bi-tag', '#BE185D', 'Dane'],
    'remove_tag'            => ['Usuń tag', 'bi-tag-fill', '#BE185D', 'Dane'],
    'add_group'             => ['Dodaj do grupy', 'bi-collection', '#BE185D', 'Dane'],
    'remove_group'          => ['Usuń z grupy', 'bi-collection-fill', '#BE185D', 'Dane'],
];

/** Pola warunku: [etykieta, rodzaj wartości]. */
const CRM_FLOW_FIELDS = [
    'status'      => ['Status kontaktu', 'status'],
    'type'        => ['Typ kontaktu', 'type'],
    'tag'         => ['Tag', 'text'],
    'group'       => ['Grupa', 'group'],
    'source'      => ['Źródło', 'text'],
    'wojewodztwo' => ['Województwo', 'text'],
    'email'       => ['E-mail', 'none'],
    'phone'       => ['Telefon', 'none'],
    'owner_id'    => ['Opiekun', 'user'],
    'email_opt_out' => ['Wypisany z e-maili', 'none'],
];
const CRM_FLOW_OPS = [
    'eq' => 'jest', 'neq' => 'nie jest', 'has' => 'zawiera / ma', 'not_has' => 'nie ma',
    'empty' => 'jest puste', 'not_empty' => 'jest wypełnione',
];

function crm_flows_migrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    crm_migrate();
    $pdo = db();
    try { $pdo->exec("ALTER TABLE crm_automations ADD COLUMN flow_json TEXT NOT NULL DEFAULT ''"); } catch (\Throwable $e) {}
    try { $pdo->exec("ALTER TABLE crm_automations ADD COLUMN description TEXT NOT NULL DEFAULT ''"); } catch (\Throwable $e) {}
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_flow_queue (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        automation_id INTEGER NOT NULL REFERENCES crm_automations(id) ON DELETE CASCADE,
        contact_id    INTEGER NOT NULL REFERENCES crm_contacts(id) ON DELETE CASCADE,
        step_index    INTEGER NOT NULL,
        context_json  TEXT    NOT NULL DEFAULT '{}',
        run_at        DATETIME NOT NULL,
        status        TEXT    NOT NULL DEFAULT 'pending',
        detail        TEXT    NOT NULL DEFAULT '',
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        done_at       DATETIME
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_crm_flow_queue_due ON crm_flow_queue(status, run_at)");
}

/** Kroki przepływu z JSON-a, odfiltrowane do znanych rodzajów. */
function crm_flow_steps(array $rule): array {
    $steps = json_decode((string)($rule['flow_json'] ?? ''), true);
    if (!is_array($steps)) return [];
    return array_values(array_filter($steps, fn($s) => is_array($s) && isset(CRM_FLOW_STEPS[$s['type'] ?? ''])));
}

/** Czyści kroki z formularza kreatora (tylko znane pola, przycięte teksty). */
function crm_flow_sanitize(array $steps): array {
    $out = [];
    foreach ($steps as $s) {
        $t = (string)($s['type'] ?? '');
        if (!isset(CRM_FLOW_STEPS[$t])) continue;
        $c = ['type' => $t];
        $str = fn($k, $n = 300) => mb_substr(trim((string)($s[$k] ?? '')), 0, $n);
        switch ($t) {
            case 'if':
                $c['field'] = isset(CRM_FLOW_FIELDS[$s['field'] ?? '']) ? $s['field'] : 'status';
                $c['op']    = isset(CRM_FLOW_OPS[$s['op'] ?? '']) ? $s['op'] : 'eq';
                $c['value'] = $str('value', 120);
                break;
            case 'wait':
                $c['days']  = max(0, min(365, (int)($s['days'] ?? 0)));
                $c['hours'] = max(0, min(23, (int)($s['hours'] ?? 0)));
                if (!$c['days'] && !$c['hours']) $c['days'] = 1;
                break;
            case 'send_email_template': $c['template_id'] = (int)($s['template_id'] ?? 0); break;
            case 'add_tag': case 'remove_tag': $c['tag'] = mb_strtolower($str('tag', 60)); break;
            case 'add_group': case 'remove_group': $c['group_id'] = (int)($s['group_id'] ?? 0); break;
            case 'change_contact_status': $c['status'] = $str('status', 40); break;
            case 'set_owner': $c['user_id'] = (int)($s['user_id'] ?? 0); break;
            case 'create_task':
                $c['title'] = $str('title') ?: 'Zadanie z przepływu';
                $c['due_days'] = max(0, min(365, (int)($s['due_days'] ?? 0)));
                $c['owner'] = preg_match('/^(owner|\d+)$/', (string)($s['owner'] ?? '')) ? (string)$s['owner'] : 'owner';
                break;
            case 'add_note': $c['body'] = $str('body', 2000); break;
            case 'notify_user':
                $c['user']  = preg_match('/^(owner|\d+)$/', (string)($s['user'] ?? '')) ? (string)$s['user'] : 'owner';
                $c['title'] = $str('title', 200) ?: 'Przepływ: {imie_nazwisko}';
                break;
        }
        $out[] = $c;
        if (count($out) >= 40) break;
    }
    return $out;
}

/** Czy warunek jest spełniony dla kontaktu. */
function crm_flow_condition(array $contact, array $s): bool {
    $f = (string)($s['field'] ?? ''); $op = (string)($s['op'] ?? 'eq'); $v = trim((string)($s['value'] ?? ''));
    $cid = (int)$contact['id'];
    if ($f === 'tag') {
        $has = $v !== '' && (bool)db_one("SELECT 1 FROM crm_tags WHERE contact_id=? AND LOWER(tag)=?", [$cid, mb_strtolower($v)]);
        return in_array($op, ['neq', 'not_has'], true) ? !$has : $has;
    }
    if ($f === 'group') {
        $has = (bool)db_one("SELECT 1 FROM crm_group_members WHERE group_id=? AND contact_id=?", [(int)$v, $cid]);
        return in_array($op, ['neq', 'not_has'], true) ? !$has : $has;
    }
    $val = trim((string)($contact[$f] ?? ''));
    if ($f === 'email_opt_out') $val = !empty($contact['email_opt_out']) ? '1' : '';
    return match ($op) {
        'eq'        => mb_strtolower($val) === mb_strtolower($v),
        'neq'       => mb_strtolower($val) !== mb_strtolower($v),
        'has'       => $v !== '' && mb_stripos($val, $v) !== false,
        'not_has'   => $v === '' || mb_stripos($val, $v) === false,
        'empty'     => $val === '',
        'not_empty' => $val !== '',
        default     => false,
    };
}

/** Czytelny opis kroku (lista, podgląd, dziennik). */
function crm_flow_step_label(array $s): string {
    [$label] = CRM_FLOW_STEPS[$s['type']] ?? [$s['type']];
    switch ($s['type']) {
        case 'if':
            $fl = CRM_FLOW_FIELDS[$s['field'] ?? ''][0] ?? ($s['field'] ?? '');
            $v = (string)($s['value'] ?? '');
            if (($s['field'] ?? '') === 'group' && $v !== '') $v = (string)(db_one("SELECT name FROM crm_groups WHERE id=?", [(int)$v])['name'] ?? $v);
            if (($s['field'] ?? '') === 'status' && $v !== '') $v = crm_statuses()[$v]['label'] ?? $v;
            return 'Jeśli ' . mb_strtolower($fl) . ' ' . (CRM_FLOW_OPS[$s['op'] ?? ''] ?? '') . (in_array($s['op'] ?? '', ['empty', 'not_empty'], true) ? '' : ' „' . $v . '”');
        case 'wait': return 'Odczekaj ' . trim(((int)$s['days'] ? (int)$s['days'] . ' dn. ' : '') . ((int)$s['hours'] ? (int)$s['hours'] . ' godz.' : ''));
        case 'send_email_template': return 'E-mail: ' . (db_one("SELECT name FROM crm_templates WHERE id=?", [(int)($s['template_id'] ?? 0)])['name'] ?? 'brak szablonu');
        case 'add_tag': return 'Dodaj tag „' . ($s['tag'] ?? '') . '”';
        case 'remove_tag': return 'Usuń tag „' . ($s['tag'] ?? '') . '”';
        case 'add_group': case 'remove_group':
            return $label . ': ' . (db_one("SELECT name FROM crm_groups WHERE id=?", [(int)($s['group_id'] ?? 0)])['name'] ?? '—');
        case 'change_contact_status': return 'Status → ' . (crm_statuses()[$s['status'] ?? '']['label'] ?? ($s['status'] ?? ''));
        case 'set_owner': return 'Opiekun → ' . (db_one("SELECT name FROM users WHERE id=?", [(int)($s['user_id'] ?? 0)])['name'] ?? '—');
        case 'create_task': return 'Zadanie: ' . ($s['title'] ?? '') . ((int)($s['due_days'] ?? 0) ? ' (termin +' . (int)$s['due_days'] . ' dn.)' : '');
        case 'add_note': return 'Notatka: ' . mb_strimwidth((string)($s['body'] ?? ''), 0, 60, '…');
        case 'notify_user': return 'Powiadomienie: ' . ($s['title'] ?? '');
    }
    return $label;
}

/** Osoba z kroku: 'owner' = opiekun kontaktu (albo autor przepływu), liczba = id użytkownika. */
function crm_flow_user(string $who, array $contact, array $rule): int {
    if ($who === 'owner') return (int)($contact['owner_id'] ?? 0) ?: (int)($rule['created_by'] ?? 0);
    return (int)$who;
}

/**
 * Wykonuje kroki od $start dla kontaktu. $dry = tylko sprawdzenie (nic nie zapisuje).
 * Zwraca dziennik: lista ['i','label','result'] (result: ok, skip, stop, wait, error, dry).
 */
function crm_flow_run(array $rule, int $contact_id, array $context = [], int $start = 0, bool $dry = false): array {
    crm_flows_migrate();
    $steps = crm_flow_steps($rule);
    $log = [];
    for ($i = $start; $i < count($steps); $i++) {
        $s = $steps[$i];
        $contact = db_one("SELECT * FROM crm_contacts WHERE id=?", [$contact_id]);
        if (!$contact) { $log[] = ['i' => $i, 'label' => 'Kontakt', 'result' => 'error', 'detail' => 'Kontakt nie istnieje.']; break; }
        $label = crm_flow_step_label($s);
        $render = fn(string $t) => CrmManager::renderTemplate($t, $contact);
        try {
            switch ($s['type']) {
                case 'if':
                    $ok = crm_flow_condition($contact, $s);
                    $log[] = ['i' => $i, 'label' => $label, 'result' => $ok ? 'ok' : 'stop', 'detail' => $ok ? 'spełniony' : 'niespełniony — koniec przepływu'];
                    if (!$ok) return $log;
                    continue 2;
                case 'stop':
                    $log[] = ['i' => $i, 'label' => $label, 'result' => 'stop', 'detail' => ''];
                    return $log;
                case 'wait':
                    $sec = (int)$s['days'] * 86400 + (int)$s['hours'] * 3600;
                    $at = date('Y-m-d H:i:s', time() + $sec);
                    if (!$dry) {
                        db_insert('crm_flow_queue', [
                            'automation_id' => (int)$rule['id'], 'contact_id' => $contact_id, 'step_index' => $i + 1,
                            'context_json' => json_encode($context, JSON_UNESCAPED_UNICODE), 'run_at' => $at, 'status' => 'pending',
                        ]);
                    }
                    $log[] = ['i' => $i, 'label' => $label, 'result' => 'wait', 'detail' => 'dalsze kroki ' . date('d.m.Y H:i', strtotime($at))];
                    return $log;
            }
            // Test nie zapisuje zmian, więc późniejsze warunki widzą kontakt sprzed przepływu
            if ($dry) { $log[] = ['i' => $i, 'label' => $label, 'result' => 'dry', 'detail' => ''];  continue; }

            switch ($s['type']) {
                case 'send_email_template':
                case 'add_tag':
                case 'remove_tag':
                case 'change_contact_status':
                    // Te akcje ma już silnik prostych reguł — używamy go, żeby zachowanie było identyczne
                    $map = ['send_email_template' => ['template_id' => $s['template_id'] ?? 0], 'add_tag' => ['tag' => $s['tag'] ?? ''],
                            'remove_tag' => ['tag' => $s['tag'] ?? ''], 'change_contact_status' => ['status' => $s['status'] ?? '']];
                    crm_automation_run_action(['id' => $rule['id'], 'name' => $rule['name'], 'created_by' => $rule['created_by'],
                        'action_type' => $s['type'], 'action_config' => json_encode($map[$s['type']])], $contact_id, $context);
                    break;
                case 'add_group':
                    if ((int)$s['group_id']) db()->prepare("INSERT OR IGNORE INTO crm_group_members (group_id, contact_id, added_by, added_at) VALUES (?,?,?,?)")
                        ->execute([(int)$s['group_id'], $contact_id, $rule['created_by'] ?: null, date('Y-m-d H:i:s')]);
                    break;
                case 'remove_group':
                    db()->prepare("DELETE FROM crm_group_members WHERE group_id=? AND contact_id=?")->execute([(int)$s['group_id'], $contact_id]);
                    break;
                case 'set_owner':
                    if ((int)$s['user_id']) db()->prepare("UPDATE crm_contacts SET owner_id=?, updated_at=datetime('now') WHERE id=?")->execute([(int)$s['user_id'], $contact_id]);
                    break;
                case 'create_task':
                    require_once __DIR__ . '/crm_tasks.php';
                    $owner = crm_flow_user((string)$s['owner'], $contact, $rule);
                    if ($owner && !crm_task_owner_ok($owner)) $owner = 0;
                    $r = crm_task_add(['title' => $render((string)$s['title']), 'contact_id' => $contact_id, 'owner_id' => $owner,
                        'description' => 'Z przepływu „' . $rule['name'] . '”.',
                        'due_date' => (int)$s['due_days'] ? date('Y-m-d', strtotime('+' . (int)$s['due_days'] . ' days')) : '']);
                    if (empty($r['ok'])) throw new \RuntimeException($r['error'] ?? 'Nie udało się utworzyć zadania.');
                    break;
                case 'add_note':
                    db_insert('crm_notes', ['contact_id' => $contact_id, 'body' => $render((string)$s['body']) ?: '—',
                        'created_by' => $rule['created_by'] ?: null, 'created_at' => date('Y-m-d H:i:s')]);
                    break;
                case 'notify_user':
                    require_once __DIR__ . '/notifications.php';
                    $u = crm_flow_user((string)$s['user'], $contact, $rule);
                    if ($u) notif_create($u, 'crm_flow', $render((string)$s['title']), 'Przepływ „' . $rule['name'] . '”',
                        APP_URL . '/crm/contact/view.php?id=' . $contact_id);
                    break;
            }
            $log[] = ['i' => $i, 'label' => $label, 'result' => 'ok', 'detail' => ''];
        } catch (\Throwable $e) {
            $log[] = ['i' => $i, 'label' => $label, 'result' => 'error', 'detail' => $e->getMessage()];
            return $log; // błąd zatrzymuje przepływ dla tego kontaktu
        }
    }
    return $log;
}

/** Zapis jednego przebiegu do dziennika automatyzacji (zwięzły opis kroków). */
function crm_flow_log(array $rule, int $contact_id, string $event, array $log): void {
    $status = 'ok';
    foreach ($log as $l) if ($l['result'] === 'error') $status = 'error';
    $detail = implode(' · ', array_map(fn($l) => ($l['i'] + 1) . '. ' . $l['label'] . ' — ' . $l['result'] . ($l['detail'] !== '' ? ' (' . $l['detail'] . ')' : ''), $log));
    crm_automation_log((int)$rule['id'], $contact_id, $event, $status, mb_substr($detail, 0, 2000));
}

/** Kroki odłożone przez „Odczekaj”, którym minął termin (cron/crm_flows.php). */
function crm_flow_queue_process(int $limit = 200): array {
    crm_flows_migrate();
    $due = db_all("SELECT q.*, a.is_active FROM crm_flow_queue q JOIN crm_automations a ON a.id=q.automation_id
                    WHERE q.status='pending' AND q.run_at <= ? ORDER BY q.run_at LIMIT " . (int)$limit, [date('Y-m-d H:i:s')]);
    $n = ['done' => 0, 'error' => 0, 'cancelled' => 0];
    foreach ($due as $q) {
        db()->prepare("UPDATE crm_flow_queue SET status='running' WHERE id=? AND status='pending'")->execute([(int)$q['id']]);
        $rule = db_one("SELECT * FROM crm_automations WHERE id=?", [(int)$q['automation_id']]);
        if (!$rule || !(int)$rule['is_active']) {
            db()->prepare("UPDATE crm_flow_queue SET status='cancelled', detail='przepływ wyłączony', done_at=datetime('now') WHERE id=?")->execute([(int)$q['id']]);
            $n['cancelled']++; continue;
        }
        $log = crm_flow_run($rule, (int)$q['contact_id'], json_decode((string)$q['context_json'], true) ?: [], (int)$q['step_index']);
        crm_flow_log($rule, (int)$q['contact_id'], 'wait_resume', $log);
        $err = (bool)array_filter($log, fn($l) => $l['result'] === 'error');
        db()->prepare("UPDATE crm_flow_queue SET status=?, done_at=datetime('now') WHERE id=?")->execute([$err ? 'error' : 'done', (int)$q['id']]);
        $n[$err ? 'error' : 'done']++;
    }
    return $n;
}
