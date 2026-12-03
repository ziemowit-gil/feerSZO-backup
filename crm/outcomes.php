<?php
/**
 * crm/outcomes.php — Efekty: wskaźniki rezultatu działań i pomiary uczestników.
 *
 * Lista wskaźników z postępem do celu; widok wskaźnika: liczby (przed / po / zmiana / poprawa),
 * pasek postępu, zbiorcze wpisywanie wyników uczestników (przed i po), eksport CSV; formularz wskaźnika.
 * Pojedyncze pomiary można też dopisywać z karty kontaktu (zakładka Zaangażowanie).
 * Silnik: includes/crm_outcomes.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/includes/crm_perms.php';
require_once dirname(__DIR__) . '/includes/crm_outcomes.php';

require_login();
crm_require('contacts', 'read');
crm_outcomes_migrate();
$PAGE_TITLE = 'Efekty — wskaźniki rezultatu';
$self = APP_URL . '/crm/outcomes.php';
$uid  = (int)(current_user()['id'] ?? 0);
$can_write = crm_can('contacts', 'write');

$actions = [];
try { $actions = array_column(db_all("SELECT id, nazwa FROM actions ORDER BY nazwa"), 'nazwa', 'id'); } catch (\Throwable $e) {}
$groups = array_column(db_all("SELECT id, name FROM crm_groups ORDER BY name"), 'name', 'id');
$num = fn($v) => ($v = trim(str_replace([' ', ','], ['', '.'], (string)$v))) === '' || !is_numeric($v) ? null : (float)$v;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$can_write) { flash_set('danger', 'Brak uprawnień do zapisu.'); header('Location: ' . $self); exit; }
    $op = (string)($_POST['_op'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($op === 'save') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 200);
        if ($name === '') { flash_set('danger', 'Podaj nazwę wskaźnika.'); header('Location: ' . $self . '?edit=' . $id); exit; }
        $d = [
            'name' => $name, 'description' => mb_substr(trim((string)($_POST['description'] ?? '')), 0, 2000),
            'unit' => mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 30),
            'direction' => ($_POST['direction'] ?? '') === 'down' ? 'down' : 'up',
            'scale_min' => $num($_POST['scale_min'] ?? ''), 'scale_max' => $num($_POST['scale_max'] ?? ''),
            'baseline' => $num($_POST['baseline'] ?? ''), 'target' => $num($_POST['target'] ?? ''),
            'target_type' => isset(CRM_OUTCOME_TARGET_TYPES[$_POST['target_type'] ?? '']) ? $_POST['target_type'] : 'avg',
            'threshold' => $num($_POST['threshold'] ?? ''),
            'action_id' => isset($actions[(int)($_POST['action_id'] ?? 0)]) ? (int)$_POST['action_id'] : null,
            'group_id' => isset($groups[(int)($_POST['group_id'] ?? 0)]) ? (int)$_POST['group_id'] : null,
            'is_active' => !empty($_POST['is_active']) ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($d['target_type'] !== 'avg' && $d['threshold'] === null) { flash_set('danger', 'Przy odsetku i liczbie uczestników podaj próg wyniku.'); header('Location: ' . $self . '?edit=' . $id); exit; }
        if ($id && crm_outcome_get($id)) {
            $sets = implode(',', array_map(fn($k) => "$k=?", array_keys($d)));
            db()->prepare("UPDATE crm_outcome_indicators SET $sets WHERE id=?")->execute([...array_values($d), $id]);
        } else {
            $id = (int)db_insert('crm_outcome_indicators', $d + ['created_by' => $uid ?: null, 'created_at' => date('Y-m-d H:i:s')]);
        }
        flash_set('success', 'Zapisano wskaźnik.');
        header('Location: ' . $self . '?id=' . $id); exit;
    }
    if ($op === 'delete' && $id) {
        db()->prepare("DELETE FROM crm_outcome_measures WHERE indicator_id=?")->execute([$id]);
        db()->prepare("DELETE FROM crm_outcome_indicators WHERE id=?")->execute([$id]);
        flash_set('success', 'Usunięto wskaźnik i jego pomiary.');
        header('Location: ' . $self); exit;
    }
    if ($op === 'bulk' && ($ind = crm_outcome_get($id))) {
        $date = (string)($_POST['measured_at'] ?? date('Y-m-d'));
        $n = 0;
        foreach (['przed', 'po'] as $ph) foreach ((array)($_POST['v_' . $ph] ?? []) as $cid => $v) {
            $val = $num($v);
            if ($val === null) continue;
            if ($ind['scale_min'] !== null && $val < (float)$ind['scale_min'] || $ind['scale_max'] !== null && $val > (float)$ind['scale_max']) continue;
            $old = crm_outcome_latest($id)[(int)$cid][$ph]['value'] ?? null;
            if ($old !== null && abs($old - $val) < 0.00001) continue; // bez zmian — nie dublujemy pomiaru
            crm_outcome_save_measure($id, (int)$cid, $ph, $val, $date, '', $uid);
            $n++;
        }
        if (!empty($_POST['add_contact']) && ($ac = (int)$_POST['add_contact'])) {
            // Dopisanie uczestnika spoza działania/grupy: od razu pomiar „przed”, jeśli podano
            $av = $num($_POST['add_value'] ?? '');
            if ($av !== null) { crm_outcome_save_measure($id, $ac, (string)($_POST['add_phase'] ?? 'przed'), $av, $date, '', $uid); $n++; }
        }
        flash_set('success', $n ? 'Zapisano pomiary: ' . $n . '.' : 'Nic nie zmieniono.');
        header('Location: ' . $self . '?id=' . $id . '#wyniki'); exit;
    }
    if ($op === 'measure') { // z karty kontaktu
        $cid = (int)($_POST['contact_id'] ?? 0);
        $ind = crm_outcome_get($id); $val = $num($_POST['value'] ?? '');
        if ($ind && $cid && $val !== null && crm_can_access_contact($cid)) {
            crm_outcome_save_measure($id, $cid, (string)($_POST['phase'] ?? 'po'), $val, (string)($_POST['measured_at'] ?? ''), trim((string)($_POST['note'] ?? '')), $uid);
            flash_set('success', 'Zapisano pomiar „' . $ind['name'] . '”.');
        } else flash_set('danger', 'Wybierz wskaźnik i wpisz wynik.');
        header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $cid . '#cv-tab-engage'); exit;
    }
    if ($op === 'del_measure') {
        $m = db_one("SELECT * FROM crm_outcome_measures WHERE id=?", [(int)($_POST['measure_id'] ?? 0)]);
        if ($m) db()->prepare("DELETE FROM crm_outcome_measures WHERE id=?")->execute([(int)$m['id']]);
        header('Location: ' . (($_POST['back'] ?? '') === 'contact' && $m ? APP_URL . '/crm/contact/view.php?id=' . (int)$m['contact_id'] . '#cv-tab-engage' : $self . '?id=' . (int)($m['indicator_id'] ?? 0) . '#wyniki')); exit;
    }
    header('Location: ' . $self); exit;
}

// ── Eksport CSV ──────────────────────────────────────────────────────────────
if (isset($_GET['csv']) && ($ind = crm_outcome_get((int)$_GET['csv']))) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="wskaznik-' . (int)$ind['id'] . '-' . date('Ymd') . '.csv"');
    $f = fopen('php://output', 'w'); fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, ['Uczestnik', 'Przed', 'Data przed', 'W trakcie', 'Po', 'Data po', 'Zmiana', 'Osiąga próg'], ';');
    $lat = crm_outcome_latest((int)$ind['id']);
    foreach (crm_outcome_participants($ind) as $cid => $nm) {
        $p = $lat[$cid] ?? [];
        $b = $p['przed']['value'] ?? null; $a = $p['po']['value'] ?? null;
        fputcsv($f, [$nm, $b, $p['przed']['measured_at'] ?? '', $p['w_trakcie']['value'] ?? '', $a, $p['po']['measured_at'] ?? '',
            $b !== null && $a !== null ? $a - $b : '', $a !== null ? (crm_outcome_meets($ind, $a) ? 'tak' : 'nie') : ''], ';');
    }
    exit;
}

$view = isset($_GET['id']) ? crm_outcome_get((int)$_GET['id']) : null;
$edit = isset($_GET['edit']) ? (crm_outcome_get((int)$_GET['edit']) ?: ['id' => 0]) : (isset($_GET['new']) ? ['id' => 0] : null);
if ($edit !== null && !$can_write) $edit = null;
$edit = $edit === null ? null : $edit + ['name' => '', 'description' => '', 'unit' => 'pkt', 'direction' => 'up', 'scale_min' => 1, 'scale_max' => 5,
    'baseline' => null, 'target' => null, 'target_type' => 'avg', 'threshold' => null, 'action_id' => null, 'group_id' => null, 'is_active' => 1];
$list = (!$view && $edit === null) ? db_all("SELECT * FROM crm_outcome_indicators ORDER BY is_active DESC, name") : [];
$fmtv = fn($v) => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ',');

include __DIR__ . '/includes/header_crm.php';
?>
<style>
.oc-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 1rem; }
.oc-card { background: #fff; border: 1px solid #E5E7EB; border-radius: 12px; padding: 1rem 1.1rem; display: flex; flex-direction: column; gap: .4rem; }
.oc-card h2 { font-size: 1rem; margin: 0; }
.oc-meta { font-size: .8rem; color: #4B5563; }
.oc-bar { height: 10px; background: #E5E7EB; border-radius: 99px; overflow: hidden; }
.oc-bar > span { display: block; height: 100%; background: #1E6DFF; border-radius: 99px; }
.oc-bar.is-done > span { background: #047857; }
.oc-big { font-size: 1.6rem; font-weight: 600; line-height: 1.1; }
.oc-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .75rem; }
.oc-tile { background: #fff; border: 1px solid #E5E7EB; border-radius: 10px; padding: .7rem .85rem; }
.oc-tile b { display: block; font-size: 1.3rem; font-weight: 600; }
.oc-tile span { font-size: .78rem; color: #4B5563; }
.oc-tbl input { max-width: 7rem; }
.oc-up { color: #047857; } .oc-down { color: #B91C1C; }
</style>

<?php if ($edit !== null): $e = $edit; ?>
<nav aria-label="breadcrumb" class="mb-2"><ol class="breadcrumb small mb-0"><li class="breadcrumb-item"><a href="<?= $self ?>">Efekty</a></li><li class="breadcrumb-item active"><?= $e['id'] ? 'Edycja wskaźnika' : 'Nowy wskaźnik' ?></li></ol></nav>
<h1 class="h4 mb-3"><?= $e['id'] ? 'Edytuj wskaźnik' : 'Nowy wskaźnik rezultatu' ?></h1>
<form method="post" class="card mb-4" style="max-width:820px"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="_op" value="save"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
  <div class="mb-3"><label class="form-label fw-semibold" for="oc_name">Nazwa wskaźnika</label>
    <input class="form-control" id="oc_name" name="name" required maxlength="200" value="<?= h($e['name']) ?>" placeholder="np. Samodzielność w korzystaniu z komputera"></div>
  <div class="mb-3"><label class="form-label" for="oc_desc">Jak mierzymy</label>
    <textarea class="form-control" id="oc_desc" name="description" rows="2" placeholder="np. Ankieta samooceny na początku i na końcu kursu, skala 1–5"><?= h($e['description']) ?></textarea></div>
  <div class="row g-3 mb-3">
    <div class="col-sm-3"><label class="form-label" for="oc_unit">Jednostka</label><input class="form-control" id="oc_unit" name="unit" maxlength="30" value="<?= h($e['unit']) ?>"></div>
    <div class="col-sm-3"><label class="form-label" for="oc_min">Skala od</label><input class="form-control" id="oc_min" name="scale_min" inputmode="decimal" value="<?= h($fmtv($e['scale_min'])) ?>"></div>
    <div class="col-sm-3"><label class="form-label" for="oc_max">Skala do</label><input class="form-control" id="oc_max" name="scale_max" inputmode="decimal" value="<?= h($fmtv($e['scale_max'])) ?>"></div>
    <div class="col-sm-3"><label class="form-label" for="oc_dir">Lepiej, gdy</label>
      <select class="form-select" id="oc_dir" name="direction"><option value="up"<?= $e['direction'] === 'up' ? ' selected' : '' ?>>wynik rośnie</option><option value="down"<?= $e['direction'] === 'down' ? ' selected' : '' ?>>wynik maleje</option></select></div>
  </div>
  <fieldset class="border rounded p-3 mb-3"><legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">Cel</legend>
    <div class="row g-3">
      <div class="col-sm-5"><label class="form-label" for="oc_tt">Liczymy</label>
        <select class="form-select" id="oc_tt" name="target_type"><?php foreach (CRM_OUTCOME_TARGET_TYPES as $k => $l): ?><option value="<?= h($k) ?>"<?= $e['target_type'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-2" id="oc_thr_w"><label class="form-label" for="oc_thr">Próg wyniku</label><input class="form-control" id="oc_thr" name="threshold" inputmode="decimal" value="<?= h($fmtv($e['threshold'])) ?>"></div>
      <div class="col-sm-2"><label class="form-label" for="oc_base">Wartość bazowa</label><input class="form-control" id="oc_base" name="baseline" inputmode="decimal" value="<?= h($fmtv($e['baseline'])) ?>"></div>
      <div class="col-sm-3"><label class="form-label" for="oc_tgt">Wartość docelowa</label><input class="form-control" id="oc_tgt" name="target" inputmode="decimal" value="<?= h($fmtv($e['target'])) ?>"></div>
    </div>
    <p class="form-text mb-0">Przykład: „Odsetek uczestników z progiem”, próg 4, cel 70 — znaczy: 70% uczestników kończy z wynikiem co najmniej 4. Postęp liczymy od wartości bazowej do docelowej.</p>
  </fieldset>
  <div class="row g-3 mb-3">
    <div class="col-sm-6"><label class="form-label" for="oc_act">Uczestnicy działania</label>
      <select class="form-select" id="oc_act" name="action_id"><option value="">—</option><?php foreach ($actions as $k => $l): ?><option value="<?= (int)$k ?>"<?= (int)$e['action_id'] === (int)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-sm-6"><label class="form-label" for="oc_grp">albo grupy CRM</label>
      <select class="form-select" id="oc_grp" name="group_id"><option value="">—</option><?php foreach ($groups as $k => $l): ?><option value="<?= (int)$k ?>"<?= (int)$e['group_id'] === (int)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="oc_on" name="is_active" value="1"<?= $e['is_active'] ? ' checked' : '' ?>><label class="form-check-label" for="oc_on">Wskaźnik w użyciu</label></div>
  <div class="d-flex gap-2"><button class="btn btn-crm-primary">Zapisz</button><a class="btn btn-crm-outline" href="<?= $self . ($e['id'] ? '?id=' . (int)$e['id'] : '') ?>">Anuluj</a></div>
</div></form>
<?php if ($e['id']): ?>
<form method="post" class="mb-4" onsubmit="return confirm('Usunąć wskaźnik razem ze wszystkimi pomiarami?')"><?= csrf_field() ?><input type="hidden" name="_op" value="delete"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
  <button class="btn btn-outline-danger btn-sm">Usuń wskaźnik</button></form>
<?php endif; ?>
<script>
(function () { const t = document.getElementById('oc_tt'), w = document.getElementById('oc_thr_w');
  const s = () => { w.hidden = t.value === 'avg'; }; t.addEventListener('change', s); s(); })();
</script>

<?php elseif ($view): $st = crm_outcome_stats($view); $lat = crm_outcome_latest((int)$view['id']); $parts = crm_outcome_participants($view); ?>
<nav aria-label="breadcrumb" class="mb-2"><ol class="breadcrumb small mb-0"><li class="breadcrumb-item"><a href="<?= $self ?>">Efekty</a></li><li class="breadcrumb-item active"><?= h($view['name']) ?></li></ol></nav>
<div class="d-flex flex-wrap align-items-start gap-2 mb-3">
  <div class="flex-grow-1"><h1 class="h4 mb-1"><?= h($view['name']) ?></h1>
    <div class="oc-meta"><?= h($view['description']) ?></div>
    <div class="oc-meta">Uczestnicy: <?= $view['action_id'] ? 'działanie „' . h($actions[(int)$view['action_id']] ?? '#' . $view['action_id']) . '”' : '' ?><?= $view['action_id'] && $view['group_id'] ? ' i ' : '' ?><?= $view['group_id'] ? 'grupa „' . h($groups[(int)$view['group_id']] ?? '#' . $view['group_id']) . '”' : '' ?><?= !$view['action_id'] && !$view['group_id'] ? 'osoby z pomiarami' : '' ?></div></div>
  <a class="btn btn-crm-outline btn-sm" href="?csv=<?= (int)$view['id'] ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>CSV</a>
  <?php if ($can_write): ?><a class="btn btn-crm-outline btn-sm" href="?edit=<?= (int)$view['id'] ?>"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edytuj</a><?php endif; ?>
</div>

<section class="card mb-3"><div class="card-body">
  <div class="d-flex flex-wrap align-items-end gap-3 mb-2">
    <div><div class="oc-meta">Teraz</div><div class="oc-big"><?= h(crm_outcome_current_label($view, $st)) ?></div></div>
    <div class="oc-meta">cel: <?= h(crm_outcome_target_label($view)) ?><?= $view['baseline'] !== null ? ' · wartość bazowa ' . h(crm_outcome_num((float)$view['baseline'])) : '' ?></div>
  </div>
  <?php if ($st['progress'] !== null): $pg = (float)$st['progress']; ?>
  <div class="oc-bar<?= $pg >= 100 ? ' is-done' : '' ?>" role="progressbar" aria-valuenow="<?= (int)round($pg) ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Postęp do celu"><span style="width:<?= min(100, $pg) ?>%"></span></div>
  <div class="oc-meta mt-1"><?= crm_outcome_num($pg, 0) ?>% drogi do celu<?= $pg >= 100 ? ' — cel osiągnięty' : '' ?></div>
  <?php endif; ?>
</div></section>

<div class="oc-tiles mb-3">
  <div class="oc-tile"><b><?= $st['participants'] ?></b><span>uczestników</span></div>
  <div class="oc-tile"><b><?= $st['n_before'] ?> / <?= $st['n_after'] ?></b><span>pomiary przed / po</span></div>
  <div class="oc-tile"><b><?= crm_outcome_num($st['avg_before']) ?> → <?= crm_outcome_num($st['avg_after']) ?></b><span>średnio przed → po</span></div>
  <div class="oc-tile"><b class="<?= $st['avg_change'] === null ? '' : (($view['direction'] === 'down' ? -$st['avg_change'] : $st['avg_change']) >= 0 ? 'oc-up' : 'oc-down') ?>"><?= $st['avg_change'] === null ? '—' : ($st['avg_change'] > 0 ? '+' : '') . crm_outcome_num($st['avg_change']) ?></b><span>średnia zmiana (<?= $st['n_paired'] ?> os. z oboma pomiarami)</span></div>
  <div class="oc-tile"><b><?= $st['n_paired'] ? crm_outcome_num($st['improved'] / $st['n_paired'] * 100, 0) . '%' : '—' ?></b><span>poprawiło wynik</span></div>
  <?php if ($view['threshold'] !== null): ?><div class="oc-tile"><b><?= $st['meets'] ?></b><span>z wynikiem „po” <?= $view['direction'] === 'down' ? '≤' : '≥' ?> <?= h(crm_outcome_num((float)$view['threshold'])) ?></span></div><?php endif; ?>
</div>

<section class="card mb-4" id="wyniki" aria-labelledby="oc_res_h"><div class="card-body">
  <h2 class="h6" id="oc_res_h">Wyniki uczestników</h2>
  <?php if (!$parts): ?><p class="small text-body-secondary">Brak uczestników. Powiąż wskaźnik z działaniem albo grupą albo dopisz osobę poniżej.</p><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="_op" value="bulk"><input type="hidden" name="id" value="<?= (int)$view['id'] ?>">
    <?php if ($parts): ?>
    <div class="table-responsive"><table class="table table-sm align-middle oc-tbl">
      <caption class="visually-hidden">Wyniki przed i po dla każdego uczestnika</caption>
      <thead><tr><th scope="col">Uczestnik</th><th scope="col">Przed</th><th scope="col">W trakcie</th><th scope="col">Po</th><th scope="col">Zmiana</th></tr></thead>
      <tbody>
      <?php foreach ($parts as $cid => $nm): $p = $lat[$cid] ?? []; $b = $p['przed']['value'] ?? null; $a = $p['po']['value'] ?? null; ?>
        <tr><th scope="row" class="fw-normal"><a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$cid ?>#cv-tab-engage"><?= h($nm) ?></a></th>
          <td><?php if ($can_write): ?><input class="form-control form-control-sm" name="v_przed[<?= (int)$cid ?>]" inputmode="decimal" value="<?= h($fmtv($b)) ?>" aria-label="Przed — <?= h($nm) ?>"><?php else: ?><?= h($fmtv($b)) ?><?php endif; ?></td>
          <td class="small"><?= h($fmtv($p['w_trakcie']['value'] ?? null)) ?: '—' ?></td>
          <td><?php if ($can_write): ?><input class="form-control form-control-sm" name="v_po[<?= (int)$cid ?>]" inputmode="decimal" value="<?= h($fmtv($a)) ?>" aria-label="Po — <?= h($nm) ?>"><?php else: ?><?= h($fmtv($a)) ?><?php endif; ?></td>
          <td class="small"><?php if ($b !== null && $a !== null): $d = $a - $b; $good = $view['direction'] === 'down' ? $d < 0 : $d > 0; ?><span class="<?= $d == 0.0 ? '' : ($good ? 'oc-up' : 'oc-down') ?>"><?= ($d > 0 ? '+' : '') . h(crm_outcome_num($d)) ?></span><?php else: ?>—<?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
    <?php if ($can_write): ?>
    <div class="d-flex flex-wrap gap-2 align-items-end">
      <label class="small fw-semibold d-flex flex-column">Data pomiaru<input type="date" class="form-control form-control-sm" name="measured_at" value="<?= date('Y-m-d') ?>"></label>
      <button class="btn btn-crm-primary btn-sm">Zapisz wyniki</button>
      <span class="small text-body-secondary">Zmienione pola zapisują się jako nowy pomiar z tą datą<?= $view['scale_min'] !== null || $view['scale_max'] !== null ? '; wyniki spoza skali ' . h($fmtv($view['scale_min'])) . '–' . h($fmtv($view['scale_max'])) . ' są pomijane' : '' ?>.</span>
    </div>
    <?php endif; ?>
  </form>
</div></section>

<?php else: ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <div class="flex-grow-1"><h1 class="h4 mb-0">Efekty — wskaźniki rezultatu</h1>
    <p class="oc-meta mb-0">Co zmienia się u uczestników działań: wynik przed i po, postęp do celu.</p></div>
  <?php if ($can_write): ?><a class="btn btn-crm-primary btn-sm" href="?new=1"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Nowy wskaźnik</a><?php endif; ?>
</div>
<?php if (!$list): ?>
<p class="text-body-secondary">Nie ma jeszcze wskaźników. Zacznij od jednego, np. „Samodzielność w korzystaniu z komputera (1–5)” dla uczestników kursu.</p>
<?php else: ?>
<div class="oc-grid">
  <?php foreach ($list as $i): $st = crm_outcome_stats($i); ?>
  <article class="oc-card">
    <h2><a href="?id=<?= (int)$i['id'] ?>"><?= h($i['name']) ?></a><?= $i['is_active'] ? '' : ' <span class="small text-body-secondary">(nieużywany)</span>' ?></h2>
    <div class="d-flex align-items-baseline gap-2"><span class="oc-big"><?= h(crm_outcome_current_label($i, $st)) ?></span><span class="oc-meta">cel: <?= h(crm_outcome_target_label($i)) ?></span></div>
    <?php if ($st['progress'] !== null): $pg = (float)$st['progress']; ?>
    <div class="oc-bar<?= $pg >= 100 ? ' is-done' : '' ?>" role="progressbar" aria-valuenow="<?= (int)round($pg) ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Postęp: <?= h($i['name']) ?>"><span style="width:<?= min(100, $pg) ?>%"></span></div>
    <?php endif; ?>
    <div class="oc-meta"><?= $st['participants'] ?> uczestników · pomiary przed/po: <?= $st['n_before'] ?>/<?= $st['n_after'] ?><?= $st['avg_change'] !== null ? ' · średnia zmiana ' . ($st['avg_change'] > 0 ? '+' : '') . h(crm_outcome_num($st['avg_change'])) : '' ?></div>
  </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer_crm.php'; ?>
