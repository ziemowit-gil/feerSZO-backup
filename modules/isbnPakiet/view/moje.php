<?php
/** modules/isbnPakiet/view/moje.php — „Moje wnioski o ISBN” (zalogowani). Zmienne: $rows, $u. */
$pageTitle = 'Moje wnioski o ISBN';
include __DIR__ . '/_publicHead.php';
?>
<h1 class="h3 mb-3">Moje wnioski o ISBN</h1>
<?php if (!$rows): ?>
  <p>Nie masz jeszcze wniosków. <a href="<?= h(route('isbn.form')) ?>">Złóż wniosek o ISBN</a>.</p>
<?php else: ?>
  <div class="list-group mb-3">
    <?php foreach ($rows as $w): ?>
      <a class="list-group-item list-group-item-action d-flex flex-wrap justify-content-between gap-2" href="<?= h(IsbnCase::applicantUrl($w)) ?>">
        <span><b class="font-monospace"><?= h($w['nr']) ?></b> · <?= h($w['tytul'] ?: 'bez tytułu') ?><span class="d-block small text-body-secondary">Złożono <?= h(date('d.m.Y', (int)strtotime((string)$w['created_at']))) ?> · EZD <?= h($w['ezd_znak'] ?: '—') ?></span></span>
        <span><?= IsbnCase::badge((string)$w['status']) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
</main></body></html>
