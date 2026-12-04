<?php
/**
 * crm/settings/access_reasons.php — uzasadnienia wejść w kartotekę (modules/crmAccessLog).
 *
 * Szablony celu wejścia (nazwa, czy wymaga opisu, czy wejście jest widoczne dla osoby w portalu,
 * kolejność, aktywny), czas ważności uzasadnienia i dziennik ostatnich wejść ze zmianą
 * widoczności pojedynczego wpisu.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/modules/crmAccessLog/logic/crmAccessLog.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
crm_require('settings', 'write');
crm_migrate();
crmAccessMigrate();

$PAGE_TITLE = 'CRM — Uzasadnienia wejść';
$self = APP_URL . '/crm/settings/access_reasons.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['_op'] ?? '');
    $back = $self;
    if ($op === 'save') {
        $r = crmAccessReasonSave((int)($_POST['reason_id'] ?? 0), $_POST);
        flash_set($r['ok'] ? 'success' : 'danger', $r['ok'] ? 'Szablon zapisany.' : $r['error']);
    } elseif ($op === 'delete') {
        crmAccessReasonDelete((int)($_POST['reason_id'] ?? 0));
        flash_set('success', 'Szablon usunięty. Wcześniejsze wpisy w dzienniku zostają.');
    } elseif ($op === 'ttl') {
        $v = max(5, min(720, (int)($_POST['ttl'] ?? CRM_ACCESS_TTL_DEFAULT)));
        crm_setting_save('crm_access_ttl', (string)$v);
        audit_log('crm.access_reason.ttl', ['minutes' => $v]);
        flash_set('success', "Uzasadnienie ważne {$v} min od ostatniego otwarcia kartoteki.");
    } elseif ($op === 'visible') {
        crmAccessSetVisible((int)($_POST['log_id'] ?? 0), !empty($_POST['on']));
        flash_set('success', !empty($_POST['on']) ? 'Wejście będzie widoczne w portalu osoby.' : 'Wejście ukryte w portalu osoby.');
        $cf = (int)($_POST['contact'] ?? 0);
        $back .= ($cf ? '?contact=' . $cf : '') . '#dziennik';
    }
    header('Location: ' . $back); exit;
}

$reasons = crmAccessReasons(false);
$ttl = crmAccessTtl();
$cf = (int)($_GET['contact'] ?? 0);
$log = crmAccessLog($cf ?: null, 100);

include __DIR__ . '/../includes/header_crm.php';
include __DIR__ . '/_nav.php';
?>
<style>
.car-tbl th, .car-tbl td { vertical-align: middle; color: #111827; }
.car-tbl input[type=text] { min-width: 14rem; }
.car-muted { color: #4B5563; }
.car-tbl :focus-visible, .car-form :focus-visible { outline: 3px solid #0B5CAD; outline-offset: 2px; }
</style>
<div class="crm-page-header">
  <div>
    <h1 class="crm-page-title h4 mb-0"><i class="bi bi-shield-lock" style="color:var(--crm-primary)" aria-hidden="true"></i> Uzasadnienia wejść w kartotekę</h1>
    <div class="crm-page-subtitle car-muted">Każde otwarcie kartoteki kontaktu wymaga wskazania celu. Tu ustawiasz gotowe cele i to, które wejścia osoba widzi w portalu („Dostęp do moich danych”).</div>
  </div>
</div>

<section class="card mb-3" aria-labelledby="carTplH">
  <div class="card-header"><h2 class="h6 mb-0" id="carTplH">Szablony celu wejścia</h2></div>
  <div class="card-body">
    <div class="table-responsive">
      <table class="table table-sm car-tbl mb-3">
        <caption class="visually-hidden">Szablony celu wejścia — każdy wiersz zapisujesz osobno</caption>
        <thead><tr><th scope="col">Nazwa</th><th scope="col">Wymaga opisu</th><th scope="col">Widoczne w portalu</th><th scope="col">Aktywny</th><th scope="col">Kolejność</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
        <tbody>
        <?php foreach ($reasons as $r): $rid = (int)$r['id']; $fid = 'carF' . $rid; ?>
        <tr>
          <td><label class="visually-hidden" for="<?= $fid ?>l">Nazwa szablonu</label>
            <input type="text" class="form-control form-control-sm" id="<?= $fid ?>l" name="label" form="<?= $fid ?>" value="<?= h($r['label']) ?>" maxlength="120" required></td>
          <td><input class="form-check-input" type="checkbox" id="<?= $fid ?>t" name="needs_text" value="1" form="<?= $fid ?>"<?= (int)$r['needs_text'] ? ' checked' : '' ?>>
            <label class="visually-hidden" for="<?= $fid ?>t">Wymaga opisu: <?= h($r['label']) ?></label></td>
          <td><input class="form-check-input" type="checkbox" id="<?= $fid ?>v" name="visible" value="1" form="<?= $fid ?>"<?= (int)$r['visible'] ? ' checked' : '' ?>>
            <label class="visually-hidden" for="<?= $fid ?>v">Widoczne w portalu: <?= h($r['label']) ?></label></td>
          <td><input class="form-check-input" type="checkbox" id="<?= $fid ?>a" name="is_active" value="1" form="<?= $fid ?>"<?= (int)$r['is_active'] ? ' checked' : '' ?>>
            <label class="visually-hidden" for="<?= $fid ?>a">Aktywny: <?= h($r['label']) ?></label></td>
          <td><label class="visually-hidden" for="<?= $fid ?>s">Kolejność: <?= h($r['label']) ?></label>
            <input type="number" class="form-control form-control-sm" style="width:5.5rem" id="<?= $fid ?>s" name="sort" form="<?= $fid ?>" value="<?= (int)$r['sort'] ?>"></td>
          <td class="text-end text-nowrap">
            <form method="post" id="<?= $fid ?>" class="d-inline">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_op" value="save"><input type="hidden" name="reason_id" value="<?= $rid ?>">
              <button class="btn btn-sm btn-crm-outline py-0 px-2" aria-label="Zapisz szablon <?= h($r['label']) ?>">Zapisz</button>
            </form>
            <form method="post" class="d-inline" onsubmit="return confirm('Usunąć szablon? Wpisy w dzienniku zostaną.')">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_op" value="delete"><input type="hidden" name="reason_id" value="<?= $rid ?>">
              <button class="btn btn-sm btn-outline-danger py-0 px-2" aria-label="Usuń szablon <?= h($r['label']) ?>">Usuń</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$reasons): ?><tr><td colspan="6" class="car-muted">Brak szablonów — bez nich nikt nie otworzy kartoteki. Dodaj co najmniej jeden.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <form method="post" class="row g-2 align-items-end car-form">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_op" value="save"><input type="hidden" name="is_active" value="1">
      <div class="col-md-6"><label class="form-label small fw-semibold mb-1" for="carNew">Nowy szablon</label>
        <input type="text" class="form-control form-control-sm" id="carNew" name="label" maxlength="120" required placeholder="np. Przygotowanie zaświadczenia"></div>
      <div class="col-auto"><div class="form-check"><input class="form-check-input" type="checkbox" id="carNewT" name="needs_text" value="1"><label class="form-check-label small" for="carNewT">Wymaga opisu</label></div></div>
      <div class="col-auto"><div class="form-check"><input class="form-check-input" type="checkbox" id="carNewV" name="visible" value="1" checked><label class="form-check-label small" for="carNewV">Widoczne w portalu</label></div></div>
      <div class="col-auto"><button class="btn btn-crm-primary btn-sm"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Dodaj</button></div>
    </form>
    <p class="small car-muted mt-3 mb-0">Znacznik „Widoczne w portalu” przechodzi na wpis w chwili wejścia; zmiana szablonu nie zmienia wcześniejszych wpisów (pojedynczy wpis zmienisz w dzienniku poniżej). Ukrywaj tylko wejścia, które nie służą obsłudze osoby, np. techniczne albo kontrolne.</p>
  </div>
</section>

<section class="card mb-3" aria-labelledby="carTtlH">
  <div class="card-header"><h2 class="h6 mb-0" id="carTtlH">Jak długo ważne jest uzasadnienie</h2></div>
  <div class="card-body">
    <form method="post" class="row g-2 align-items-end car-form">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_op" value="ttl">
      <div class="col-auto"><label class="form-label small fw-semibold mb-1" for="carTtl">Minut od ostatniego otwarcia kartoteki</label>
        <input type="number" class="form-control form-control-sm" id="carTtl" name="ttl" min="5" max="720" value="<?= $ttl ?>" aria-describedby="carTtlHint" style="width:8rem"></div>
      <div class="col-auto"><button class="btn btn-crm-primary btn-sm">Zapisz</button></div>
      <div class="col-12 small car-muted" id="carTtlHint">Jedno uzasadnienie na kartotekę w sesji logowania. Każde otwarcie kartoteki przedłuża je o ten czas; po wylogowaniu albo dłuższej przerwie system zapyta ponownie. Od 5 do 720 minut, domyślnie <?= CRM_ACCESS_TTL_DEFAULT ?>.</div>
    </form>
  </div>
</section>

<section class="card mb-3" id="dziennik" aria-labelledby="carLogH">
  <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <h2 class="h6 mb-0" id="carLogH">Dziennik wejść<?= $cf ? ' — jedna kartoteka' : ' — ostatnie 100' ?></h2>
    <form method="get" class="d-flex gap-2 align-items-center car-form">
      <label class="small fw-semibold" for="carCf">Nr kontaktu</label>
      <input type="number" class="form-control form-control-sm" id="carCf" name="contact" value="<?= $cf ?: '' ?>" min="1" style="width:7rem">
      <button class="btn btn-sm btn-crm-outline">Pokaż</button>
      <?php if ($cf): ?><a class="btn btn-sm btn-link" href="<?= h($self) ?>#dziennik">Wszystkie</a><?php endif; ?>
    </form>
  </div>
  <div class="card-body">
    <?php if (!$log): ?><p class="car-muted mb-0">Brak wpisów.</p><?php else: ?>
    <div class="table-responsive">
      <table class="table table-sm car-tbl mb-0">
        <caption class="visually-hidden">Wejścia w kartoteki, najnowsze pierwsze</caption>
        <thead><tr><th scope="col">Kiedy</th><th scope="col">Kartoteka</th><th scope="col">Kto</th><th scope="col">Cel</th><th scope="col">Otwarć</th><th scope="col">W portalu</th></tr></thead>
        <tbody>
        <?php foreach ($log as $l): $vis = (int)$l['visible']; ?>
        <tr>
          <td class="text-nowrap"><?= h(date('d.m.Y H:i', strtotime((string)$l['created_at']))) ?></td>
          <td><a href="<?= h(APP_URL . '/crm/contact/view.php?id=' . (int)$l['contact_id']) ?>"><?= h((string)($l['imie_nazwisko'] ?? ('#' . (int)$l['contact_id']))) ?></a></td>
          <td><?= h((string)$l['user_name']) ?></td>
          <td><?= h((string)$l['reason_label']) ?><?php if ((string)$l['reason_text'] !== ''): ?><div class="small car-muted"><?= h((string)$l['reason_text']) ?></div><?php endif; ?></td>
          <td><?= (int)$l['views'] ?></td>
          <td class="text-nowrap">
            <form method="post" class="d-inline">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_op" value="visible">
              <input type="hidden" name="log_id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="contact" value="<?= $cf ?>">
              <input type="hidden" name="on" value="<?= $vis ? '' : '1' ?>">
              <span class="me-1"><?= $vis ? 'widoczne' : 'ukryte' ?></span>
              <button class="btn btn-sm btn-crm-outline py-0 px-2"><?= $vis ? 'Ukryj' : 'Pokaż' ?><span class="visually-hidden"> wejście z <?= h(date('d.m.Y H:i', strtotime((string)$l['created_at']))) ?></span></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</section>
<?php include __DIR__ . '/_nav_end.php'; ?>
<?php include __DIR__ . '/../includes/footer_crm.php'; ?>
