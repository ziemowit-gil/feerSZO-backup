<?php
/**
 * crm/includes/cv/kursant_bar.php — pasek kursanta nad zakładkami karty kontaktu (2026-12-05): szybkie akcje
 * (kartoteka w TI, Ewidencja IS, zgłoszenia Helpdesku) i alerty z includes/crm_kursant.php.
 * Włączany w crm/contact/view.php; potrzebuje $contact, $c360, $_cv_k_alerts, $_cv_ewid_accs.
 */
if (!isset($contact, $c360)) { http_response_code(400); exit; }
$_kb_first = $c360['clients'][0] ?? null;
$_kb_email = trim((string)($contact['email'] ?? ''));
?>
<style>
.cv-kbar{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem;margin:0 0 .75rem}
.cv-kbar .btn{display:inline-flex;align-items:center;justify-content:center;gap:.35rem;text-align:center}
.cv-kalerts{list-style:none;padding:0;margin:0 0 .75rem;display:flex;flex-direction:column;gap:.4rem}
.cv-kalert{display:flex;align-items:center;gap:.6rem;padding:.55rem .8rem;border-radius:8px;font-size:.92rem}
.cv-kalert--danger{background:#FDE7E7;color:#8A1C1C}
.cv-kalert--warning{background:#FFF1D6;color:#5C3A00}
.cv-kalert a{color:inherit;font-weight:600}
</style>
<?php if ($_cv_k_alerts): ?>
<ul class="cv-kalerts" aria-label="Uwagi dotyczące kursanta">
  <?php foreach ($_cv_k_alerts as $_al): ?>
  <li class="cv-kalert cv-kalert--<?= h($_al['level']) ?>"><i class="bi bi-<?= h($_al['icon']) ?>" aria-hidden="true"></i>
    <span><?= h($_al['text']) ?><?php if (!empty($_al['href'])): ?> · <a href="<?= h($_al['href']) ?>" data-cv-tab-link>zobacz</a><?php endif; ?></span></li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>
<nav class="cv-kbar" aria-label="Szybkie akcje kursanta">
  <?php foreach ($c360['clients'] as $_kc): ?>
  <a class="btn btn-sm btn-outline-secondary" href="<?= h(APP_URL . '/karty30/clients/view.php?id=' . (int)$_kc['id']) ?>"><i class="bi bi-mortarboard" aria-hidden="true"></i>Kartoteka w TI<?= count($c360['clients']) > 1 ? ': ' . h((string)$_kc['name']) : '' ?></a>
  <?php endforeach; ?>
  <?php if (!empty($_cv_ewid_accs)): ?>
  <a class="btn btn-sm btn-outline-secondary" href="#cv-tab-ewidencja" data-cv-tab-link><i class="bi bi-person-vcard" aria-hidden="true"></i>Ewidencja IS</a>
  <?php endif; ?>
  <?php if ($_kb_email !== '' && function_exists('module_enabled') && module_enabled('helpdesk_enabled')): ?>
  <a class="btn btn-sm btn-outline-secondary" href="<?= h(APP_URL . '/helpdesk/index.php?q=' . rawurlencode($_kb_email)) ?>"><i class="bi bi-life-preserver" aria-hidden="true"></i>Zgłoszenia w Helpdesku</a>
  <?php endif; ?>
</nav>
<script>
document.querySelectorAll('[data-cv-tab-link]').forEach(function (a) {
  a.addEventListener('click', function (e) {
    var b = document.getElementById(a.getAttribute('href').slice(1) + '-btn');
    if (b && window.bootstrap) { e.preventDefault(); bootstrap.Tab.getOrCreateInstance(b).show(); b.scrollIntoView({block: 'nearest'}); b.focus(); }
  });
});
</script>
