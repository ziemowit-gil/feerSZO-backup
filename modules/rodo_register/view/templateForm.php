<?php
/**
 * Kreator wzoru raportu. Zmienne: $w (wzór albo null), $typ, $kol (zaznaczone kolumny), $f (filtry), $types (typ => tytuł).
 * Każdy rodzaj raportu ma własny zestaw kolumn i filtrów; widoczny jest tylko zestaw wybranego rodzaju.
 */
$PAGE_TITLE = $w ? 'Edycja wzoru raportu' : 'Nowy wzór raportu'; $active = 'rodo.reports';
include __DIR__ . '/_head.php';
?>
<form method="post" action="<?= h(route('rodo.template.save')) ?>" id="tplForm" style="max-width:52rem" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int)($w['id'] ?? 0) ?>">
  <h2 class="h6">1. Rodzaj raportu</h2>
  <div class="mb-3">
    <label class="form-label" for="tpl-typ">Raport</label>
    <select class="form-select" id="tpl-typ" name="typ">
      <?php foreach ($types as $k => $t): ?><option value="<?= h($k) ?>"<?= $k === $typ ? ' selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?>
    </select>
  </div>
  <?php foreach ($types as $k => $t): $sel = $k === $typ ? $kol : rodoSelectedCols($k, []); $ff = $k === $typ ? $f : []; ?>
  <div class="tpl-set" data-typ="<?= h($k) ?>"<?= $k === $typ ? '' : ' hidden' ?>>
    <fieldset class="mb-3">
      <legend class="h6">2. Kolumny</legend>
      <p class="small text-muted mb-2" id="kh-<?= h($k) ?>">Zaznacz co najmniej jedną kolumnę. Liczba porządkowa jest zawsze.</p>
      <div class="row row-cols-1 row-cols-sm-2 g-1">
      <?php foreach (RODO_REPORT_COLS[$k] as $ck => [$label]): ?>
        <div class="col"><div class="form-check">
          <input class="form-check-input" type="checkbox" name="kol[<?= h($k) ?>][]" value="<?= h($ck) ?>" id="k-<?= h($k . '-' . $ck) ?>"<?= in_array($ck, $sel, true) ? ' checked' : '' ?> aria-describedby="kh-<?= h($k) ?>">
          <label class="form-check-label" for="k-<?= h($k . '-' . $ck) ?>"><?= h($label) ?></label>
        </div></div>
      <?php endforeach; ?>
      </div>
    </fieldset>
    <?php $filters = rodoReportFilters($k); if ($filters): ?>
    <fieldset class="mb-3">
      <legend class="h6">3. Zakres (filtry)</legend>
      <div class="row g-2">
      <?php foreach ($filters as $fk => [$flabel, $opts]): ?>
        <div class="col-sm-6">
          <label class="form-label" for="f-<?= h($k . '-' . $fk) ?>"><?= h($flabel) ?></label>
          <select class="form-select" id="f-<?= h($k . '-' . $fk) ?>" name="f[<?= h($k) ?>][<?= h($fk) ?>]">
            <option value="">wszystkie</option>
            <?php foreach ($opts as $ov => $ol): ?><option value="<?= h((string)$ov) ?>"<?= (string)($ff[$fk] ?? '') === (string)$ov ? ' selected' : '' ?>><?= h($ol) ?></option><?php endforeach; ?>
          </select>
        </div>
      <?php endforeach; ?>
      </div>
    </fieldset>
    <?php endif; ?>
    <?php $choices = rodoRowChoices($k); if ($choices): $mine = $k === $typ ? $ids : []; ?>
    <fieldset class="mb-3">
      <legend class="h6">Pozycje</legend>
      <div class="form-check form-check-inline">
        <input class="form-check-input tpl-wybor" type="radio" name="wybor[<?= h($k) ?>]" id="w-all-<?= h($k) ?>" value="wszystkie"<?= $mine ? '' : ' checked' ?>>
        <label class="form-check-label" for="w-all-<?= h($k) ?>">Wszystkie (także dodane później)</label>
      </div>
      <div class="form-check form-check-inline">
        <input class="form-check-input tpl-wybor" type="radio" name="wybor[<?= h($k) ?>]" id="w-sel-<?= h($k) ?>" value="wybrane"<?= $mine ? ' checked' : '' ?>>
        <label class="form-check-label" for="w-sel-<?= h($k) ?>">Tylko wybrane</label>
      </div>
      <div class="row row-cols-1 row-cols-sm-2 g-1 mt-1 tpl-rows" style="max-height:18rem;overflow:auto"<?= $mine ? '' : ' hidden' ?>>
      <?php foreach ($choices as $rid => $rname): ?>
        <div class="col"><div class="form-check">
          <input class="form-check-input" type="checkbox" name="ids[<?= h($k) ?>][]" value="<?= (int)$rid ?>" id="r-<?= h($k) ?>-<?= (int)$rid ?>"<?= in_array($rid, $mine, true) ? ' checked' : '' ?>>
          <label class="form-check-label" for="r-<?= h($k) ?>-<?= (int)$rid ?>"><?= h($rname) ?></label>
        </div></div>
      <?php endforeach; ?>
      </div>
    </fieldset>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <h2 class="h6">4. Nazwa</h2>
  <div class="mb-2">
    <label class="form-label" for="tpl-nazwa">Nazwa wzoru <span aria-hidden="true">*</span></label>
    <input class="form-control" id="tpl-nazwa" name="nazwa" maxlength="200" required aria-required="true" aria-describedby="tpl-nazwa-err" value="<?= h($w['nazwa'] ?? '') ?>">
    <div class="invalid-feedback" id="tpl-nazwa-err">Podaj nazwę wzoru.</div>
  </div>
  <div class="mb-3">
    <label class="form-label" for="tpl-opis">Opis (opcjonalnie)</label>
    <input class="form-control" id="tpl-opis" name="opis" maxlength="1000" value="<?= h($w['opis'] ?? '') ?>">
  </div>
  <div class="alert alert-danger" id="tpl-err" role="alert" hidden>Zaznacz co najmniej jedną kolumnę.</div>
  <button type="submit" class="btn btn-primary"><i class="bi bi-save" aria-hidden="true"></i> Zapisz wzór</button>
  <a class="btn btn-outline-secondary" href="<?= h(route('rodo.reports')) ?>">Anuluj</a>
</form>
<script>
(function () {
  var f = document.getElementById('tplForm'), typ = document.getElementById('tpl-typ'), nazwa = document.getElementById('tpl-nazwa'), err = document.getElementById('tpl-err');
  var sets = f.querySelectorAll('.tpl-set');
  function show() {
    sets.forEach(function (s) {
      var on = s.getAttribute('data-typ') === typ.value;
      s.hidden = !on;
      s.querySelectorAll('input,select').forEach(function (el) { el.disabled = !on; });
    });
  }
  typ.addEventListener('change', show); show();
  f.querySelectorAll('.tpl-wybor').forEach(function (r) {
    r.addEventListener('change', function () {
      var box = r.closest('fieldset').querySelector('.tpl-rows');
      box.hidden = r.value !== 'wybrane';
    });
  });
  f.addEventListener('submit', function (e) {
    var set = f.querySelector('.tpl-set[data-typ="' + typ.value + '"]');
    var any = [].some.call(set.querySelectorAll('input[type=checkbox]'), function (c) { return c.checked; });
    nazwa.classList.toggle('is-invalid', nazwa.value.trim() === '');
    nazwa.setAttribute('aria-invalid', nazwa.value.trim() === '' ? 'true' : 'false');
    var wyb = set.querySelector('.tpl-wybor[value=wybrane]');
    if (any && wyb && wyb.checked && !set.querySelector('.tpl-rows input:checked')) {
      e.preventDefault(); err.textContent = 'Zaznacz co najmniej jedną pozycję albo wybierz „Wszystkie”.'; err.hidden = false; set.querySelector('.tpl-rows input').focus(); return;
    }
    err.textContent = 'Zaznacz co najmniej jedną kolumnę.';
    err.hidden = any;
    if (nazwa.value.trim() === '') { e.preventDefault(); nazwa.focus(); return; }
    if (!any) { e.preventDefault(); set.querySelector('input[type=checkbox]').focus(); }
  });
})();
</script>
<?php include __DIR__ . '/_foot.php'; ?>
