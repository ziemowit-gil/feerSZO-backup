<?php
/** modules/contractWizard/view/index.php — wybór wzoru. Zmienne: $byCat (kategoria => wzory), $flash. */
$PAGE_TITLE = 'Kreator umów';
include dirname(__DIR__, 3) . '/includes/header.php';
?>
<div class="container-fluid py-3" style="max-width:1100px">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
    <h1 class="h3 mb-0"><i class="bi bi-magic" aria-hidden="true"></i> Kreator umów</h1>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-outline-secondary btn-sm" href="<?= h(APP_URL) ?>/podpis/panel"><i class="bi bi-pen" aria-hidden="true"></i> Dokumenty w podpisie</a>
      <?php if (is_admin()): ?><a class="btn btn-outline-secondary btn-sm" href="<?= h(APP_URL) ?>/generator/templates.php"><i class="bi bi-file-earmark-plus" aria-hidden="true"></i> Wzory</a><?php endif; ?>
    </div>
  </div>
  <p class="text-secondary">Wybierz wzór. Kreator przeprowadzi Cię przez jego pola krok po kroku, pokaże gotową treść i wyśle umowę do podpisu w formie dokumentowej (link e-mailem, kod SMS albo e-mail, na końcu pieczęć systemowa).</p>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?> small" role="status"><?= h($flash['msg']) ?></div><?php endif; ?>
  <?php if (!$byCat): ?>
    <div class="alert alert-info">Nie ma jeszcze aktywnych wzorów.<?php if (is_admin()): ?> <a href="<?= h(APP_URL) ?>/generator/templates.php">Dodaj wzór</a> — dowolna treść z polami <code>{{nazwa_pola}}</code>.<?php endif; ?></div>
  <?php endif; ?>
  <?php foreach ($byCat as $cat => $list): ?>
    <h2 class="h5 mt-4"><?= h($cat) ?></h2>
    <div class="row g-3">
      <?php foreach ($list as $t): ?>
        <div class="col-md-6 col-lg-4">
          <div class="card h-100 shadow-sm"><div class="card-body d-flex flex-column">
            <h3 class="h6 card-title"><?= h($t['name']) ?></h3>
            <?php if (trim((string)$t['description']) !== ''): ?><p class="card-text small text-secondary"><?= h(mb_strimwidth((string)$t['description'], 0, 180, '…')) ?></p><?php endif; ?>
            <a class="btn btn-primary btn-sm mt-auto align-self-start stretched-link" href="<?= h(route('cw.form', ['tpl' => (int)$t['id']])) ?>">Utwórz<span class="visually-hidden">: <?= h($t['name']) ?></span></a>
          </div></div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
</div>
<?php include_once dirname(__DIR__, 2) . '/eSign/view/_busy.php'; ?>
<?php include dirname(__DIR__, 3) . '/includes/footer.php';
