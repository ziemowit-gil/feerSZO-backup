<?php
/**
 * crm/campaign/_off_gate.php — gdy kampanie mailowe są wyłączone (realizuje je Mautic),
 * każdy ekran kampanii pokazuje tylko informację i drogę do Mautica (crm/paths.php).
 * Administrator może je tu włączyć z powrotem.
 */
if (!crm_campaigns_off()) return;
$PAGE_TITLE = 'CRM — Kampanie mailowe wyłączone';
include dirname(__DIR__) . '/includes/header_crm.php';
?>
<div class="container-fluid px-0" style="max-width:44rem">
  <h1 class="h5 mb-2"><i class="bi bi-megaphone me-2" aria-hidden="true"></i>Kampanie mailowe są wyłączone</h1>
  <p>Wysyłki masowe, newslettery i serie wiadomości realizuje <strong>Mautic</strong>. W CRM zapisujesz do nich osoby
    z kartoteki, a otwarcia, kliknięcia i zapisy wracają na kartę kontaktu.</p>
  <p class="d-flex flex-wrap gap-2">
    <a class="btn btn-crm-primary btn-sm" href="<?= APP_URL ?>/crm/paths.php"><i class="bi bi-signpost-split me-1" aria-hidden="true"></i>Ścieżki komunikacji (Mautic)</a>
    <a class="btn btn-crm-outline btn-sm" href="<?= APP_URL ?>/crm/communicate.php"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij pojedynczą wiadomość</a>
  </p>
  <?php if (is_admin()): ?>
  <form method="post" action="<?= APP_URL ?>/crm/campaign/toggle.php" class="mt-4 pt-3 border-top">
    <?= csrf_field() ?><input type="hidden" name="off" value="0">
    <p class="small text-body-secondary mb-2">Dotychczasowe kampanie i ich statystyki zostały w bazie. Po włączeniu wrócą menu i wysyłka.</p>
    <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-toggle-on me-1" aria-hidden="true"></i>Włącz kampanie mailowe w CRM</button>
  </form>
  <?php endif; ?>
</div>
<?php include dirname(__DIR__) . '/includes/footer_crm.php'; exit;
