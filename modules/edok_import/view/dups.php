<?php
/**
 * Raport: dokumenty już zapisane w EODoK, które wyglądają na tę samą fakturę.
 * @var array  $groups edokImportExistingDupGroups()
 * @var string $kier   przychod|wydatek
 */
$fmtDate = fn($d) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$d, $m) ? "{$m[3]}.{$m[2]}.{$m[1]}" : (string)$d;
?>
<div class="d-flex align-items-center flex-wrap mb-3 gap-2">
  <a href="<?= h(route('edokImport.index')) ?>" class="btn btn-sm btn-outline-secondary" aria-label="Wróć do importu faktur"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>
  <h1 class="h4 mb-0"><i class="bi bi-files" aria-hidden="true"></i> Możliwe duplikaty w EODoK</h1>
  <form method="get" action="<?= h(route('edokImport.dups')) ?>" class="ms-auto d-flex gap-2 align-items-center">
    <?= route_field('edokImport.dups') ?>
    <label for="dk" class="small mb-0">Faktury</label>
    <select id="dk" name="kierunek" class="form-select form-select-sm" onchange="this.form.submit()">
      <option value="przychod" <?= $kier === 'przychod' ? 'selected' : '' ?>>sprzedaży</option>
      <option value="wydatek" <?= $kier === 'wydatek' ? 'selected' : '' ?>>zakupowe</option>
    </select>
    <noscript><button class="btn btn-sm btn-outline-secondary">Pokaż</button></noscript>
  </form>
</div>

<?= flash_html() ?>

<?php if (!$groups): ?>
<div class="alert alert-success">Nie znaleziono duplikatów.</div>
<?php else: ?>
<p class="small text-muted">Znalezione grupy: <strong><?= count($groups) ?></strong>. Pomijane są dokumenty wycofane. Zbędny dokument wycofaj na jego karcie.</p>
<?php foreach ($groups as $i => $g): ?>
<section class="card shadow-sm mb-3" aria-labelledby="dg<?= $i ?>">
  <div class="card-header py-2"><h2 class="h6 mb-0" id="dg<?= $i ?>"><?= h($g['reason']) ?></h2></div>
  <div class="table-responsive">
    <table class="table table-sm mb-0 small align-middle">
      <thead class="table-light"><tr><th scope="col">Dokument</th><th scope="col">Nr faktury</th><th scope="col">Kontrahent</th><th scope="col">Wystawiona</th><th scope="col" class="text-end">Brutto</th><th scope="col">KSeF</th><th scope="col">Status</th></tr></thead>
      <tbody>
      <?php foreach ($g['docs'] as $d): ?>
        <tr>
          <td><a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$d['id'] ?>"><?= h($d['number']) ?></a></td>
          <td class="font-monospace"><?= h($d['nr_faktury']) ?></td>
          <td><?= h($d['kontrahent_nazwa']) ?><?= $d['kontrahent_nip'] ? '<br><span class="text-muted">NIP ' . h($d['kontrahent_nip']) . '</span>' : '' ?></td>
          <td class="text-nowrap"><?= h($fmtDate($d['data_wystawienia'])) ?></td>
          <td class="text-end font-monospace"><?= h($d['kwota_brutto']) ?></td>
          <td><?= $d['ksef_reference'] ? '<span class="badge bg-info text-dark">tak</span>' : '<span class="text-muted">nie</span>' ?></td>
          <td><?= h(EDOK_STATUSES[$d['status']]['label'] ?? $d['status']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endforeach; ?>
<?php endif; ?>
