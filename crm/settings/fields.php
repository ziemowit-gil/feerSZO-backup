<?php
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_computed_fields.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
if (!can_write('crm_ustawienia') && !is_admin()) {
    flash_set('danger', 'Brak uprawnień do zarządzania polami kontaktów.');
    header('Location: ' . APP_URL . '/crm/dashboard.php');
    exit;
}
crm_migrate();
crm_require('settings', 'write');

$PAGE_TITLE = 'CRM — Pola kontaktów';

$FIELD_TYPES = [
    'text'     => 'Tekst (jeden wiersz)',
    'textarea' => 'Tekst (wiele wierszy)',
    'number'   => 'Liczba',
    'date'     => 'Data',
    'select'   => 'Lista wyboru',
    'url'      => 'URL / Link',
    'email'    => 'Adres e-mail',
    'checkbox' => 'Checkbox (tak/nie)',
    'rollup'   => 'Podsumowanie (z powiązanych rekordów)',
    'formula'  => 'Wyliczane (formuła)',
];
$COMPUTED_FORMATS = ['' => 'Liczba', 'int' => 'Liczba całkowita', 'money' => 'Kwota (zł)', 'percent' => 'Procent', 'days' => 'Liczba dni', 'bool' => 'Tak / nie'];

$APPLIES_TO = [
    'both'        => 'Wszystkie kontakty',
    'osoba'       => 'Tylko osoby',
    'organizacja' => 'Tylko organizacje',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = $_POST['_op'] ?? '';

    if ($op === 'save') {
        $id    = (int)($_POST['id'] ?? 0);
        $label = trim($_POST['label'] ?? '');
        if ($label === '') {
            flash_set('danger', 'Nazwa pola jest wymagana.');
            header('Location: ' . APP_URL . '/crm/settings/fields.php' . ($id ? "?edit=$id" : '?new=1'));
            exit;
        }
        $raw_opts = trim($_POST['options_raw'] ?? '');
        $options_json = '';
        if (($_POST['field_type'] ?? '') === 'select' && $raw_opts !== '') {
            $opts = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $raw_opts))));
            $options_json = json_encode($opts, JSON_UNESCAPED_UNICODE);
        }
        // Pola wyliczane: konfiguracja podsumowania / formuły w options (JSON)
        if (($_POST['field_type'] ?? '') === 'rollup') {
            $options_json = json_encode([
                'source' => array_key_exists($_POST['r_source'] ?? '', CRM_ROLLUP_SOURCES) ? $_POST['r_source'] : 'donations',
                'agg'    => array_key_exists($_POST['r_agg'] ?? '', CRM_ROLLUP_AGGS) ? $_POST['r_agg'] : 'count',
                'field'  => preg_replace('/[^a-z_]/', '', (string)($_POST['r_field'] ?? '')),
                'status' => mb_substr(trim((string)($_POST['r_status'] ?? '')), 0, 200),
                'days'   => max(0, (int)($_POST['r_days'] ?? 0)),
                'format' => array_key_exists($_POST['c_format'] ?? '', $COMPUTED_FORMATS) ? $_POST['c_format'] : '',
            ], JSON_UNESCAPED_UNICODE);
        } elseif (($_POST['field_type'] ?? '') === 'formula') {
            $expr = trim((string)($_POST['f_expr'] ?? ''));
            try { crm_formula_tokens($expr); } catch (\Throwable $e) {
                flash_set('danger', 'Formuła ma błąd: ' . $e->getMessage());
                header('Location: ' . APP_URL . '/crm/settings/fields.php' . ($id ? "?edit=$id" : '?new=1')); exit;
            }
            $options_json = json_encode(['expr' => mb_substr($expr, 0, 1000),
                'format' => array_key_exists($_POST['c_format'] ?? '', $COMPUTED_FORMATS) ? $_POST['c_format'] : ''], JSON_UNESCAPED_UNICODE);
        }
        CrmManager::saveFieldDef([
            'label'         => $label,
            'field_type'    => $_POST['field_type'] ?? 'text',
            'options'       => $options_json,
            'applies_to'    => $_POST['applies_to'] ?? 'both',
            'sort_order'    => (int)($_POST['sort_order'] ?? 0),
            'is_active'     => isset($_POST['is_active']) ? 1 : 0,
            'group_id'      => (int)($_POST['group_id'] ?? 0) ?: null,
            'visible_roles' => (array)($_POST['visible_roles'] ?? []),
            'edit_roles'    => (array)($_POST['edit_roles'] ?? []),
        ], $id ?: null);
        flash_set('success', $id ? 'Pole zaktualizowane.' : 'Pole dodane.');
        header('Location: ' . APP_URL . '/crm/settings/fields.php');
        exit;
    }

    if ($op === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id) { CrmManager::deleteFieldDef($id); flash_set('success', 'Pole usunięte wraz z wartościami.'); }
        header('Location: ' . APP_URL . '/crm/settings/fields.php');
        exit;
    }

    if ($op === 'toggle') {
        $id  = (int)($_POST['id'] ?? 0);
        $def = CrmManager::getFieldDef($id);
        if ($def) CrmManager::saveFieldDef(array_merge($def, ['is_active' => $def['is_active'] ? 0 : 1]), $id);
        header('Location: ' . APP_URL . '/crm/settings/fields.php');
        exit;
    }
}

$edit_id   = (int)($_GET['edit'] ?? 0);
$show_new  = isset($_GET['new']);
$edit_def  = $edit_id ? CrmManager::getFieldDef($edit_id) : null;
$all_roles = crm_all_roles();

// Filtrowanie wg grupy (link z field_groups.php używa ?group=X)
$filter_group_id  = (int)($_GET['group'] ?? 0);
$filter_group_obj = $filter_group_id ? crm_one("SELECT * FROM crm_field_groups WHERE id=?", [$filter_group_id]) : null;

// Pobierz pola — filtruj wg grupy jeśli podana
if ($filter_group_id) {
    $defs = crm_all(
        "SELECT * FROM crm_contact_field_defs WHERE group_id=? ORDER BY sort_order, id",
        [$filter_group_id]
    );
} else {
    $defs = CrmManager::getFieldDefs('', false);
}

$group_url = $filter_group_id ? '&group=' . $filter_group_id : '';

include __DIR__ . '/../includes/header_crm.php';
require_once __DIR__ . '/_nav.php';
?>

<nav aria-label="Ścieżka nawigacji" class="mb-2">
  <ol class="breadcrumb mb-0" style="font-size:.82rem">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/index.php"><i class="bi bi-diagram-2-fill me-1" style="color:var(--crm-primary)"></i>CRM</a></li>
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/settings/">Ustawienia</a></li>
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/settings/field_groups.php">Grupy pól</a></li>
    <?php if ($filter_group_obj): ?>
    <li class="breadcrumb-item"><span class="text-muted"><?= h($filter_group_obj['label']) ?></span></li>
    <?php endif; ?>
    <li class="breadcrumb-item <?= ($show_new || $edit_def) ? '' : 'active' ?>">
      <?= ($show_new || $edit_def)
        ? '<a href="' . APP_URL . '/crm/settings/fields.php' . ($filter_group_id ? '?group=' . $filter_group_id : '') . '">Pola</a>'
        : 'Pola' ?>
    </li>
    <?php if ($show_new): ?>
    <li class="breadcrumb-item active">Nowe pole</li>
    <?php elseif ($edit_def): ?>
    <li class="breadcrumb-item active">Edycja</li>
    <?php endif; ?>
  </ol>
</nav>

<div class="crm-object-header shadow-sm mb-3">
  <div class="crm-object-icon"><i class="bi bi-layout-text-sidebar-reverse"></i></div>
  <div>
    <h1 class="crm-object-title">
      <?= $filter_group_obj ? 'Pola grupy: ' . h($filter_group_obj['label']) : 'Pola niestandardowe' ?>
    </h1>
    <div class="crm-object-count"><?= count($defs) ?> <?= $filter_group_obj ? 'pól w tej grupie' : 'zdefiniowanych pól' ?></div>
  </div>
  <div class="crm-object-actions d-flex gap-2 flex-wrap">
    <?php if (!$show_new && !$edit_def): ?>
    <a href="?new=1<?= $group_url ?>" class="btn btn-sm btn-crm-primary">
      <i class="bi bi-plus-lg me-1"></i>Dodaj pole
    </a>
    <?php endif; ?>
    <a href="<?= APP_URL ?>/crm/settings/fields_system.php" class="btn btn-sm btn-outline-secondary">
      <i class="bi bi-database-lock me-1"></i>Systemowe
    </a>
    <a href="<?= APP_URL ?>/crm/settings/field_groups.php" class="btn btn-sm btn-outline-secondary">
      <i class="bi bi-layers me-1"></i>Grupy pól
    </a>
  </div>
</div>

<?= flash_html() ?>

<?php if ($show_new || $edit_def):
  $f = $edit_def ?? ['label'=>'','field_type'=>'text','options'=>'','applies_to'=>'both','sort_order'=>0,'is_active'=>1,'visible_roles'=>'','edit_roles'=>''];
  $raw_opts_val = '';
  $cc = in_array($f['field_type'], CRM_FIELD_COMPUTED, true) ? crm_field_cfg($f) : [];
  if ($f['options'] && !$cc) {
      $decoded = json_decode($f['options'], true);
      if (is_array($decoded)) $raw_opts_val = implode("\n", $decoded);
  }
  $f_visible_roles = json_decode($f['visible_roles'] ?? '', true) ?: [];
  $f_edit_roles    = json_decode($f['edit_roles']    ?? '', true) ?: [];
?>
<div class="card mb-4" style="max-width:640px">
  <div class="card-header fw-semibold">
    <?= $edit_def ? 'Edytuj pole: <em>' . h($f['label']) . '</em>' : 'Nowe pole' ?>
  </div>
  <div class="card-body">
    <form method="post">
      <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="_op"   value="save">
      <input type="hidden" name="id"    value="<?= (int)($f['id'] ?? 0) ?>">

      <div class="mb-3">
        <label class="form-label fw-semibold" for="f_label">Nazwa pola <span class="text-danger">*</span></label>
        <input type="text" class="form-control" id="f_label" name="label"
               value="<?= h($f['label']) ?>" required
               placeholder="np. Budżet projektu, Data wygaśnięcia">
      </div>

      <div class="row g-3 mb-3">
        <div class="col-sm-4">
          <label class="form-label fw-semibold" for="f_type">Typ pola</label>
          <select class="form-select" id="f_type" name="field_type">
            <?php foreach ($FIELD_TYPES as $k => $v): ?>
            <option value="<?= h($k) ?>" <?= $f['field_type'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-sm-4">
          <label class="form-label fw-semibold" for="f_applies">Dotyczy</label>
          <select class="form-select" id="f_applies" name="applies_to">
            <?php foreach ($APPLIES_TO as $k => $v): ?>
            <option value="<?= h($k) ?>" <?= $f['applies_to'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-sm-4">
          <label class="form-label fw-semibold" for="f_group">Grupa pól</label>
          <?php $field_groups = crm_all("SELECT id, label FROM crm_field_groups WHERE is_active=1 ORDER BY sort_order, id"); ?>
          <select class="form-select" id="f_group" name="group_id">
            <option value="">— bez grupy —</option>
            <?php foreach ($field_groups as $fg): ?>
            <option value="<?= $fg['id'] ?>" <?= (int)($f['group_id'] ?? 0) === (int)$fg['id'] ? 'selected' : '' ?>>
              <?= h($fg['label']) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="mb-3" id="opts_wrap" <?= $f['field_type'] !== 'select' ? 'style="display:none"' : '' ?>>
        <label class="form-label fw-semibold" for="f_options">Opcje listy (jedna na linię lub po przecinku)</label>
        <textarea class="form-control font-monospace" id="f_options" name="options_raw"
                  rows="4" placeholder="Opcja 1&#10;Opcja 2&#10;Opcja 3"><?= h($raw_opts_val) ?></textarea>
      </div>

      <fieldset class="mb-3 border rounded p-3" id="rollup_wrap" <?= $f['field_type'] !== 'rollup' ? 'hidden' : '' ?>>
        <legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">Podsumowanie</legend>
        <p class="small text-body-secondary">Liczone na bieżąco z rekordów powiązanych z kontaktem, np. suma darowizn z ostatniego roku albo liczba otwartych spraw.</p>
        <div class="row g-2">
          <div class="col-sm-4"><label class="form-label small" for="r_source">Z czego</label>
            <select class="form-select form-select-sm" id="r_source" name="r_source">
              <?php foreach (CRM_ROLLUP_SOURCES as $k => $src): ?><option value="<?= h($k) ?>" data-nums='<?= h(json_encode($src[4], JSON_UNESCAPED_UNICODE)) ?>' data-status="<?= $src[3] ? '1' : '' ?>"<?= ($cc['source'] ?? '') === $k ? ' selected' : '' ?>><?= h($src[0]) ?></option><?php endforeach; ?>
            </select></div>
          <div class="col-sm-4"><label class="form-label small" for="r_agg">Co policzyć</label>
            <select class="form-select form-select-sm" id="r_agg" name="r_agg">
              <?php foreach (CRM_ROLLUP_AGGS as $k => $l): ?><option value="<?= h($k) ?>"<?= ($cc['agg'] ?? 'count') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
            </select></div>
          <div class="col-sm-4"><label class="form-label small" for="r_field">Z pola (dla sumy, średniej…)</label>
            <select class="form-select form-select-sm" id="r_field" name="r_field" data-cur="<?= h($cc['field'] ?? '') ?>"></select></div>
          <div class="col-sm-8" id="r_status_wrap"><label class="form-label small" for="r_status">Tylko ze statusem / rodzajem</label>
            <input class="form-control form-control-sm" id="r_status" name="r_status" value="<?= h($cc['status'] ?? '') ?>" placeholder="np. open, w_toku — albo !zamknieta, żeby wykluczyć">
            <div class="form-text">Kody oddzielone przecinkami; „!” na początku wyklucza. Puste = wszystkie.</div></div>
          <div class="col-sm-4"><label class="form-label small" for="r_days">Z ostatnich dni</label>
            <input type="number" min="0" class="form-control form-control-sm" id="r_days" name="r_days" value="<?= (int)($cc['days'] ?? 0) ?>">
            <div class="form-text">0 = cała historia.</div></div>
        </div>
      </fieldset>

      <fieldset class="mb-3 border rounded p-3" id="formula_wrap" <?= $f['field_type'] !== 'formula' ? 'hidden' : '' ?>>
        <legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">Formuła</legend>
        <label class="form-label small" for="f_expr">Wyrażenie</label>
        <textarea class="form-control font-monospace" id="f_expr" name="f_expr" rows="2" placeholder="np. ROUND([Suma darowizn] / 12; 2)"><?= h($cc['expr'] ?? '') ?></textarea>
        <div class="form-text">
          Pola w nawiasach kwadratowych: dowolne pole dodatkowe (też podsumowania i inne formuły) oraz [status], [typ], [data_dodania], [dni_od_dodania].
          Działania + − * / i nawiasy, porównania &gt; &lt; = != (wynik 1 albo 0). Funkcje: ROUND(x; miejsca), MIN, MAX, ABS, JEZELI(warunek; tak; nie), DNI_OD(data), DNI_DO(data), PUSTE(x), DZIS.
          Dostępne pola: <?= h(implode(', ', array_map(fn($d) => '[' . $d['label'] . ']', CrmManager::getFieldDefs('', false)))) ?: '—' ?>
        </div>
      </fieldset>

      <div class="mb-3" id="cformat_wrap" <?= !in_array($f['field_type'], CRM_FIELD_COMPUTED, true) ? 'hidden' : '' ?>>
        <label class="form-label small fw-semibold" for="c_format">Jak pokazać wynik</label>
        <select class="form-select form-select-sm" id="c_format" name="c_format" style="max-width:220px">
          <?php foreach ($COMPUTED_FORMATS as $k => $l): ?><option value="<?= h($k) ?>"<?= ($cc['format'] ?? '') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
        </select>
        <div class="form-text">Daty (np. „Data ostatniego”) zawsze pokazują się jako data.</div>
      </div>

      <div class="row g-3 mb-3">
        <div class="col-sm-4">
          <label class="form-label" for="f_sort">Kolejność</label>
          <input type="number" class="form-control" id="f_sort" name="sort_order"
                 value="<?= (int)$f['sort_order'] ?>" min="0" step="1">
          <div class="form-text">Mniejsza = wyżej.</div>
        </div>
        <div class="col-sm-8 d-flex align-items-center pt-4">
          <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch"
                   id="f_active" name="is_active" <?= $f['is_active'] ? 'checked' : '' ?>>
            <label class="form-check-label fw-semibold" for="f_active">Pole aktywne</label>
          </div>
        </div>
      </div>

      <!-- ── Uprawnienia per-pole ──────────────────────────────────────────── -->
      <hr class="my-3">
      <div class="mb-1 fw-semibold d-flex align-items-center gap-2" style="font-size:.9rem">
        <i class="bi bi-shield-lock text-primary"></i> Uprawnienia dostępu do pola
      </div>
      <p class="text-muted small mb-3">
        Zostaw puste = <strong>wszyscy</strong> mogą widzieć / edytować.
        Zaznacz konkretne role żeby ograniczyć widoczność lub edycję.
      </p>
      <div class="row g-3 mb-3">
        <div class="col-sm-6">
          <label class="form-label fw-semibold">
            <i class="bi bi-eye text-secondary me-1"></i>Kto może <u>widzieć</u> to pole?
          </label>
          <div class="border rounded p-2" style="background:#FAFAFA">
            <?php foreach ($all_roles as $rname => $rlabel): ?>
            <div class="form-check mb-1">
              <input type="checkbox" class="form-check-input" id="vis_<?= h($rname) ?>"
                     name="visible_roles[]" value="<?= h($rname) ?>"
                     <?= in_array($rname, $f_visible_roles, true) ? 'checked' : '' ?>>
              <label class="form-check-label" for="vis_<?= h($rname) ?>" style="font-size:.85rem">
                <?= h($rlabel) ?>
                <span class="text-muted font-monospace" style="font-size:.75rem">(<?= h($rname) ?>)</span>
              </label>
            </div>
            <?php endforeach; ?>
          </div>
          <div class="form-text">Puste = wszyscy uprawnieni do CRM widzą pole.</div>
        </div>
        <div class="col-sm-6">
          <label class="form-label fw-semibold">
            <i class="bi bi-pencil-square text-secondary me-1"></i>Kto może <u>edytować</u> to pole?
          </label>
          <div class="border rounded p-2" style="background:#FAFAFA">
            <?php foreach ($all_roles as $rname => $rlabel): ?>
            <div class="form-check mb-1">
              <input type="checkbox" class="form-check-input" id="edit_<?= h($rname) ?>"
                     name="edit_roles[]" value="<?= h($rname) ?>"
                     <?= in_array($rname, $f_edit_roles, true) ? 'checked' : '' ?>>
              <label class="form-check-label" for="edit_<?= h($rname) ?>" style="font-size:.85rem">
                <?= h($rlabel) ?>
                <span class="text-muted font-monospace" style="font-size:.75rem">(<?= h($rname) ?>)</span>
              </label>
            </div>
            <?php endforeach; ?>
          </div>
          <div class="form-text">Puste = kto widzi, ten może też edytować.</div>
        </div>
      </div>

      <div class="d-flex gap-2">
        <button type="submit" class="btn btn-crm-primary">
          <i class="bi bi-check-lg me-1"></i><?= $edit_def ? 'Zapisz zmiany' : 'Dodaj pole' ?>
        </button>
        <a href="<?= APP_URL ?>/crm/settings/fields.php" class="btn btn-outline-secondary">Anuluj</a>
      </div>
    </form>
  </div>
</div>
<script>
(function () {
  const t = document.getElementById('f_type');
  const src = document.getElementById('r_source'), fld = document.getElementById('r_field');
  function fillFields() {
    const o = src.options[src.selectedIndex], nums = JSON.parse(o.dataset.nums || '{}');
    const cur = fld.dataset.cur; fld.innerHTML = '<option value="">—</option>';
    Object.entries(nums).forEach(([k, l]) => fld.add(new Option(l, k, false, k === cur)));
    if (!fld.value && Object.keys(nums).length) fld.value = Object.keys(nums)[0];
    document.getElementById('r_status_wrap').hidden = !o.dataset.status;
  }
  function sync() {
    document.getElementById('opts_wrap').style.display = t.value === 'select' ? '' : 'none';
    document.getElementById('rollup_wrap').hidden = t.value !== 'rollup';
    document.getElementById('formula_wrap').hidden = t.value !== 'formula';
    document.getElementById('cformat_wrap').hidden = !['rollup', 'formula'].includes(t.value);
  }
  t.addEventListener('change', sync); src.addEventListener('change', fillFields); fillFields(); sync();
})();
</script>
<?php endif; ?>

<div class="card" style="max-width:860px">
  <div class="card-header fw-semibold d-flex align-items-center gap-2">
    <i class="bi bi-list-ul me-1"></i>Zdefiniowane pola
    <span class="badge bg-secondary ms-1"><?= count($defs) ?></span>
  </div>
  <?php if (!$defs): ?>
  <div class="card-body text-muted">Brak zdefiniowanych pól. <a href="?new=1">Dodaj pierwsze pole</a>.</div>
  <?php else: ?>
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>#</th><th>Nazwa</th><th>Typ</th><th>Dotyczy</th><th>Grupa</th>
          <th class="d-none d-lg-table-cell">Dostęp</th>
          <th>Status</th>
          <th class="text-end">Akcje</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($defs as $d): ?>
        <tr class="<?= $d['is_active'] ? '' : 'text-muted' ?>">
          <td><?= (int)$d['id'] ?></td>
          <td class="fw-semibold"><?= h($d['label']) ?></td>
          <td><span class="badge bg-light text-dark border"><?= h($FIELD_TYPES[$d['field_type']] ?? $d['field_type']) ?></span></td>
          <td><?= h($APPLIES_TO[$d['applies_to']] ?? $d['applies_to']) ?></td>
          <td class="text-muted small">
            <?php if ($d['group_id']): $grp = crm_one("SELECT label FROM crm_field_groups WHERE id=?",[(int)$d['group_id']]); ?>
            <?= $grp ? h($grp['label']) : '<span class="text-muted">—</span>' ?>
            <?php else: ?>—<?php endif; ?>
          </td>
          <td class="d-none d-lg-table-cell" style="min-width:140px">
            <?php
            $v_roles = json_decode($d['visible_roles'] ?? '', true) ?: [];
            $e_roles = json_decode($d['edit_roles']    ?? '', true) ?: [];
            if (empty($v_roles) && empty($e_roles)):
            ?><span class="text-muted small">wszyscy</span><?php
            else:
                if (!empty($v_roles)):
                    foreach ($v_roles as $rn): ?>
                    <span class="badge bg-info-subtle text-info border border-info-subtle me-1" style="font-size:.68rem">
                      <i class="bi bi-eye"></i> <?= h($all_roles[$rn] ?? $rn) ?>
                    </span>
                    <?php endforeach;
                endif;
                if (!empty($e_roles)):
                    foreach ($e_roles as $rn): ?>
                    <span class="badge bg-warning-subtle text-warning border border-warning-subtle me-1" style="font-size:.68rem">
                      <i class="bi bi-pencil"></i> <?= h($all_roles[$rn] ?? $rn) ?>
                    </span>
                    <?php endforeach;
                endif;
            endif; ?>
          </td>
          <td>
            <?= $d['is_active']
              ? '<span class="badge bg-success-subtle text-success border border-success-subtle">Aktywne</span>'
              : '<span class="badge bg-secondary-subtle text-secondary border">Ukryte</span>' ?>
          </td>
          <td class="text-end">
            <a href="?edit=<?= (int)$d['id'] ?>" class="btn btn-sm btn-outline-secondary py-0 px-2 me-1">
              <i class="bi bi-pencil"></i>
            </a>
            <form method="post" class="d-inline">
              <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="_op"   value="toggle">
              <input type="hidden" name="id"    value="<?= (int)$d['id'] ?>">
              <button type="submit" class="btn btn-sm py-0 px-2 me-1 <?= $d['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>"
                      title="<?= $d['is_active'] ? 'Ukryj' : 'Aktywuj' ?>">
                <i class="bi <?= $d['is_active'] ? 'bi-eye-slash' : 'bi-eye' ?>"></i>
              </button>
            </form>
            <form method="post" class="d-inline"
                  onsubmit="return confirm('Usunąć pole wraz ze wszystkimi wartościami?')">
              <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="_op"   value="delete">
              <input type="hidden" name="id"    value="<?= (int)$d['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">
                <i class="bi bi-trash"></i>
              </button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<div class="mt-3 text-muted small">
  <i class="bi bi-info-circle me-1"></i>
  Pola aktywne są widoczne w formularzach i na kartach kontaktów. Ukryte zachowują wartości.
</div>

<?php require_once __DIR__ . '/_nav_end.php'; ?>
<?php include __DIR__ . '/../includes/footer_crm.php'; ?>
