<?php
/**
 * crm/settings/flows.php — kreator automatyzacji w stylu Flow.
 *
 * Lista przepływów i edytor: wyzwalacz u góry, pod nim kroki (warunek, odczekaj, akcje),
 * dodawane z palety albo przyciskiem „+” między krokami, ze zmianą kolejności, kopiowaniem i usuwaniem.
 * Test „bez zmian” na wybranym kontakcie pokazuje, co by się stało; przepływ „ręczny” uruchamia się
 * dla kontaktu albo całej grupy. Pod edytorem dziennik przebiegów i kroki czekające na swój czas.
 * Silnik: includes/crm_flows.php (odkładanie kroków: cron/crm_flows.php).
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_flows.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_tasks.php';
require_login();
require_module_enabled('crm_enabled', 'CRM');
if (!can_write('crm_ustawienia') && !is_admin()) { flash_set('danger', 'Brak uprawnień do ustawień CRM.'); header('Location: ' . APP_URL . '/crm/dashboard.php'); exit; }
crm_require('settings', 'write');
crm_flows_migrate();
$PAGE_TITLE = 'CRM — Automatyzacje (Flow)';
$uid = (int)(current_user()['id'] ?? 0);

/** Gotowe przepływy do startu. */
$STARTERS = [
    'welcome' => ['Powitanie nowego kontaktu', 'contact_created', [], [
        ['type' => 'if', 'field' => 'email', 'op' => 'not_empty', 'value' => ''],
        ['type' => 'wait', 'days' => 1, 'hours' => 0],
        ['type' => 'send_email_template', 'template_id' => 0],
        ['type' => 'wait', 'days' => 7, 'hours' => 0],
        ['type' => 'create_task', 'title' => 'Zadzwoń do {imie_nazwisko} — tydzień po powitaniu', 'due_days' => 2, 'owner' => 'owner'],
    ]],
    'offer' => ['Przypomnienie po wysłanej ofercie', 'offer_sent', [], [
        ['type' => 'wait', 'days' => 7, 'hours' => 0],
        ['type' => 'if', 'field' => 'status', 'op' => 'neq', 'value' => 'klient'],
        ['type' => 'create_task', 'title' => 'Dopytaj {imie_nazwisko} o ofertę', 'due_days' => 1, 'owner' => 'owner'],
        ['type' => 'notify_user', 'user' => 'owner', 'title' => 'Oferta bez odpowiedzi: {imie_nazwisko}'],
    ]],
    'donor' => ['Podziękowanie darczyńcy', 'tag_added', ['tag' => 'darczyńca'], [
        ['type' => 'add_group', 'group_id' => 0],
        ['type' => 'create_task', 'title' => 'Podziękuj {imie_nazwisko} za wsparcie', 'due_days' => 3, 'owner' => 'owner'],
        ['type' => 'add_note', 'body' => 'Dodano do opieki nad darczyńcami (przepływ).'],
    ]],
    'blank' => ['Nowy przepływ', 'manual', [], []],
];

// ── AJAX: wyszukiwanie kontaktu do testu ─────────────────────────────────────
if (($_GET['ajax'] ?? '') === 'contacts') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string)($_GET['q'] ?? ''));
    $rows = mb_strlen($q) < 2 ? [] : db_all("SELECT id, imie_nazwisko AS name, email FROM crm_contacts WHERE crm_active=1 AND (imie_nazwisko LIKE ? OR email LIKE ?) ORDER BY imie_nazwisko LIMIT 10", ['%' . $q . '%', '%' . $q . '%']);
    echo json_encode(['ok' => true, 'items' => $rows], JSON_UNESCAPED_UNICODE); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['_op'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $flow = $id ? db_one("SELECT * FROM crm_automations WHERE id=? AND action_type='flow'", [$id]) : null;

    if ($op === 'save') {
        $name  = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
        $event = (string)($_POST['trigger_event'] ?? '');
        $steps = crm_flow_sanitize(json_decode((string)($_POST['flow_json'] ?? '[]'), true) ?: []);
        if ($name === '' || !isset(CRM_FLOW_TRIGGERS[$event])) {
            flash_set('danger', 'Podaj nazwę i wyzwalacz przepływu.');
            header('Location: ?id=' . $id); exit;
        }
        $tc = [];
        foreach (['to_status', 'tag', 'source', 'contact_type'] as $k) {
            $v = trim((string)($_POST['t_' . $k] ?? ''));
            if ($v !== '') $tc[$k] = $k === 'tag' ? mb_strtolower($v) : $v;
        }
        $data = [
            'name' => $name, 'description' => mb_substr(trim((string)($_POST['description'] ?? '')), 0, 500),
            'trigger_event' => $event, 'trigger_config' => json_encode($tc, JSON_UNESCAPED_UNICODE),
            'action_type' => 'flow', 'action_config' => '{}', 'flow_json' => json_encode($steps, JSON_UNESCAPED_UNICODE),
            'is_active' => !empty($_POST['is_active']) ? 1 : 0,
        ];
        if ($flow) {
            $sets = implode(',', array_map(fn($k) => "$k=?", array_keys($data)));
            db()->prepare("UPDATE crm_automations SET $sets, updated_at=datetime('now') WHERE id=?")->execute([...array_values($data), $id]);
        } else {
            $data['created_by'] = $uid ?: null;
            $id = (int)db_insert('crm_automations', $data);
        }
        flash_set('success', 'Przepływ zapisany' . ($data['is_active'] ? ' i włączony.' : ' (wyłączony — włącz go, gdy będzie gotowy).'));
        header('Location: ?id=' . $id); exit;
    }
    if ($flow && $op === 'toggle') {
        db()->prepare("UPDATE crm_automations SET is_active=1-is_active, updated_at=datetime('now') WHERE id=?")->execute([$id]);
        header('Location: ' . (!empty($_POST['back']) ? '?id=' . $id : '?')); exit;
    }
    if ($flow && $op === 'duplicate') {
        $copy = $flow; unset($copy['id']);
        $copy['name'] = mb_substr($flow['name'] . ' (kopia)', 0, 120); $copy['is_active'] = 0; $copy['run_count'] = 0; $copy['last_run_at'] = null;
        $copy['created_by'] = $uid ?: null; $copy['created_at'] = $copy['updated_at'] = date('Y-m-d H:i:s');
        $nid = (int)db_insert('crm_automations', $copy);
        flash_set('success', 'Skopiowano przepływ (wyłączony).');
        header('Location: ?id=' . $nid); exit;
    }
    if ($flow && $op === 'delete') {
        db()->prepare("DELETE FROM crm_flow_queue WHERE automation_id=?")->execute([$id]);
        db()->prepare("DELETE FROM crm_automations WHERE id=?")->execute([$id]);
        flash_set('success', 'Przepływ usunięty.');
        header('Location: ?'); exit;
    }
    if ($flow && $op === 'cancel_wait') {
        db()->prepare("UPDATE crm_flow_queue SET status='cancelled', detail='anulowane ręcznie', done_at=datetime('now') WHERE id=? AND automation_id=? AND status='pending'")
            ->execute([(int)($_POST['queue_id'] ?? 0), $id]);
        header('Location: ?id=' . $id . '#flow-history'); exit;
    }
    if ($flow && ($op === 'test' || $op === 'run_contact' || $op === 'run_group')) {
        header('Content-Type: application/json; charset=utf-8');
        $out = function (array $d) { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };
        if ($op === 'run_group') {
            if ($flow['trigger_event'] !== 'manual') $out(['ok' => false, 'error' => 'Dla grupy można uruchomić tylko przepływ z wyzwalaczem „Ręcznie”.']);
            if (!(int)$flow['is_active']) $out(['ok' => false, 'error' => 'Najpierw włącz przepływ.']);
            $ids = array_column(db_all("SELECT m.contact_id FROM crm_group_members m JOIN crm_contacts c ON c.id=m.contact_id WHERE m.group_id=? AND c.crm_active=1 LIMIT 1000", [(int)($_POST['group_id'] ?? 0)]), 'contact_id');
            $err = 0;
            foreach ($ids as $cid) {
                $log = crm_flow_run($flow, (int)$cid, ['manual' => 1]);
                crm_flow_log($flow, (int)$cid, 'manual', $log);
                if (array_filter($log, fn($l) => $l['result'] === 'error')) $err++;
            }
            db()->prepare("UPDATE crm_automations SET run_count=run_count+?, last_run_at=datetime('now') WHERE id=?")->execute([count($ids), $id]);
            $out(['ok' => true, 'message' => 'Uruchomiono dla ' . count($ids) . ' kontaktów' . ($err ? ', z błędem: ' . $err : '') . '.']);
        }
        $cid = (int)($_POST['contact_id'] ?? 0);
        if (!$cid || !db_one("SELECT id FROM crm_contacts WHERE id=?", [$cid])) $out(['ok' => false, 'error' => 'Wybierz kontakt.']);
        if ($op === 'test') $out(['ok' => true, 'log' => crm_flow_run($flow, $cid, ['manual' => 1], 0, true)]);
        if ($flow['trigger_event'] !== 'manual') $out(['ok' => false, 'error' => 'Ręcznie można uruchomić tylko przepływ z wyzwalaczem „Ręcznie”.']);
        if (!(int)$flow['is_active']) $out(['ok' => false, 'error' => 'Najpierw włącz przepływ.']);
        $log = crm_flow_run($flow, $cid, ['manual' => 1]);
        crm_flow_log($flow, $cid, 'manual', $log);
        db()->prepare("UPDATE crm_automations SET run_count=run_count+1, last_run_at=datetime('now') WHERE id=?")->execute([$id]);
        $out(['ok' => true, 'log' => $log]);
    }
    header('Location: ?'); exit;
}

// ── Dane do widoku ───────────────────────────────────────────────────────────
$edit = null;
if (isset($_GET['id'])) {
    $edit = db_one("SELECT * FROM crm_automations WHERE id=? AND action_type='flow'", [(int)$_GET['id']]);
    if (!$edit) { flash_set('danger', 'Nie ma takiego przepływu.'); header('Location: ?'); exit; }
} elseif (isset($_GET['new'])) {
    $st = $STARTERS[(string)$_GET['new']] ?? $STARTERS['blank'];
    $edit = ['id' => 0, 'name' => $st[0], 'description' => '', 'trigger_event' => $st[1], 'trigger_config' => json_encode($st[2], JSON_UNESCAPED_UNICODE),
             'flow_json' => json_encode($st[3], JSON_UNESCAPED_UNICODE), 'is_active' => 0, 'run_count' => 0, 'last_run_at' => null];
}

$flows = $edit ? [] : db_all("SELECT a.*, (SELECT COUNT(*) FROM crm_flow_queue q WHERE q.automation_id=a.id AND q.status='pending') AS waiting
                               FROM crm_automations a WHERE a.action_type='flow' ORDER BY a.is_active DESC, a.name");
$opts = [
    'statuses'  => array_map(fn($s) => $s['label'], crm_statuses()),
    'types'     => array_map(fn($t) => $t['short'], CRM_CONTACT_TYPES),
    'case_statuses' => array_map(fn($s) => $s['label'], crm_case_statuses()),
    'templates' => array_column(db_all("SELECT id, name FROM crm_templates WHERE channel='email' AND is_active=1 ORDER BY name"), 'name', 'id'),
    'groups'    => array_column(db_all("SELECT id, name FROM crm_groups ORDER BY name"), 'name', 'id'),
    'users'     => array_column(crm_task_people(), 'name', 'id'),
    'tags'      => array_column(db_all("SELECT DISTINCT tag FROM crm_tags ORDER BY tag LIMIT 300"), 'tag'),
    'steps'     => CRM_FLOW_STEPS, 'fields' => CRM_FLOW_FIELDS, 'ops' => CRM_FLOW_OPS,
];
$history = $queue = [];
if ($edit && $edit['id']) {
    $history = db_all("SELECT l.*, c.imie_nazwisko FROM crm_automation_log l LEFT JOIN crm_contacts c ON c.id=l.contact_id WHERE l.automation_id=? ORDER BY l.id DESC LIMIT 30", [(int)$edit['id']]);
    $queue = db_all("SELECT q.*, c.imie_nazwisko FROM crm_flow_queue q LEFT JOIN crm_contacts c ON c.id=q.contact_id WHERE q.automation_id=? AND q.status='pending' ORDER BY q.run_at LIMIT 50", [(int)$edit['id']]);
}
$fmt = fn($d) => $d ? date('d.m.Y H:i', strtotime((string)$d)) : '—';

include __DIR__ . '/../includes/header_crm.php';
require_once __DIR__ . '/_nav.php';
?>
<style>
.flw-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: .9rem; }
.flw-card { background: #fff; border: 1px solid var(--crm-border, #E5E7EB); border-radius: 12px; padding: 1rem 1.1rem; display: flex; flex-direction: column; gap: .45rem; }
.flw-card h2 { font-size: 1rem; margin: 0; }
.flw-meta { font-size: .8rem; color: #4B5563; }
.flw-chain { display: flex; flex-wrap: wrap; gap: .25rem; font-size: .75rem; color: #374151; }
.flw-chain span { background: #F3F4F6; border-radius: 999px; padding: .1rem .5rem; }
.flw-on { color: #047857; font-weight: 600; } .flw-off { color: #6B7280; }
.flw-starters { display: flex; flex-wrap: wrap; gap: .5rem; }
.flw-ed { display: grid; grid-template-columns: minmax(0, 1fr) 280px; gap: 1.25rem; align-items: start; }
@media (max-width: 1100px) { .flw-ed { grid-template-columns: 1fr; } }
.flw-canvas { background: #F8FAFC; border: 1px solid #E5E7EB; border-radius: 12px; padding: 1.25rem 1rem; }
.flw-node { position: relative; max-width: 560px; margin: 0 auto; background: #fff; border: 1px solid #D1D5DB; border-left: 5px solid var(--c, #6B7280); border-radius: 10px; }
.flw-node__head { display: flex; align-items: center; gap: .5rem; padding: .55rem .75rem; }
.flw-node__head i.k { color: var(--c); font-size: 1.05rem; }
.flw-node__title { flex: 1; min-width: 0; font-size: .88rem; }
.flw-node__title b { display: block; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: #4B5563; font-weight: 600; }
.flw-node__acts { display: flex; gap: .1rem; }
.flw-node__acts button { border: 0; background: none; color: #4B5563; padding: .15rem .35rem; border-radius: 6px; }
.flw-node__acts button:hover, .flw-node__acts button:focus-visible { background: #F3F4F6; color: #111827; }
.flw-node__body { border-top: 1px solid #F3F4F6; padding: .65rem .75rem .75rem; display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .5rem; }
.flw-node__body label { font-size: .72rem; font-weight: 600; color: #374151; display: flex; flex-direction: column; gap: .15rem; }
.flw-node__body .wide { grid-column: 1 / -1; }
.flw-node--trigger { border-left-color: #111827; }
.flw-join { display: flex; flex-direction: column; align-items: center; height: 46px; justify-content: center; position: relative; }
.flw-join::before { content: ""; position: absolute; top: 0; bottom: 0; width: 2px; background: #CBD5E1; }
.flw-join button { position: relative; z-index: 1; width: 26px; height: 26px; border-radius: 50%; border: 1px solid #94A3B8; background: #fff; color: #334155; line-height: 1; padding: 0; }
.flw-join button:hover, .flw-join button:focus-visible { background: #1E6DFF; color: #fff; border-color: #1E6DFF; }
.flw-join.is-target button { background: #1E6DFF; color: #fff; border-color: #1E6DFF; }
.flw-end { text-align: center; font-size: .75rem; color: #4B5563; }
.flw-palette { background: #fff; border: 1px solid #E5E7EB; border-radius: 12px; padding: .85rem; position: sticky; top: 1rem; }
.flw-palette h3 { font-size: .72rem; text-transform: uppercase; letter-spacing: .05em; color: #4B5563; margin: .6rem 0 .3rem; }
.flw-palette button { display: flex; align-items: center; gap: .5rem; width: 100%; text-align: left; border: 1px solid #E5E7EB; background: #fff; border-radius: 8px; padding: .38rem .55rem; margin-bottom: .3rem; font-size: .82rem; color: #111827; }
.flw-palette button:hover, .flw-palette button:focus-visible { border-color: var(--c); background: #F9FAFB; }
.flw-palette button i { color: var(--c); }
.flw-res-ok { color: #047857; } .flw-res-error { color: #B91C1C; } .flw-res-stop, .flw-res-dry { color: #374151; } .flw-res-wait { color: #92400E; }
</style>

<nav aria-label="breadcrumb" class="mb-3"><ol class="breadcrumb mb-0 small">
  <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/settings/">Ustawienia CRM</a></li>
  <?php if ($edit): ?><li class="breadcrumb-item"><a href="?">Automatyzacje (Flow)</a></li><li class="breadcrumb-item active"><?= h($edit['name']) ?></li>
  <?php else: ?><li class="breadcrumb-item active">Automatyzacje (Flow)</li><?php endif; ?>
</ol></nav>
<?= flash_get() ?>

<?php if (!$edit): ?>
<div class="crm-object-header shadow-sm mb-3">
  <div class="crm-object-icon"><i class="bi bi-diagram-3-fill" aria-hidden="true"></i></div>
  <div>
    <h1 class="crm-object-title">Automatyzacje (Flow)</h1>
    <div class="crm-object-count">Wyzwalacz, a po nim kroki: warunki, odczekanie i akcje — <?= count($flows) ?> przepływów</div>
  </div>
  <div class="crm-object-actions"><a class="btn btn-crm-primary btn-sm" href="?new=blank"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Nowy przepływ</a></div>
</div>

<section class="mb-4" aria-labelledby="flw-start">
  <h2 id="flw-start" class="h6 mb-2">Zacznij od gotowego</h2>
  <div class="flw-starters">
    <?php foreach ($STARTERS as $k => $st): if ($k === 'blank') continue; ?>
    <a class="btn btn-crm-outline btn-sm" href="?new=<?= h($k) ?>"><i class="bi <?= h(CRM_FLOW_TRIGGERS[$st[1]][1]) ?> me-1" aria-hidden="true"></i><?= h($st[0]) ?></a>
    <?php endforeach; ?>
  </div>
</section>

<?php if (!$flows): ?>
<p class="text-body-secondary">Nie ma jeszcze przepływów. Proste reguły „zdarzenie → jedna akcja” są w <a href="automations.php">Regułach automatyzacji</a>.</p>
<?php else: ?>
<div class="flw-list">
  <?php foreach ($flows as $f): $steps = crm_flow_steps($f); $tc = json_decode((string)$f['trigger_config'], true) ?: []; ?>
  <article class="flw-card">
    <div class="d-flex align-items-start gap-2">
      <h2 class="flex-grow-1"><a href="?id=<?= (int)$f['id'] ?>"><?= h($f['name']) ?></a></h2>
      <span class="<?= $f['is_active'] ? 'flw-on' : 'flw-off' ?> small"><?= $f['is_active'] ? 'włączony' : 'wyłączony' ?></span>
    </div>
    <div class="flw-meta"><i class="bi <?= h(CRM_FLOW_TRIGGERS[$f['trigger_event']][1] ?? 'bi-lightning') ?> me-1" aria-hidden="true"></i><?= h(CRM_FLOW_TRIGGERS[$f['trigger_event']][0] ?? $f['trigger_event']) ?><?php foreach ($tc as $k => $v) echo ' · ' . h($v); ?></div>
    <?php if ($f['description'] ?? ''): ?><div class="flw-meta"><?= h($f['description']) ?></div><?php endif; ?>
    <div class="flw-chain" aria-label="Kroki"><?php foreach (array_slice($steps, 0, 6) as $s): ?><span><?= h(crm_flow_step_label($s)) ?></span><?php endforeach; if (count($steps) > 6) echo '<span>+' . (count($steps) - 6) . '</span>'; if (!$steps) echo '<span>bez kroków</span>'; ?></div>
    <div class="flw-meta">Uruchomień: <?= (int)$f['run_count'] ?> · ostatnio <?= h($fmt($f['last_run_at'])) ?><?= (int)$f['waiting'] ? ' · czeka: ' . (int)$f['waiting'] : '' ?></div>
    <div class="d-flex gap-1 mt-1">
      <a class="btn btn-sm btn-crm-outline" href="?id=<?= (int)$f['id'] ?>">Edytuj</a>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="toggle"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="btn btn-sm btn-crm-outline"><?= $f['is_active'] ? 'Wyłącz' : 'Włącz' ?></button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="duplicate"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="btn btn-sm btn-crm-outline">Kopiuj</button></form>
    </div>
  </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php else: $tc = json_decode((string)$edit['trigger_config'], true) ?: []; ?>
<form method="post" id="flwForm" class="mb-3">
  <?= csrf_field() ?><input type="hidden" name="_op" value="save"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
  <input type="hidden" name="flow_json" id="flwJson">
  <div class="crm-object-header shadow-sm mb-3" style="flex-wrap:wrap">
    <div class="crm-object-icon"><i class="bi bi-diagram-3-fill" aria-hidden="true"></i></div>
    <div class="flex-grow-1" style="min-width:240px">
      <label class="visually-hidden" for="flwName">Nazwa przepływu</label>
      <input id="flwName" name="name" class="form-control fw-semibold" value="<?= h($edit['name']) ?>" required maxlength="120">
      <label class="visually-hidden" for="flwDesc">Opis</label>
      <input id="flwDesc" name="description" class="form-control form-control-sm mt-1" value="<?= h($edit['description'] ?? '') ?>" placeholder="Opis — po co jest ten przepływ (opcjonalnie)" maxlength="500">
    </div>
    <div class="crm-object-actions d-flex align-items-center gap-2 flex-wrap">
      <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" name="is_active" id="flwActive" value="1"<?= $edit['is_active'] ? ' checked' : '' ?>><label class="form-check-label small" for="flwActive">Włączony</label></div>
      <button class="btn btn-crm-primary btn-sm"><i class="bi bi-check-lg me-1" aria-hidden="true"></i>Zapisz</button>
      <a class="btn btn-crm-outline btn-sm" href="?">Wróć</a>
    </div>
  </div>

  <div class="flw-ed">
    <div class="flw-canvas" aria-label="Przebieg przepływu">
      <div class="flw-node flw-node--trigger" style="--c:#111827">
        <div class="flw-node__head"><i class="bi bi-lightning-charge-fill k" aria-hidden="true"></i><div class="flw-node__title"><b>Wyzwalacz</b>Kiedy uruchomić przepływ</div></div>
        <div class="flw-node__body">
          <label class="wide">Zdarzenie
            <select name="trigger_event" id="flwEvent" class="form-select form-select-sm">
              <?php foreach (CRM_FLOW_TRIGGERS as $k => [$l]): ?><option value="<?= h($k) ?>"<?= $edit['trigger_event'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
            </select></label>
          <label data-ev="contact_status_changed">Nowy status kontaktu
            <select name="t_to_status" class="form-select form-select-sm" data-ev-field><option value="">dowolny</option>
              <?php foreach ($opts['statuses'] as $k => $l): ?><option value="<?= h($k) ?>"<?= ($tc['to_status'] ?? '') === (string)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
          <label data-ev="case_status_changed">Nowy status sprawy
            <select name="t_to_status" class="form-select form-select-sm" data-ev-field><option value="">dowolny</option>
              <?php foreach ($opts['case_statuses'] as $k => $l): ?><option value="<?= h($k) ?>"<?= ($tc['to_status'] ?? '') === (string)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
          <label data-ev="tag_added">Tag
            <input name="t_tag" class="form-control form-control-sm" list="flwTags" value="<?= h($tc['tag'] ?? '') ?>" placeholder="dowolny" data-ev-field></label>
          <label data-ev="contact_created">Źródło kontaktu
            <input name="t_source" class="form-control form-control-sm" value="<?= h($tc['source'] ?? '') ?>" placeholder="dowolne" data-ev-field></label>
          <label data-ev="*">Tylko typ kontaktu
            <select name="t_contact_type" class="form-select form-select-sm"><option value="">dowolny</option>
              <?php foreach ($opts['types'] as $k => $l): ?><option value="<?= h($k) ?>"<?= ($tc['contact_type'] ?? '') === (string)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
        </div>
      </div>
      <div id="flwSteps"></div>
      <p class="flw-end mt-2">Koniec przepływu</p>
    </div>

    <aside class="flw-palette" aria-labelledby="flwPalH">
      <h2 id="flwPalH" class="h6 mb-1">Dodaj krok</h2>
      <p class="small text-body-secondary mb-1" id="flwPalHint">Krok trafi na koniec. Kliknij „+” między krokami, żeby wstawić go w środku.</p>
      <?php $grp = ''; foreach (CRM_FLOW_STEPS as $k => [$l, $ic, $col, $g]): if ($g !== $grp): $grp = $g; ?><h3><?= h($g) ?></h3><?php endif; ?>
      <button type="button" data-add="<?= h($k) ?>" style="--c:<?= h($col) ?>"><i class="bi <?= h($ic) ?>" aria-hidden="true"></i><?= h($l) ?></button>
      <?php endforeach; ?>
      <p class="small text-body-secondary mt-2 mb-0">W tytułach i notatkach możesz wstawić pola kontaktu, np. <code>{imie_nazwisko}</code>, <code>{email}</code>.</p>
    </aside>
  </div>
</form>
<datalist id="flwTags"><?php foreach ($opts['tags'] as $t): ?><option value="<?= h($t) ?>"><?php endforeach; ?></datalist>

<?php if ($edit['id']): ?>
<section class="card mb-3" aria-labelledby="flwTestH">
  <div class="card-body">
    <h2 id="flwTestH" class="h6">Sprawdź i uruchom</h2>
    <p class="small text-body-secondary mb-2">„Sprawdź” pokazuje, co przepływ zrobiłby z kontaktem — niczego nie zapisuje. Zapisz zmiany przed sprawdzeniem.</p>
    <div class="d-flex flex-wrap gap-2 align-items-end">
      <label class="small fw-semibold d-flex flex-column" style="min-width:260px">Kontakt
        <input id="flwContactQ" class="form-control form-control-sm" placeholder="Wpisz imię, nazwisko albo e-mail" autocomplete="off" list="flwContacts"></label>
      <datalist id="flwContacts"></datalist>
      <button type="button" class="btn btn-crm-outline btn-sm" data-run="test"><i class="bi bi-eye me-1" aria-hidden="true"></i>Sprawdź (bez zmian)</button>
      <?php if ($edit['trigger_event'] === 'manual'): ?>
      <button type="button" class="btn btn-crm-primary btn-sm" data-run="run_contact"><i class="bi bi-play-fill me-1" aria-hidden="true"></i>Uruchom dla kontaktu</button>
      <span class="mx-1 text-body-secondary small">albo</span>
      <label class="small fw-semibold d-flex flex-column">Grupa
        <select id="flwGroup" class="form-select form-select-sm"><?php foreach ($opts['groups'] as $gid => $gn): ?><option value="<?= (int)$gid ?>"><?= h($gn) ?></option><?php endforeach; ?></select></label>
      <button type="button" class="btn btn-crm-primary btn-sm" data-run="run_group"><i class="bi bi-people me-1" aria-hidden="true"></i>Uruchom dla grupy</button>
      <?php endif; ?>
    </div>
    <div id="flwOut" class="mt-2 small" role="status" aria-live="polite"></div>
  </div>
</section>

<section class="card mb-3" id="flow-history" aria-labelledby="flwHistH">
  <div class="card-body">
    <h2 id="flwHistH" class="h6">Przebiegi</h2>
    <?php if ($queue): ?>
    <h3 class="small fw-semibold mt-2">Czekają na swój czas (<?= count($queue) ?>)</h3>
    <ul class="list-unstyled small mb-3">
      <?php foreach ($queue as $q): ?>
      <li class="d-flex align-items-center gap-2 py-1 border-bottom"><span style="width:8.5rem"><?= h($fmt($q['run_at'])) ?></span>
        <a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$q['contact_id'] ?>" class="flex-grow-1"><?= h($q['imie_nazwisko'] ?? '#' . $q['contact_id']) ?></a>
        <span class="text-body-secondary">od kroku <?= (int)$q['step_index'] + 1 ?></span>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="cancel_wait"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><input type="hidden" name="queue_id" value="<?= (int)$q['id'] ?>"><button class="btn btn-link btn-sm p-0">Anuluj</button></form></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if (!$history): ?><p class="small text-body-secondary mb-0">Przepływ jeszcze nie działał.</p><?php else: ?>
    <ul class="list-unstyled small mb-0">
      <?php foreach ($history as $l): ?>
      <li class="py-1 border-bottom"><span class="d-inline-block" style="width:8.5rem"><?= h($fmt($l['created_at'])) ?></span>
        <a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$l['contact_id'] ?>"><?= h($l['imie_nazwisko'] ?? '#' . $l['contact_id']) ?></a>
        <span class="flw-res-<?= $l['status'] === 'error' ? 'error' : 'ok' ?>"> · <?= $l['status'] === 'error' ? 'błąd' : h($l['status'] === 'ok' ? 'wykonano' : $l['status']) ?></span>
        <?php if ($l['detail'] !== ''): ?><div class="text-body-secondary"><?= h($l['detail']) ?></div><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
</section>

<div class="d-flex gap-2 mb-4">
  <form method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="duplicate"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><button class="btn btn-crm-outline btn-sm">Kopiuj przepływ</button></form>
  <form method="post" onsubmit="return confirm('Usunąć przepływ i kroki czekające na swój czas?')"><?= csrf_field() ?><input type="hidden" name="_op" value="delete"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><button class="btn btn-outline-danger btn-sm">Usuń przepływ</button></form>
</div>
<?php endif; ?>

<script>
(function () {
  const O = <?= json_encode($opts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS) ?>;
  let steps = <?= json_encode(crm_flow_steps($edit), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS) ?>;
  let insertAt = null;
  const box = document.getElementById('flwSteps'), hint = document.getElementById('flwPalHint');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const sel = (key, val, map, empty) => `<select class="form-select form-select-sm" data-k="${key}">${empty !== undefined ? `<option value="">${esc(empty)}</option>` : ''}${Object.entries(map).map(([k, l]) => `<option value="${esc(k)}"${String(val) === String(k) ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
  const inp = (key, val, attrs = '') => `<input class="form-control form-control-sm" data-k="${key}" value="${esc(val)}" ${attrs}>`;
  const who = (key, val) => sel(key, val, Object.assign({owner: 'Opiekun kontaktu'}, O.users));
  const DEF = {if: {field: 'status', op: 'eq', value: ''}, wait: {days: 1, hours: 0}, send_email_template: {template_id: ''}, add_tag: {tag: ''}, remove_tag: {tag: ''},
    add_group: {group_id: ''}, remove_group: {group_id: ''}, change_contact_status: {status: ''}, set_owner: {user_id: ''},
    create_task: {title: 'Zadanie: {imie_nazwisko}', due_days: 2, owner: 'owner'}, add_note: {body: ''}, notify_user: {user: 'owner', title: 'Przepływ: {imie_nazwisko}'}, stop: {}};

  function fields(s) {
    switch (s.type) {
      case 'if': {
        const f = O.fields[s.field] || ['', 'text'], kind = f[1];
        let v = '';
        if (!['empty', 'not_empty'].includes(s.op) && kind !== 'none') {
          v = kind === 'status' ? sel('value', s.value, O.statuses) : kind === 'type' ? sel('value', s.value, O.types)
            : kind === 'group' ? sel('value', s.value, O.groups) : kind === 'user' ? sel('value', s.value, O.users)
            : inp('value', s.value, s.field === 'tag' ? 'list="flwTags"' : '');
          v = `<label>Wartość${v}</label>`;
        }
        return `<label>Pole${sel('field', s.field, Object.fromEntries(Object.entries(O.fields).map(([k, x]) => [k, x[0]])))}</label><label>Warunek${sel('op', s.op, O.ops)}</label>${v}<p class="wide small text-body-secondary mb-0">Gdy warunek nie jest spełniony, przepływ kończy się dla tego kontaktu.</p>`;
      }
      case 'wait': return `<label>Dni${inp('days', s.days, 'type="number" min="0" max="365"')}</label><label>Godziny${inp('hours', s.hours, 'type="number" min="0" max="23"')}</label>`;
      case 'send_email_template': return `<label class="wide">Szablon e-maila${sel('template_id', s.template_id, O.templates, '— wybierz szablon —')}</label><p class="wide small text-body-secondary mb-0">Pomija kontakty bez e-maila i wypisane z wysyłek.</p>`;
      case 'add_tag': case 'remove_tag': return `<label class="wide">Tag${inp('tag', s.tag, 'list="flwTags"')}</label>`;
      case 'add_group': case 'remove_group': return `<label class="wide">Grupa${sel('group_id', s.group_id, O.groups, '— wybierz grupę —')}</label>`;
      case 'change_contact_status': return `<label class="wide">Nowy status${sel('status', s.status, O.statuses, '— wybierz —')}</label>`;
      case 'set_owner': return `<label class="wide">Opiekun${sel('user_id', s.user_id, O.users, '— wybierz —')}</label>`;
      case 'create_task': return `<label class="wide">Tytuł${inp('title', s.title)}</label><label>Termin za (dni)${inp('due_days', s.due_days, 'type="number" min="0" max="365"')}</label><label>Kto ma zrobić${who('owner', s.owner)}</label>`;
      case 'add_note': return `<label class="wide">Treść notatki<textarea class="form-control form-control-sm" rows="2" data-k="body">${esc(s.body)}</textarea></label>`;
      case 'notify_user': return `<label>Komu${who('user', s.user)}</label><label class="wide">Treść${inp('title', s.title)}</label>`;
    }
    return '<p class="wide small text-body-secondary mb-0">Przepływ kończy się w tym miejscu.</p>';
  }
  const join = i => `<div class="flw-join${insertAt === i ? ' is-target' : ''}"><button type="button" data-ins="${i}" aria-label="Wstaw krok w tym miejscu" aria-pressed="${insertAt === i}"><i class="bi bi-plus" aria-hidden="true"></i></button></div>`;
  function render() {
    let h = join(0);
    steps.forEach((s, i) => {
      const [l, ic, c] = O.steps[s.type] || [s.type, 'bi-dot', '#6B7280'];
      h += `<div class="flw-node" style="--c:${c}" data-i="${i}">
        <div class="flw-node__head"><i class="bi ${ic} k" aria-hidden="true"></i><div class="flw-node__title"><b>Krok ${i + 1}</b>${esc(l)}</div>
          <div class="flw-node__acts">
            <button type="button" data-act="up" aria-label="Przesuń krok ${i + 1} wyżej"${i ? '' : ' disabled'}><i class="bi bi-arrow-up" aria-hidden="true"></i></button>
            <button type="button" data-act="down" aria-label="Przesuń krok ${i + 1} niżej"${i < steps.length - 1 ? '' : ' disabled'}><i class="bi bi-arrow-down" aria-hidden="true"></i></button>
            <button type="button" data-act="copy" aria-label="Skopiuj krok ${i + 1}"><i class="bi bi-copy" aria-hidden="true"></i></button>
            <button type="button" data-act="del" aria-label="Usuń krok ${i + 1}"><i class="bi bi-trash3" aria-hidden="true"></i></button>
          </div></div>
        <div class="flw-node__body">${fields(s)}</div></div>` + join(i + 1);
    });
    if (!steps.length) h += '<p class="text-center small text-body-secondary my-2">Dodaj pierwszy krok z panelu obok.</p>';
    box.innerHTML = h;
    hint.textContent = insertAt === null ? 'Krok trafi na koniec. Kliknij „+” między krokami, żeby wstawić go w środku.' : 'Krok trafi w zaznaczone miejsce (przed krokiem ' + (insertAt + 1) + ').';
  }
  box.addEventListener('input', e => {
    const k = e.target.dataset.k, n = e.target.closest('.flw-node'); if (!k || !n) return;
    steps[+n.dataset.i][k] = e.target.value;
  });
  box.addEventListener('change', e => {
    const k = e.target.dataset.k, n = e.target.closest('.flw-node'); if (!k || !n) return;
    steps[+n.dataset.i][k] = e.target.value;
    if (k === 'field' || k === 'op') { if (k === 'field') steps[+n.dataset.i].value = ''; render(); }
  });
  box.addEventListener('click', e => {
    const ins = e.target.closest('[data-ins]');
    if (ins) { const v = +ins.dataset.ins; insertAt = insertAt === v ? null : v; render(); document.querySelector('.flw-palette button')?.focus(); return; }
    const b = e.target.closest('[data-act]'); if (!b) return;
    const i = +b.closest('.flw-node').dataset.i, a = b.dataset.act;
    if (a === 'up' && i) [steps[i - 1], steps[i]] = [steps[i], steps[i - 1]];
    if (a === 'down' && i < steps.length - 1) [steps[i + 1], steps[i]] = [steps[i], steps[i + 1]];
    if (a === 'copy') steps.splice(i + 1, 0, JSON.parse(JSON.stringify(steps[i])));
    if (a === 'del') steps.splice(i, 1);
    render();
  });
  document.querySelectorAll('[data-add]').forEach(b => b.addEventListener('click', () => {
    const s = Object.assign({type: b.dataset.add}, JSON.parse(JSON.stringify(DEF[b.dataset.add] || {})));
    const at = insertAt === null ? steps.length : insertAt;
    steps.splice(at, 0, s); insertAt = null; render();
    box.querySelector(`.flw-node[data-i="${at}"] input, .flw-node[data-i="${at}"] select, .flw-node[data-i="${at}"] textarea`)?.focus();
  }));
  // Pola wyzwalacza zależne od zdarzenia (nieużywane pola wyłączone, żeby nie trafiły do zapisu)
  const ev = document.getElementById('flwEvent');
  function evFields() {
    document.querySelectorAll('[data-ev]').forEach(l => {
      const on = l.dataset.ev === '*' ? ev.value !== 'manual' : l.dataset.ev === ev.value;
      l.hidden = !on; l.querySelectorAll('input,select').forEach(x => x.disabled = !on);
    });
  }
  ev.addEventListener('change', evFields); evFields();
  document.getElementById('flwForm').addEventListener('submit', () => { document.getElementById('flwJson').value = JSON.stringify(steps); });
  let dirty = false; box.addEventListener('input', () => dirty = true);
  render();

  // ── Sprawdź / uruchom ──
  const q = document.getElementById('flwContactQ'); if (!q) return;
  const dl = document.getElementById('flwContacts'), out = document.getElementById('flwOut');
  let found = [], t;
  q.addEventListener('input', () => { clearTimeout(t); t = setTimeout(() => {
    fetch('?ajax=contacts&q=' + encodeURIComponent(q.value), {credentials: 'same-origin'}).then(r => r.json()).then(r => {
      found = r.items || []; dl.innerHTML = found.map(c => `<option value="${esc(c.name)}${c.email ? ' — ' + esc(c.email) : ''}">`).join('');
    });
  }, 250); });
  const pick = () => { const v = q.value; const c = found.find(c => v === c.name + (c.email ? ' — ' + c.email : '')) || (found.length === 1 ? found[0] : null); return c ? c.id : 0; };
  const RES = {ok: 'wykonano', dry: 'zostałoby wykonane', stop: 'koniec', wait: 'odczekanie', error: 'błąd'};
  document.querySelectorAll('[data-run]').forEach(b => b.addEventListener('click', () => {
    const op = b.dataset.run, fd = new FormData();
    fd.append('_csrf', '<?= h(csrf_token()) ?>'); fd.append('_op', op); fd.append('id', '<?= (int)$edit['id'] ?>');
    if (op === 'run_group') {
      const g = document.getElementById('flwGroup'); if (!confirm('Uruchomić przepływ dla wszystkich kontaktów z grupy „' + g.options[g.selectedIndex].text + '”?')) return;
      fd.append('group_id', g.value);
    } else {
      const id = pick(); if (!id) { out.textContent = 'Wybierz kontakt z podpowiedzi.'; q.focus(); return; }
      if (op === 'run_contact' && !confirm('Uruchomić przepływ naprawdę dla tego kontaktu?')) return;
      fd.append('contact_id', id);
    }
    out.textContent = 'Pracuję…'; b.disabled = true;
    fetch('', {method: 'POST', body: fd, credentials: 'same-origin'}).then(r => r.json()).then(r => {
      if (!r.ok) { out.textContent = r.error || 'Nie udało się.'; return; }
      if (r.message) { out.textContent = r.message; return; }
      out.innerHTML = (dirty ? '<p class="text-warning-emphasis mb-1">Masz niezapisane zmiany — wynik dotyczy zapisanej wersji.</p>' : '') +
        '<ol class="mb-0 ps-3">' + (r.log || []).map(l => `<li><span class="flw-res-${l.result}">${RES[l.result] || l.result}</span> — ${esc(l.label)}${l.detail ? ' <span class="text-body-secondary">(' + esc(l.detail) + ')</span>' : ''}</li>`).join('') + '</ol>' +
        (!(r.log || []).length ? 'Przepływ nie ma kroków.' : '');
    }).catch(() => out.textContent = 'Błąd połączenia.').finally(() => b.disabled = false);
  }));
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/_nav_end.php'; ?>
<?php include __DIR__ . '/../includes/footer_crm.php'; ?>
