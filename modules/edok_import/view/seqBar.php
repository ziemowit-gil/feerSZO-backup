<?php
/**
 * Pasek „Opis po kolei” na karcie dokumentu EODoK (edok/view.php).
 * @var array $edokSeq edokImportSeqState()
 * @var int   $id      bieżący dokument
 */
$seqDone = in_array((int)$id, $edokSeq['done'], true);
?>
<nav class="alert alert-primary d-flex flex-wrap align-items-center gap-2 py-2 mb-3" aria-label="Opis dokumentów po kolei">
  <i class="bi bi-list-ol" aria-hidden="true"></i>
  <span><strong>Opis po kolei</strong><?= $edokSeq['label'] !== '' ? ' — ' . h($edokSeq['label']) : '' ?>:
    dokument <strong><?= $edokSeq['pos'] + 1 ?></strong> z <?= $edokSeq['total'] ?>
    <span class="text-muted">(opisane: <?= count($edokSeq['done']) ?>)</span>
    <?= $seqDone ? '<span class="badge bg-success ms-1">zapisany</span>' : '' ?></span>
  <span class="ms-auto d-flex gap-2">
    <?php if ($edokSeq['prev']): ?><a class="btn btn-sm btn-outline-primary" href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$edokSeq['prev'] ?>"><i class="bi bi-chevron-left" aria-hidden="true"></i> Poprzedni</a><?php endif; ?>
    <?php if ($edokSeq['next']): ?><a class="btn btn-sm btn-outline-primary" href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$edokSeq['next'] ?>">Pomiń, następny <i class="bi bi-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
    <form method="post" action="<?= APP_URL ?>/modules/edok_import/router.php?_route=/seq/end" class="d-inline">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <button class="btn btn-sm btn-outline-secondary">Zakończ</button>
    </form>
  </span>
</nav>
