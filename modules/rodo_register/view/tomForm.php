<?php
/** Edycja środka technicznego / organizacyjnego. Zmienne: $t, $acts (czynności), $sel (id powiązanych). */
$PAGE_TITLE = $t['id'] ? 'Środek: ' . $t['nazwa'] : 'Nowy środek'; $active = 'rodo.toms';
include __DIR__ . '/_head.php';
?>
<form method="post" action="<?= h(route('rodo.tom.save', ['id' => (int)$t['id']])) ?>" class="row g-3"><?= csrf_field() ?>
  <div class="col-lg-7">
    <div class="mb-3"><label class="form-label" for="t-n">Nazwa środka <span aria-hidden="true">*</span></label><input class="form-control" id="t-n" name="nazwa" required aria-required="true" maxlength="200" value="<?= h($t['nazwa']) ?>"></div>
    <div class="mb-3"><label class="form-label" for="t-o">Opis (jak działa, gdzie)</label><textarea class="form-control" id="t-o" name="opis" rows="3"><?= h($t['opis']) ?></textarea></div>
    <div class="row g-2">
      <div class="col-sm-4"><label class="form-label" for="t-t">Rodzaj</label><select class="form-select" id="t-t" name="typ"><?php foreach (['techniczny', 'organizacyjny'] as $o): ?><option<?= $t['typ'] === $o ? ' selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-4"><label class="form-label" for="t-s">Stan wdrożenia</label><select class="form-select" id="t-s" name="status"><?php foreach (RODO_TOM_STATUS as $k => $l): ?><option value="<?= $k ?>"<?= $t['status'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-4"><label class="form-label" for="t-r">Odpowiedzialny</label><input class="form-control" id="t-r" name="odpowiedzialny" value="<?= h($t['odpowiedzialny']) ?>"></div>
    </div>
    <div class="form-check mt-3"><input class="form-check-input" type="checkbox" id="t-p" name="przeglad" value="1"><label class="form-check-label" for="t-p">Oznacz jako przejrzany dzisiaj<?= $t['przeglad_at'] ? ' (ostatnio ' . h($t['przeglad_at']) . ')' : '' ?></label></div>
    <div class="mt-3"><button class="btn btn-primary" type="submit">Zapisz</button> <a class="btn btn-link" href="<?= h(route('rodo.toms')) ?>">Wróć</a></div>
  </div>
  <div class="col-lg-5">
    <fieldset><legend class="h6">Czynności objęte środkiem</legend>
      <div style="max-height:26rem;overflow:auto">
      <?php foreach ($acts as $a): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="czynnosci[]" value="<?= (int)$a['id'] ?>" id="ta-<?= (int)$a['id'] ?>"<?= in_array((int)$a['id'], $sel, true) ? ' checked' : '' ?>><label class="form-check-label" for="ta-<?= (int)$a['id'] ?>"><?= h($a['zbior']) ?></label></div><?php endforeach; ?>
      </div>
    </fieldset>
  </div>
</form>
<?php if ($t['id']): ?>
<form method="post" action="<?= h(route('rodo.tom.delete', ['id' => (int)$t['id']])) ?>" class="mt-3" onsubmit="return confirm('Usunąć ten środek z katalogu? Zniknie też z powiązanych czynności.')"><?= csrf_field() ?>
  <button class="btn btn-outline-danger btn-sm" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Usuń środek</button></form>
<?php endif; ?>
<?php include __DIR__ . '/_foot.php'; ?>
