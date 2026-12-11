<?php
/** Polityka bezpieczeństwa — wersje i akceptacje. Zmienne: $rows, $cur, $stats, $edit. */
$PAGE_TITLE = 'Polityka bezpieczeństwa'; $active = 'rodo.policies';
include __DIR__ . '/_head.php';
?>
<?php if ($edit): ?>
<form method="post" action="<?= h(route('rodo.policy.save', ['id' => (int)$edit['id']])) ?>" style="max-width:56rem"><?= csrf_field() ?>
  <h2 class="h5"><?= $edit['id'] ? 'Szkic wersji ' . h($edit['wersja']) : 'Nowa wersja polityki' ?></h2>
  <div class="row g-2 mb-3">
    <div class="col-sm-3"><label class="form-label" for="p-w">Wersja *</label><input class="form-control" id="p-w" name="wersja" required aria-required="true" maxlength="30" value="<?= h($edit['wersja']) ?>" placeholder="np. 2.0" aria-describedby="p-w-h"><div class="form-text" id="p-w-h">Numer musi być nowy.</div></div>
    <div class="col-sm-6"><label class="form-label" for="p-t">Tytuł *</label><input class="form-control" id="p-t" name="tytul" required aria-required="true" maxlength="200" value="<?= h($edit['tytul']) ?>"></div>
    <div class="col-sm-3"><label class="form-label" for="p-d">Kogo dotyczy</label><select class="form-select" id="p-d" name="dotyczy"><?php foreach (SecurityPolicy::SCOPES as $k => $l): ?><option value="<?= h($k) ?>"<?= $edit['dotyczy'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  </div>
  <label class="form-label" for="p-c">Treść *</label>
  <textarea class="form-control mb-3" id="p-c" name="tresc" rows="18" required aria-required="true"><?= h($edit['tresc']) ?></textarea>
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-outline-primary" type="submit" name="akcja" value="szkic">Zapisz szkic</button>
    <button class="btn btn-primary" type="submit" name="akcja" value="publikuj" onclick="return confirm('Opublikować tę wersję? Każda osoba w zakresie będzie musiała ją zaakceptować przy najbliższym wejściu do SZO. Opublikowanej wersji nie można zmienić.')">Opublikuj</button>
    <a class="btn btn-link" href="<?= h(route('rodo.policies')) ?>">Anuluj</a>
  </div>
</form>
<?php else: ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <p class="text-muted mb-0" style="max-width:44rem">Każda opublikowana wersja wymaga akceptacji przy logowaniu (data, IP, przeglądarka). Akceptacje trafiają też do historii zgód i dziennika RODO.</p>
  <a class="btn btn-primary btn-sm" href="<?= h(route('rodo.policies', ['nowa' => 1])) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nowa wersja</a>
</div>
<?php if ($cur && $stats): ?>
<section class="card card-body mb-3" aria-labelledby="pol-cur">
  <h2 class="h5" id="pol-cur">Obowiązuje: <?= h($cur['tytul']) ?>, wersja <?= h($cur['wersja']) ?> <span class="small text-muted">od <?= h(substr((string)$cur['opublikowano_at'], 0, 10)) ?> · <?= h(SecurityPolicy::SCOPES[$cur['dotyczy']] ?? $cur['dotyczy']) ?></span></h2>
  <p class="mb-2">Zaakceptowało <strong><?= count($stats['ok']) ?></strong> z <?= (int)$stats['wymagane'] ?> kont. <a href="<?= h(APP_URL . SecurityPolicy::URL . '?podglad=1') ?>" target="_blank" rel="noopener">Podgląd strony akceptacji<span class="visually-hidden"> (nowa karta)</span></a></p>
  <div class="row g-3">
    <div class="col-md-6"><h3 class="h6">Brak akceptacji (<?= count($stats['brak']) ?>)</h3>
      <ul class="small mb-0"><?php foreach ($stats['brak'] as $u): ?><li><?= h($u['name'] ?: $u['email']) ?></li><?php endforeach; ?><?php if (!$stats['brak']): ?><li class="text-muted">wszyscy zaakceptowali</li><?php endif; ?></ul></div>
    <div class="col-md-6"><h3 class="h6">Zaakceptowali</h3>
      <ul class="small mb-0"><?php foreach ($stats['ok'] as $u): ?><li><?= h($u['name'] ?: $u['email']) ?> — <?= h($u['accepted_at']) ?></li><?php endforeach; ?></ul></div>
  </div>
</section>
<?php else: ?><div class="alert alert-info">Nie opublikowano jeszcze żadnej wersji polityki.</div><?php endif; ?>
<div class="table-responsive"><table class="table table-sm align-middle"><caption class="visually-hidden">Wersje polityki</caption>
<thead><tr><th scope="col">Wersja</th><th scope="col">Tytuł</th><th scope="col">Dotyczy</th><th scope="col">Opublikowano</th><th scope="col">Akceptacji</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?= h($r['wersja']) ?></td><td><?= h($r['tytul']) ?></td><td class="small"><?= h(SecurityPolicy::SCOPES[$r['dotyczy']] ?? $r['dotyczy']) ?></td>
  <td><?= $r['opublikowano_at'] ? h(substr((string)$r['opublikowano_at'], 0, 16)) : '<span class="badge text-bg-secondary">szkic</span>' ?></td><td><?= (int)$r['akceptacji'] ?></td>
  <td><?php if (!$r['opublikowano_at']): ?><a href="<?= h(route('rodo.policies', ['edytuj' => (int)$r['id']])) ?>">Edytuj<span class="visually-hidden"> wersję <?= h($r['wersja']) ?></span></a><?php endif; ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="6" class="text-muted">Brak wersji.</td></tr><?php endif; ?>
</tbody></table></div>
<?php endif; ?>
<?php include __DIR__ . '/_foot.php'; ?>
