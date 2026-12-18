<?php
/** Nagłówek widoków „Praktyki i Staże” (METRO). Zmienne: $PAGE_TITLE, $kicker (opcjonalnie). */
include dirname(__DIR__, 3) . '/includes/header.php';
panelMetroAssets('#1E6DFF');
require __DIR__ . '/_styles.php';
?>
<main class="pvm prk py-3 px-2" id="prk-main">
  <nav aria-label="Ścieżka" class="prk-crumbs">
    <a href="<?= h(route('praktyki.index')) ?>">Praktyki i staże</a><?php if (!empty($crumb)): ?> <span aria-hidden="true">›</span> <span aria-current="page"><?= h($crumb) ?></span><?php endif; ?>
  </nav>
  <div id="pv-live" class="visually-hidden" aria-live="polite"></div>
  <?php $fl = flash_html(); if ($fl !== ''): ?><div role="status"><?= $fl ?></div><?php endif; ?>
