<?php
/**
 * modules/edok_przeniesienia/view/index.php — rejestr przeniesień kosztów EODoK.
 * Zmienne: $rows, $saldo (nazwa działania => zmiana kwoty), $ym, $anul, $canMove.
 */
$fmt = fn(float $v) => number_format($v, 2, ',', ' ');
$self = APP_URL . '/modules/edok_przeniesienia/router.php';
$q = fn(array $o) => $self . '?' . http_build_query(array_filter(array_merge(['ym' => $ym, 'anulowane' => $anul ? 1 : ''], $o), fn($v) => $v !== '' && $v !== null));
$prev = date('Y-m', strtotime(($ym ?: date('Y-m')) . '-01 -1 month'));
$next = date('Y-m', strtotime(($ym ?: date('Y-m')) . '-01 +1 month'));
?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
  <h1 class="h4 mb-0"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Przeniesienia kosztów</h1>
  <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> EODoK</a>
</div>

<?= flash_html() ?>

<p class="text-muted small">Koszt dokumentu przenosisz albo anulujesz przeniesienie na karcie dokumentu („Przenieś koszt”) albo dla wielu dokumentów naraz z listy EODoK. Dekretacja na dokumencie zostaje, a zestawienia liczą koszt według przeniesień.</p>

<form method="get" class="d-flex flex-wrap align-items-end gap-2 mb-3 p-2 border bg-light">
  <a class="btn btn-sm btn-outline-secondary" href="<?= h($q(['ym' => $prev])) ?>" aria-label="Poprzedni miesiąc">‹</a>
  <div>
    <label class="form-label small fw-semibold mb-1" for="prz_ym">Miesiąc wpisu</label>
    <input type="month" class="form-control form-control-sm" id="prz_ym" name="ym" value="<?= h($ym) ?>">
  </div>
  <a class="btn btn-sm btn-outline-secondary" href="<?= h($q(['ym' => $next])) ?>" aria-label="Następny miesiąc">›</a>
  <div class="form-check mb-1">
    <input class="form-check-input" type="checkbox" id="prz_anul" name="anulowane" value="1" <?= $anul ? 'checked' : '' ?>>
    <label class="form-check-label small" for="prz_anul">Pokaż anulowane</label>
  </div>
  <button type="submit" class="btn btn-sm btn-primary">Pokaż</button>
  <a href="<?= h($self) ?>" class="btn btn-sm btn-outline-secondary">Wszystkie</a>
</form>

<?php if ($saldo): ?>
<h2 class="h6">Zmiana kosztów według działania</h2>
<div class="table-responsive mb-4" style="max-width:640px">
  <table class="table table-sm align-middle">
    <thead><tr><th>Działanie</th><th class="text-end">Zmiana</th></tr></thead>
    <tbody>
    <?php foreach ($saldo as $l => $v): if (abs($v) < 0.005) continue; ?>
      <tr><td><?= h($l) ?></td><td class="text-end font-monospace fw-semibold" style="color:<?= $v < 0 ? '#a20025' : '#007a00' ?>"><?= $v > 0 ? '+' : '' ?><?= $fmt($v) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if (!$rows): ?>
<div class="text-center text-muted py-5 border bg-white">Brak przeniesień<?= $ym ? ' w tym miesiącu' : '' ?>.</div>
<?php else: ?>
<div class="table-responsive">
  <table class="table table-hover table-sm align-middle" style="font-size:.88rem">
    <thead class="table-light">
      <tr><th>Data</th><th>Dokument</th><th>Skąd</th><th>Dokąd</th><th class="text-end">Kwota</th><th>Uzasadnienie</th><th>Kto</th></tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r): $an = !empty($r['anulowane_at']); ?>
      <tr class="<?= $an ? 'text-muted' : '' ?>">
        <td class="text-nowrap"><?= h(date('d.m.Y H:i', strtotime($r['created_at']))) ?></td>
        <td><a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$r['doc_id'] ?>#przeniesienia" class="fw-semibold"><?= h($r['number'] ?? ('#' . $r['doc_id'])) ?></a><div class="small text-muted"><?= h((string)($r['kontrahent_nazwa'] ?: $r['title'])) ?></div></td>
        <td><?= h(edokPrzLabel($r['rodzaj_z'], $r['projekt_z'])) ?></td>
        <td><?= h(edokPrzLabel($r['rodzaj_do'], $r['projekt_do'])) ?></td>
        <td class="text-end font-monospace fw-semibold text-nowrap"><?= $an ? '<s>' : '' ?><?= $fmt((float)$r['kwota']) ?> <?= h($r['waluta']) ?><?= $an ? '</s>' : '' ?></td>
        <td class="small"><?= h($r['uzasadnienie']) ?><?php if ($an): ?><div><span class="badge text-bg-secondary">anulowane</span> <?= h($r['anulowane_kto']) ?>: <?= h($r['anulowane_powod']) ?></div><?php endif; ?></td>
        <td class="small"><?= h($r['creator_name']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
