<?php
/** modules/umowyWeryfikacja/view/index.php — lista umów „Weryfikacja ulg i uprawnień”. Zmienne: $list, $q, $status, $tplId. */
$PAGE_TITLE = 'Weryfikacja ulg i uprawnień';
include dirname(__DIR__, 3) . '/includes/header.php';
$fmt = fn($d) => $d ? date('d.m.Y', (int)strtotime((string)$d)) : '';
$statuses = ['projekt', 'do podpisu', 'podpisana', 'anulowana', 'wygasła'];
?>
<div class="container-fluid py-3" style="max-width:1200px">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
    <h1 class="h3 mb-0"><i class="bi bi-patch-check" aria-hidden="true"></i> Weryfikacja ulg i uprawnień</h1>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-outline-secondary btn-sm" href="<?= h(APP_URL) ?>/contracts/rejestr.php?typ=weryfikacja"><i class="bi bi-journal-text" aria-hidden="true"></i> W Rejestrze Umów</a>
      <?php if ($tplId): ?><a class="btn btn-primary btn-sm" href="<?= h(APP_URL) ?>/kreator-umow/<?= (int)$tplId ?>"><i class="bi bi-magic" aria-hidden="true"></i> Nowa umowa</a><?php endif; ?>
    </div>
  </div>
  <p class="text-secondary">Umowy o weryfikację uprawnienia i dostęp do ofert zniżkowych na oprogramowanie (Goodstack, TechSoup). Powstają w kreatorze umów i idą do podpisu w formie dokumentowej (link e-mailem, kod SMS, pieczęć systemowa). Numer WU i wpis w Rejestrze Umów nadaje system przy wysyłce do podpisu.</p>
  <form method="get" action="<?= h(route('wu.index')) ?>" class="d-flex flex-wrap gap-2 align-items-end mb-3">
    <div><label class="form-label small mb-0" for="f-q">Szukaj</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= h($q) ?>" placeholder="osoba, numer, oferta"></div>
    <div><label class="form-label small mb-0" for="f-st">Status</label><select class="form-select form-select-sm" id="f-st" name="status"><option value="">wszystkie</option>
      <?php foreach ($statuses as $s): ?><option value="<?= h($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= h(contractStatusLabel($s)) ?></option><?php endforeach; ?></select></div>
    <button class="btn btn-outline-secondary btn-sm">Filtruj</button>
  </form>
  <?php if (!$list): ?>
    <p class="text-secondary">Nie ma jeszcze umów.<?php if ($tplId): ?> <a href="<?= h(APP_URL) ?>/kreator-umow/<?= (int)$tplId ?>">Utwórz pierwszą w kreatorze</a>.<?php endif; ?></p>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-sm align-middle">
    <caption class="visually-hidden">Umowy „Weryfikacja ulg i uprawnień”</caption>
    <thead><tr><th scope="col">Numer</th><th scope="col">RU</th><th scope="col">Strona umowy</th><th scope="col">Beneficjent</th><th scope="col">Oferta</th><th scope="col">Data</th><th scope="col">Status</th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): ?>
      <tr>
        <td><a href="<?= h(route('wu.show', ['id' => (int)$r['id']])) ?>"><?= $r['numer_umowy'] !== '' ? h($r['numer_umowy']) : 'wycofana #' . (int)$r['id'] ?></a></td>
        <td class="small font-monospace"><?= h((string)$r['nr_rejestru']) ?></td>
        <td><?= h($r['strona_umowy']) ?><div class="small text-secondary">wariant <?= h($r['wariant']) ?><?= $r['wariant'] === 'B' ? ' — rodzic/opiekun' : '' ?></div></td>
        <td><?= h($r['beneficjent']) ?></td>
        <td class="small"><?= h(trim($r['program'] . ($r['partner'] !== '' ? ' · ' . $r['partner'] : ''), ' ·')) ?></td>
        <td class="small"><?= h($fmt($r['data_zawarcia'])) ?></td>
        <td><?= status_badge((string)$r['status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>
</div>
<?php include_once dirname(__DIR__, 2) . '/eSign/view/_busy.php'; ?>
<?php include dirname(__DIR__, 3) . '/includes/footer.php';
