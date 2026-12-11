<?php
/** Katalog środków technicznych i organizacyjnych (art. 32). Zmienne: $rows. */
$PAGE_TITLE = 'Środki techniczne i organizacyjne'; $active = 'rodo.toms';
include __DIR__ . '/_head.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
  <p class="text-muted mb-0" style="max-width:44rem">Katalog środków bezpieczeństwa (art. 32 RODO). Każdy środek przypisujesz do czynności przetwarzania — w formularzu czynności albo tutaj.</p>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-secondary btn-sm" href="<?= h(route('rodo.report.csv', ['typ' => 'toms'])) ?>"><i class="bi bi-download" aria-hidden="true"></i> CSV</a>
    <a class="btn btn-outline-secondary btn-sm" href="<?= h(route('rodo.report.pdf', ['typ' => 'toms'])) ?>"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> PDF</a>
    <a class="btn btn-primary btn-sm" href="<?= h(route('rodo.tom', ['id' => 0])) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nowy środek</a>
  </div>
</div>
<div class="table-responsive"><table class="table table-sm align-middle"><caption class="visually-hidden">Środki techniczne i organizacyjne</caption>
<thead><tr><th scope="col">Środek</th><th scope="col">Rodzaj</th><th scope="col">Stan wdrożenia</th><th scope="col">Odpowiedzialny</th><th scope="col">Czynności</th><th scope="col">Przegląd</th></tr></thead><tbody>
<?php foreach ($rows as $t): ?><tr>
  <td><a href="<?= h(route('rodo.tom', ['id' => $t['id']])) ?>"><?= h($t['nazwa']) ?></a><?php if ($t['opis'] !== ''): ?><br><span class="small text-muted"><?= h($t['opis']) ?></span><?php endif; ?></td>
  <td><?= h($t['typ']) ?></td>
  <td><span class="badge <?= ['wdrozony' => 'text-bg-success', 'czesciowo' => 'text-bg-warning', 'planowany' => 'text-bg-secondary'][$t['status']] ?? 'text-bg-light' ?>"><?= h(RODO_TOM_STATUS[$t['status']] ?? $t['status']) ?></span></td>
  <td><?= h($t['odpowiedzialny'] ?: '—') ?></td><td><?= (int)$t['czynnosci'] ?></td><td class="small"><?= h($t['przeglad_at'] ?: '—') ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="6" class="text-muted">Brak środków w katalogu.</td></tr><?php endif; ?>
</tbody></table></div>
<?php include __DIR__ . '/_foot.php'; ?>
