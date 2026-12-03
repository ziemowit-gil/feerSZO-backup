<?php
/**
 * crm/pipeline/form.php — nowa szansa / edycja szansy w lejku.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_pipeline.php';

require_login();
crm_require('offers', 'write');
crm_pipeline_migrate();

$id     = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stages = crm_pipeline_stages();
$row    = $id ? crm_opportunity_get($id) : null;
if ($id && !$row) { flash_set('danger', 'Nie ma takiej szansy.'); header('Location: ' . APP_URL . '/crm/pipeline/index.php'); exit; }
if ($row && $row['contact_id'] && !crm_can_access_contact((int)$row['contact_id'])) {
    flash_set('danger', 'Brak dostępu do kartoteki tej szansy.'); header('Location: ' . APP_URL . '/crm/pipeline/index.php'); exit;
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['_op'] ?? '') === 'delete' && $id) {
        crm_require('offers', 'delete');
        crm_opportunity_delete($id);
        flash_set('success', 'Szansa usunięta.');
        header('Location: ' . APP_URL . '/crm/pipeline/index.php');
        exit;
    }
    if (trim((string)($_POST['title'] ?? '')) === '') $errors[] = 'Podaj nazwę szansy.';
    $cid = (int)($_POST['contact_id'] ?? 0);
    if ($cid && !crm_can_access_contact($cid)) $errors[] = 'Brak dostępu do wybranej kartoteki.';
    if (!$errors) {
        $saved = crm_opportunity_save($_POST, $id);
        flash_set('success', $id ? 'Zapisano zmiany.' : 'Dodano szansę do lejka.');
        $back = (string)($_POST['back'] ?? '');
        header('Location: ' . APP_URL . (preg_match('#^/crm/[A-Za-z0-9_/.\-]+\.php(\?[A-Za-z0-9_=&%\-]*)?(\#[a-z0-9\-]+)?$#', $back) ? $back : '/crm/pipeline/index.php#opp-' . $saved));
        exit;
    }
    $row = array_merge($row ?? [], $_POST);
}

if (!$row) {
    $row = ['title' => '', 'type' => (string)($_GET['type'] ?? 'grant'), 'stage' => 'rozpoznanie', 'amount' => '', 'probability' => '',
            'close_date' => '', 'owner_id' => (int)(current_user()['id'] ?? 0), 'next_step' => '', 'notes' => '', 'lost_reason' => '',
            'contact_id' => (int)($_GET['contact'] ?? 0), 'contact_name' => ''];
    if ($row['contact_id']) $row['contact_name'] = (string)(crm_one("SELECT imie_nazwisko FROM crm_contacts WHERE id=?", [$row['contact_id']])['imie_nazwisko'] ?? '');
}
if (!empty($row['contact_id']) && empty($row['contact_name'])) {
    $row['contact_name'] = (string)(crm_one("SELECT imie_nazwisko FROM crm_contacts WHERE id=?", [(int)$row['contact_id']])['imie_nazwisko'] ?? '');
}
$users = [];
try { $users = db_all("SELECT id, name FROM users WHERE is_active=1 ORDER BY name"); }
catch (\Throwable $e) { try { $users = db_all("SELECT id, name FROM users ORDER BY name"); } catch (\Throwable $e2) {} }

$PAGE_TITLE = $id ? 'Szansa: ' . $row['title'] : 'Nowa szansa';
include dirname(__DIR__) . '/includes/header_crm.php';
?>
<div class="container-fluid px-0" style="max-width:52rem">
  <nav aria-label="Ścieżka" class="small mb-2"><a href="<?= APP_URL ?>/crm/pipeline/index.php">Lejek szans</a> / <?= $id ? 'Edycja' : 'Nowa szansa' ?></nav>
  <h1 class="h5 mb-3"><?= h($PAGE_TITLE) ?></h1>
  <?= flash_get() ?>
  <?php if ($errors): ?>
  <div class="alert alert-danger py-2" role="alert"><ul class="mb-0 ps-3"><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <form method="post" class="card" novalidate>
    <div class="card-body row g-3">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="back" value="<?= h((string)($_GET['back'] ?? $_POST['back'] ?? '')) ?>">
      <div class="col-12">
        <label for="op_title" class="form-label">Nazwa szansy <span aria-hidden="true">*</span></label>
        <input type="text" id="op_title" name="title" class="form-control" required aria-required="true" maxlength="200"
               value="<?= h((string)$row['title']) ?>" placeholder="np. Grant NIW — rozwój kursów online 2027">
      </div>
      <div class="col-md-6">
        <label for="op_type" class="form-label">Rodzaj</label>
        <select id="op_type" name="type" class="form-select">
          <?php foreach (CRM_PIPELINE_TYPES as $k => $t): ?>
          <option value="<?= $k ?>" <?= $row['type'] === $k ? 'selected' : '' ?>><?= h($t['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-6">
        <label for="op_contact_q" class="form-label">Kontakt (grantodawca, firma, osoba)</label>
        <input type="hidden" name="contact_id" id="op_contact" value="<?= (int)$row['contact_id'] ?>">
        <input type="text" id="op_contact_q" class="form-control" list="op_contact_list" autocomplete="off"
               value="<?= h((string)$row['contact_name']) ?>" aria-describedby="op_contact_hint">
        <datalist id="op_contact_list"></datalist>
        <div id="op_contact_hint" class="form-text">Zacznij pisać nazwę i wybierz z listy.</div>
      </div>
      <div class="col-md-4">
        <label for="op_stage" class="form-label">Etap</label>
        <select id="op_stage" name="stage" class="form-select">
          <?php foreach ($stages as $k => $s): ?>
          <option value="<?= $k ?>" data-prob="<?= $s['prob'] ?>" <?= $row['stage'] === $k ? 'selected' : '' ?>><?= h($s['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label for="op_amount" class="form-label">Kwota (zł)</label>
        <input type="text" inputmode="decimal" id="op_amount" name="amount" class="form-control"
               value="<?= h($row['amount'] === '' ? '' : number_format((float)str_replace(',', '.', (string)$row['amount']), 2, ',', '')) ?>">
      </div>
      <div class="col-md-4">
        <label for="op_prob" class="form-label">Prawdopodobieństwo (%)</label>
        <input type="number" min="0" max="100" id="op_prob" name="probability" class="form-control"
               value="<?= h((string)$row['probability']) ?>" aria-describedby="op_prob_hint">
        <div id="op_prob_hint" class="form-text">Puste = domyślne dla etapu.</div>
      </div>
      <div class="col-md-6">
        <label for="op_close" class="form-label">Spodziewana decyzja / wpływ</label>
        <input type="date" id="op_close" name="close_date" class="form-control" value="<?= h((string)$row['close_date']) ?>">
      </div>
      <div class="col-md-6">
        <label for="op_owner" class="form-label">Opiekun</label>
        <select id="op_owner" name="owner_id" class="form-select">
          <option value="">— nikt —</option>
          <?php foreach ($users as $u): ?>
          <option value="<?= (int)$u['id'] ?>" <?= (int)$row['owner_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= h((string)$u['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12">
        <label for="op_next" class="form-label">Następny krok</label>
        <input type="text" id="op_next" name="next_step" class="form-control" maxlength="300" value="<?= h((string)$row['next_step']) ?>"
               placeholder="np. wysłać budżet do 15.01">
      </div>
      <div class="col-12" id="op_lost_wrap" <?= $row['stage'] === 'przegrana' ? '' : 'hidden' ?>>
        <label for="op_lost" class="form-label">Powód utraty</label>
        <input type="text" id="op_lost" name="lost_reason" class="form-control" maxlength="300" value="<?= h((string)$row['lost_reason']) ?>">
      </div>
      <div class="col-12">
        <label for="op_notes" class="form-label">Notatki</label>
        <textarea id="op_notes" name="notes" class="form-control" rows="4"><?= h((string)$row['notes']) ?></textarea>
      </div>
    </div>
    <div class="card-footer d-flex gap-2">
      <button class="btn btn-crm-primary">Zapisz</button>
      <a href="<?= APP_URL ?>/crm/pipeline/index.php" class="btn btn-outline-secondary">Anuluj</a>
      <?php if ($id && crm_can('offers', 'delete')): ?>
      <button name="_op" value="delete" class="btn btn-outline-danger ms-auto" formnovalidate
              onclick="return confirm('Usunąć tę szansę z lejka?')">Usuń</button>
      <?php endif; ?>
    </div>
  </form>
</div>
<script>
(function () {
  var q = document.getElementById('op_contact_q'), hid = document.getElementById('op_contact'),
      dl = document.getElementById('op_contact_list'), map = {}, t;
  q.addEventListener('input', function () {
    var v = q.value.trim();
    hid.value = map[v] || '';
    clearTimeout(t);
    if (v.length < 2 || map[v]) return;
    t = setTimeout(function () {
      fetch('<?= APP_URL ?>/crm/api/contacts_search.php?limit=15&q=' + encodeURIComponent(v), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : []; })
        .then(function (list) {
          dl.innerHTML = ''; map = {};
          (Array.isArray(list) ? list : (list.items || [])).forEach(function (c) {
            var label = c.name + (c.organizacja ? ' — ' + c.organizacja : '');
            map[label] = c.id;
            var o = document.createElement('option'); o.value = label; dl.appendChild(o);
          });
          hid.value = map[q.value.trim()] || '';
        }).catch(function () {});
    }, 250);
  });
  var st = document.getElementById('op_stage'), pr = document.getElementById('op_prob'), lw = document.getElementById('op_lost_wrap');
  st.addEventListener('change', function () {
    pr.value = st.selectedOptions[0].dataset.prob;
    lw.hidden = st.value !== 'przegrana';
  });
})();
</script>
<?php include dirname(__DIR__) . '/includes/footer_crm.php'; ?>
