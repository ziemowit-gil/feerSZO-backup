<?php
/**
 * crm/households.php — gospodarstwa domowe i grupy adresowe: lista, podpowiedzi, edycja.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm_perms.php';
require_once dirname(__DIR__) . '/includes/crm_households.php';

require_login();
crm_require('contacts', 'read');
crm_households_migrate();

$PAGE_TITLE = 'Gospodarstwa domowe';
$can_write  = crm_can('contacts', 'write');
$self       = APP_URL . '/crm/households.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_write) {
    csrf_check();
    $op  = (string)($_POST['_op'] ?? '');
    $hid = (int)($_POST['hid'] ?? 0);
    $ids = array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($i) => $i > 0 && crm_can_access_contact($i));
    switch ($op) {
        case 'create':
            $new = crm_household_create((string)($_POST['name'] ?? ''), $ids, (string)($_POST['kind'] ?? 'dom'), (string)($_POST['salutation'] ?? ''));
            flash_set($new ? 'success' : 'danger', $new ? 'Utworzono gospodarstwo.' : 'Podaj nazwę i co najmniej jedną kartotekę.');
            $hid = $new;
            break;
        case 'update':
            if ($hid) crm_update('crm_households', [
                'name'               => mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150) ?: 'Gospodarstwo',
                'kind'               => array_key_exists($_POST['kind'] ?? '', CRM_HOUSEHOLD_KINDS) ? $_POST['kind'] : 'dom',
                'salutation'         => mb_substr(trim((string)($_POST['salutation'] ?? '')), 0, 150) ?: null,
                'address'            => trim((string)($_POST['address'] ?? '')) ?: null,
                'primary_contact_id' => (int)($_POST['primary_contact_id'] ?? 0) ?: null,
                'notes'              => trim((string)($_POST['notes'] ?? '')) ?: null,
                'updated_at'         => date('Y-m-d H:i:s'),
            ], $hid);
            flash_set('success', 'Zapisano.');
            break;
        case 'add':
            foreach ($ids as $i) crm_household_add_member($hid, $i);
            flash_set('success', 'Dodano do gospodarstwa.');
            break;
        case 'remove':
            foreach ($ids as $i) crm_household_remove_member($i);
            flash_set('success', 'Usunięto z gospodarstwa.');
            if (!crm_one("SELECT id FROM crm_households WHERE id=?", [$hid])) $hid = 0;
            break;
        case 'delete':
            crm_household_delete($hid);
            flash_set('success', 'Gospodarstwo rozwiązane, kartoteki zostały.');
            $hid = 0;
            break;
    }
    $back = (string)($_POST['back'] ?? '');
    if (preg_match('#^/crm/[A-Za-z0-9_/.\-]+\.php(\?[A-Za-z0-9_=&%\-]*)?(\#[a-z0-9\-]+)?$#', $back)) { header('Location: ' . APP_URL . $back); exit; }
    header('Location: ' . $self . ($hid ? '?id=' . $hid : ''));
    exit;
}

$id   = (int)($_GET['id'] ?? 0);
$one  = $id ? crm_household_get($id) : null;
$q    = trim((string)($_GET['q'] ?? ''));
$list = $one ? [] : crm_households_list($q);
$sugg = (!$one && $can_write) ? crm_household_suggestions() : [];

include __DIR__ . '/includes/header_crm.php';
?>
<div class="container-fluid px-0" style="max-width:64rem">
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <h1 class="h5 mb-0 me-auto"><i class="bi bi-house-heart me-2" aria-hidden="true"></i>
      <?= $one ? h((string)$one['name']) : 'Gospodarstwa domowe' ?></h1>
    <?php if ($one): ?><a href="<?= $self ?>" class="btn btn-outline-secondary btn-sm">Wszystkie gospodarstwa</a><?php endif; ?>
  </div>
  <?= flash_get() ?>

<?php if ($one): ?>
  <div class="row g-3">
    <div class="col-lg-6">
      <section class="card h-100" aria-labelledby="hh_m"><div class="card-body">
        <h2 id="hh_m" class="h6">Członkowie (<?= count($one['members']) ?>)</h2>
        <ul class="list-unstyled mb-3">
          <?php foreach ($one['members'] as $m): ?>
          <li class="d-flex align-items-center gap-2 py-1 border-bottom">
            <a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$m['id'] ?>" class="me-auto"><?= h((string)$m['imie_nazwisko']) ?></a>
            <?php if ((int)$one['primary_contact_id'] === (int)$m['id']): ?><span class="small text-body-secondary">adresat główny</span><?php endif; ?>
            <?php if ($can_write): ?>
            <form method="post" class="d-inline"><?= csrf_field() ?>
              <input type="hidden" name="_op" value="remove"><input type="hidden" name="hid" value="<?= (int)$one['id'] ?>">
              <input type="hidden" name="ids[]" value="<?= (int)$m['id'] ?>">
              <button class="btn btn-sm btn-outline-secondary py-0" aria-label="Usuń z gospodarstwa: <?= h((string)$m['imie_nazwisko']) ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            </form>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php if ($can_write): ?>
        <form method="post" class="d-flex gap-2 align-items-end"><?= csrf_field() ?>
          <input type="hidden" name="_op" value="add"><input type="hidden" name="hid" value="<?= (int)$one['id'] ?>">
          <input type="hidden" name="ids[]" id="hh_add_id">
          <div class="flex-grow-1">
            <label for="hh_add_q" class="form-label small mb-1">Dodaj kartotekę</label>
            <input type="text" id="hh_add_q" class="form-control form-control-sm" list="hh_add_list" autocomplete="off">
            <datalist id="hh_add_list"></datalist>
          </div>
          <button class="btn btn-sm btn-outline-primary">Dodaj</button>
        </form>
        <?php endif; ?>
      </div></section>
    </div>
    <div class="col-lg-6">
      <form method="post" class="card h-100"><div class="card-body row g-2">
        <?= csrf_field() ?>
        <input type="hidden" name="_op" value="update"><input type="hidden" name="hid" value="<?= (int)$one['id'] ?>">
        <h2 class="h6 col-12">Dane gospodarstwa</h2>
        <div class="col-12"><label for="hh_name" class="form-label small mb-1">Nazwa</label>
          <input id="hh_name" name="name" class="form-control form-control-sm" value="<?= h((string)$one['name']) ?>" <?= $can_write ? '' : 'disabled' ?>></div>
        <div class="col-md-6"><label for="hh_kind" class="form-label small mb-1">Rodzaj</label>
          <select id="hh_kind" name="kind" class="form-select form-select-sm" <?= $can_write ? '' : 'disabled' ?>>
            <?php foreach (CRM_HOUSEHOLD_KINDS as $k => $v): ?><option value="<?= $k ?>" <?= $one['kind'] === $k ? 'selected' : '' ?>><?= h($v['label']) ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-md-6"><label for="hh_prim" class="form-label small mb-1">Adresat główny</label>
          <select id="hh_prim" name="primary_contact_id" class="form-select form-select-sm" <?= $can_write ? '' : 'disabled' ?>>
            <?php foreach ($one['members'] as $m): ?><option value="<?= (int)$m['id'] ?>" <?= (int)$one['primary_contact_id'] === (int)$m['id'] ? 'selected' : '' ?>><?= h((string)$m['imie_nazwisko']) ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-12"><label for="hh_sal" class="form-label small mb-1">Zwrot w korespondencji</label>
          <input id="hh_sal" name="salutation" class="form-control form-control-sm" placeholder="np. Szanowni Państwo Kowalscy" value="<?= h((string)$one['salutation']) ?>" <?= $can_write ? '' : 'disabled' ?>></div>
        <div class="col-12"><label for="hh_addr" class="form-label small mb-1">Adres do korespondencji</label>
          <input id="hh_addr" name="address" class="form-control form-control-sm" value="<?= h((string)$one['address']) ?>" <?= $can_write ? '' : 'disabled' ?>></div>
        <div class="col-12"><label for="hh_notes" class="form-label small mb-1">Notatki</label>
          <textarea id="hh_notes" name="notes" rows="2" class="form-control form-control-sm" <?= $can_write ? '' : 'disabled' ?>><?= h((string)$one['notes']) ?></textarea></div>
      </div>
      <?php if ($can_write): ?>
      <div class="card-footer d-flex gap-2">
        <button class="btn btn-sm btn-crm-primary">Zapisz</button>
        <button name="_op" value="delete" class="btn btn-sm btn-outline-danger ms-auto" onclick="return confirm('Rozwiązać gospodarstwo? Kartoteki zostaną.')">Rozwiąż gospodarstwo</button>
      </div>
      <?php endif; ?>
      </form>
    </div>
  </div>
<?php else: ?>
  <p class="small text-body-secondary">Gospodarstwo łączy kartoteki, do których piszemy jak do jednego adresata (małżonkowie, rodzina pod jednym adresem, wspólnicy). Wysyłka masowa i podziękowania mogą iść raz na gospodarstwo.</p>

  <?php if ($sugg): ?>
  <section class="card mb-3" aria-labelledby="hh_s">
    <div class="card-body">
      <h2 id="hh_s" class="h6">Podpowiedzi (<?= count($sugg) ?>)</h2>
      <ul class="list-unstyled mb-0">
        <?php foreach ($sugg as $i => $s): ?>
        <li class="py-2 border-bottom">
          <form method="post" class="d-flex flex-wrap gap-2 align-items-center"><?= csrf_field() ?>
            <input type="hidden" name="_op" value="create">
            <?php foreach ($s['ids'] as $cid): ?><input type="hidden" name="ids[]" value="<?= (int)$cid ?>"><?php endforeach; ?>
            <div class="me-auto">
              <?php foreach ($s['ids'] as $k => $cid): ?><a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$cid ?>"><?= h($s['names'][$k]) ?></a><?= $k < count($s['ids']) - 1 ? ', ' : '' ?><?php endforeach; ?>
              <div class="small text-body-secondary"><?= h($s['reason']) ?></div>
            </div>
            <label for="hh_sn_<?= $i ?>" class="visually-hidden">Nazwa gospodarstwa</label>
            <input id="hh_sn_<?= $i ?>" name="name" class="form-control form-control-sm" style="width:14rem" value="<?= h($s['name']) ?>">
            <button class="btn btn-sm btn-outline-primary">Połącz w gospodarstwo</button>
          </form>
        </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
  <?php endif; ?>

  <form method="get" class="mb-2 d-flex gap-2" role="search">
    <label for="hh_q" class="visually-hidden">Szukaj gospodarstwa</label>
    <input type="search" id="hh_q" name="q" value="<?= h($q) ?>" class="form-control form-control-sm" style="max-width:20rem" placeholder="Szukaj gospodarstwa">
    <button class="btn btn-sm btn-outline-secondary">Szukaj</button>
  </form>
  <div class="card"><div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <caption class="visually-hidden">Gospodarstwa domowe</caption>
      <thead class="table-light"><tr><th scope="col">Nazwa</th><th scope="col">Rodzaj</th><th scope="col" class="text-end">Członków</th><th scope="col">Zwrot</th></tr></thead>
      <tbody>
        <?php if (!$list): ?><tr><td colspan="4" class="text-center text-body-secondary small py-4">Brak gospodarstw. Utwórz je z podpowiedzi powyżej albo z karty kontaktu.</td></tr><?php endif; ?>
        <?php foreach ($list as $h): ?>
        <tr><td><a href="<?= $self ?>?id=<?= (int)$h['id'] ?>"><?= h((string)$h['name']) ?></a></td>
          <td class="small"><?= h(CRM_HOUSEHOLD_KINDS[$h['kind']]['label'] ?? $h['kind']) ?></td>
          <td class="text-end"><?= (int)$h['member_count'] ?></td>
          <td class="small"><?= h((string)$h['salutation']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div></div>
<?php endif; ?>
</div>
<?php if ($one && $can_write): ?>
<script>
(function () {
  var q = document.getElementById('hh_add_q'), hid = document.getElementById('hh_add_id'), dl = document.getElementById('hh_add_list'), map = {}, t;
  q.addEventListener('input', function () {
    var v = q.value.trim(); hid.value = map[v] || ''; clearTimeout(t);
    if (v.length < 2 || map[v]) return;
    t = setTimeout(function () {
      fetch('<?= APP_URL ?>/crm/api/contacts_search.php?limit=15&q=' + encodeURIComponent(v), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : []; })
        .then(function (list) { dl.innerHTML = ''; map = {};
          (Array.isArray(list) ? list : []).forEach(function (c) { var l = c.name + (c.email ? ' — ' + c.email : ''); map[l] = c.id; var o = document.createElement('option'); o.value = l; dl.appendChild(o); });
          hid.value = map[q.value.trim()] || ''; });
    }, 250);
  });
})();
</script>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer_crm.php'; ?>
