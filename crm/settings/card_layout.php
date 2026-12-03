<?php
/**
 * crm/settings/card_layout.php — Układ karty kontaktu (dla wszystkich użytkowników).
 * Sam układ ustawia się na karcie kontaktu przyciskiem „Układ karty” (assets/js/crm-card-layout.js);
 * tu jest opis, stan obu wariantów, przejście do edycji na przykładowej kartotece i przywracanie standardu.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_card_layout.php';
require_login();
require_module_enabled('crm_enabled', 'CRM');
crm_require('settings', 'write');
crm_migrate();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset(CRM_CARD_VARIANTS[$_POST['reset'] ?? ''])) {
    csrf_check();
    crm_card_layout_save($_POST['reset'], null);
    flash_set('success', 'Przywrócono standardowy układ karty: ' . CRM_CARD_VARIANTS[$_POST['reset']] . '.');
    header('Location: ' . APP_URL . '/crm/settings/card_layout.php'); exit;
}

$org_types = array_keys(array_filter(CRM_CONTACT_TYPES, fn($t) => !empty($t['org_like'])));
$sample = [];
foreach (CRM_CARD_VARIANTS as $v => $l) {
    $in = $org_types ? implode(',', array_fill(0, count($org_types), '?')) : "''";
    $sql = "SELECT id, imie_nazwisko FROM crm_contacts WHERE crm_active=1 AND type " . ($v === 'org' ? 'IN' : 'NOT IN') . " ($in) ORDER BY updated_at DESC LIMIT 1";
    $sample[$v] = db_one($sql, $org_types) ?: null;
}

$PAGE_TITLE = 'CRM — Układ karty kontaktu';
include dirname(__DIR__) . '/includes/header_crm.php';
require __DIR__ . '/_nav.php';
?>
<h1 class="h5 mb-1"><i class="bi bi-layout-text-window-reverse me-2" aria-hidden="true"></i>Układ karty kontaktu</h1>
<p class="small text-body-secondary mb-3">Kolejność i widoczność zakładek, zakładka otwierana na start, kolejność paneli w zakładkach,
  jedna albo dwie kolumny i panele ukryte dla wszystkich. Osobny układ dla osób i dla podmiotów.
  Ustawia się go na karcie kontaktu przyciskiem <strong>„Układ karty”</strong> — zmiany widać od razu, zapis obowiązuje wszystkich użytkowników.
  Każdy użytkownik może dodatkowo zwinąć albo ukryć panel tylko u siebie.</p>
<div class="row g-3">
<?php foreach (CRM_CARD_VARIANTS as $v => $l): $lay = crm_card_layout_get($v); ?>
  <div class="col-md-6"><section class="card h-100" aria-labelledby="cl_<?= $v ?>"><div class="card-body">
    <h2 class="h6" id="cl_<?= $v ?>"><?= h($l) ?></h2>
    <?php if ($lay): ?>
    <ul class="small mb-3">
      <li>Kolejność zakładek: <?= $lay['tabs'] ? h(implode(' → ', $lay['tabs'])) : 'standardowa' ?></li>
      <li>Ukryte zakładki: <?= $lay['hidden_tabs'] ? h(implode(', ', $lay['hidden_tabs'])) : 'brak' ?></li>
      <li>Zakładka na start: <?= $lay['def'] !== '' ? h($lay['def']) : 'standardowa (Aktywność)' ?></li>
      <li>Panele ukryte dla wszystkich: <?= count($lay['hidden_panels']) ?></li>
    </ul>
    <?php else: ?><p class="small text-body-secondary mb-3">Układ standardowy.</p><?php endif; ?>
    <div class="d-flex flex-wrap gap-2">
      <?php if ($sample[$v]): ?>
      <a class="btn btn-crm-primary btn-sm" href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$sample[$v]['id'] ?>&amp;layout_edit=1">Edytuj na karcie: <?= h($sample[$v]['imie_nazwisko']) ?></a>
      <?php else: ?><span class="small text-body-secondary">Brak kartoteki tego rodzaju do podglądu.</span><?php endif; ?>
      <?php if ($lay): ?>
      <form method="post" onsubmit="return confirm('Przywrócić standardowy układ dla wszystkich?')"><?= csrf_field() ?><input type="hidden" name="reset" value="<?= $v ?>">
        <button class="btn btn-link btn-sm">Przywróć standardowy</button></form>
      <?php endif; ?>
    </div>
  </div></section></div>
<?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/_nav_end.php'; ?>
<?php include __DIR__ . '/../includes/footer_crm.php'; ?>
