<?php
/** modules/umowyWeryfikacja/view/show.php — karta umowy. Zmienne: $row, $env (koperta podpisu albo null), $signers, $tplId. */
$PAGE_TITLE = (string)$row['numer_umowy'];
include dirname(__DIR__, 3) . '/includes/header.php';
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
?>
<div class="container-fluid py-3" style="max-width:1000px">
  <p class="mb-2"><a href="<?= h(route('wu.index')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Weryfikacja ulg i uprawnień</a></p>
  <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-3">
    <div>
      <h1 class="h4 mb-1">Umowa <?= h($row['numer_umowy']) ?></h1>
      <div class="small text-secondary d-flex flex-wrap gap-2 align-items-center"><?= status_badge((string)$row['status']) ?>
        <span>RU <b class="font-monospace"><?= h((string)$row['nr_rejestru']) ?></b></span><span>opiekun: <?= h($row['opiekun']) ?></span></div>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <?php if ($env && $env['final_path']): ?><a class="btn btn-success btn-sm" href="<?= h(APP_URL) ?>/podpis/panel/<?= (int)$env['id'] ?>/plik?co=podpisany&amp;pobierz=1"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> Podpisany PDF</a><?php endif; ?>
      <?php if ($env): ?><a class="btn btn-outline-primary btn-sm" href="<?= h(APP_URL) ?>/podpis/panel/<?= (int)$env['id'] ?>"><i class="bi bi-pen" aria-hidden="true"></i> Podpis i dziennik</a><?php endif; ?>
      <?php if ($row['gen_doc_id']): ?><a class="btn btn-outline-secondary btn-sm" href="<?= h(APP_URL) ?>/generator/view.php?id=<?= (int)$row['gen_doc_id'] ?>"><i class="bi bi-file-earmark-text" aria-hidden="true"></i> Treść umowy</a><?php endif; ?>
      <?php if ($tplId && in_array($row['status'], ['anulowana', 'wygasła'], true) && $row['gen_doc_id']): ?>
        <a class="btn btn-outline-primary btn-sm" href="<?= h(APP_URL) ?>/kreator-umow/<?= (int)$tplId ?>?doc=<?= (int)$row['gen_doc_id'] ?>"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Popraw i wyślij ponownie</a>
      <?php endif; ?>
    </div>
  </div>
  <dl class="row">
    <dt class="col-sm-4">Strona umowy</dt><dd class="col-sm-8"><?= h($row['strona_umowy']) ?> — wariant <?= h($row['wariant']) ?> (<?= $row['wariant'] === 'B' ? 'rodzic albo opiekun prawny małoletniego' : 'pełnoletni Beneficjent' ?>)</dd>
    <dt class="col-sm-4">Kontakt</dt><dd class="col-sm-8"><?= h($row['email']) ?><?= $row['telefon'] !== '' ? ' · ' . h($row['telefon']) : '' ?></dd>
    <dt class="col-sm-4">Beneficjent</dt><dd class="col-sm-8"><?= h($row['beneficjent']) ?></dd>
    <dt class="col-sm-4">Oferta</dt><dd class="col-sm-8"><?= h($row['program'] ?: '—') ?><?= $row['partner'] !== '' ? ' · Partner: ' . h($row['partner']) : '' ?></dd>
    <dt class="col-sm-4">Data zawarcia</dt><dd class="col-sm-8"><?= $row['data_zawarcia'] ? h(date('d.m.Y', (int)strtotime((string)$row['data_zawarcia']))) : '—' ?></dd>
  </dl>
  <?php if ($env): ?>
    <h2 class="h5">Podpisy</h2>
    <ul class="list-group mb-3">
      <?php foreach ($signers as $s): ?>
        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2"><span><?= (int)$s['ord'] ?>. <?= h($s['name']) ?><?= $s['role_label'] !== '' ? ' <span class="small text-secondary">· ' . h($s['role_label']) . '</span>' : '' ?></span>
          <span class="small"><?= h(ESign::SIGNER_STATUSES[$s['status']] ?? $s['status']) ?><?= $s['signed_at'] ? ' · ' . h($fmt($s['signed_at'])) : '' ?></span></li>
      <?php endforeach; ?>
    </ul>
    <p class="small text-secondary">Koperta <?= h($env['public_code']) ?>: <?= h(ESign::STATUSES[$env['status']] ?? $env['status']) ?>.</p>
  <?php else: ?>
    <p class="text-secondary">Umowa nie została jeszcze wysłana do podpisu.</p>
  <?php endif; ?>
</div>
<?php include dirname(__DIR__, 3) . '/includes/footer.php';
