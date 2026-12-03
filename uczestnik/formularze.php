<?php
/** uczestnik/formularze.php — aktywne formularze CRM (zapisy, zgłoszenia) wybrane w ustawieniach portalu. */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('formularze')) { header('Location: index.php'); exit; }
$sel = json_decode(crm_setting('crm_portal_forms'), true) ?: [];
$forms = $sel ? db_all("SELECT slug, title, description FROM crm_web_forms WHERE is_active=1 AND id IN (" . implode(',', array_map('intval', $sel)) . ") ORDER BY title") : [];
portal_page_start('Zapisy i formularze', $c);
?>
<?php if ($forms): ?>
<div class="row g-3"><?php foreach ($forms as $f): ?>
  <div class="col-md-6"><a class="pu-tile" href="<?= h(APP_URL . '/crm/form/index.php?slug=' . rawurlencode($f['slug'])) ?>"><i class="bi bi-ui-checks" aria-hidden="true"></i>
    <span><strong><?= h($f['title']) ?></strong><small><?= h(mb_strimwidth(strip_tags((string)$f['description']), 0, 160, '…')) ?></small></span></a></div>
<?php endforeach; ?></div>
<?php else: ?><p class="pu-muted">Teraz nie ma otwartych zapisów.</p><?php endif; ?>
<?php portal_page_end();
