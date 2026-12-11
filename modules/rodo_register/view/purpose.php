<?php
/**
 * Pytanie o przeznaczenie dokumentu (i wybór kolumn) przed wydrukiem / pobraniem.
 * Zmienne: $tytul, $format, $urls ['ezd' => url, 'wew' => url], $action (adres bez cel), $cols (klucz => [etykieta, domyślna]), $sel (zaznaczone).
 */
$PAGE_TITLE = 'Przeznaczenie dokumentu'; $active = 'rodo.reports';
$cols = $cols ?? []; $sel = $sel ?? [];
parse_str((string)parse_url($action ?? '', PHP_URL_QUERY), $hidden);
include __DIR__ . '/_head.php';
?>
<div style="max-width:44rem">
  <h2 class="h5 mb-1">Do czego jest ten dokument?</h2>
  <p class="text-muted mb-3"><?= h($tytul) ?> · <?= h($format) ?></p>
<?php if ($cols): ?>
  <form method="get" action="<?= h(strtok((string)$action, '?')) ?>" id="rodoColsForm">
    <?php foreach ($hidden as $hk => $hv): if (is_string($hv)): ?><input type="hidden" name="<?= h($hk) ?>" value="<?= h($hv) ?>"><?php endif; endforeach; ?>
    <fieldset class="mb-3">
      <legend class="h6 mb-2">Kolumny na wydruku</legend>
      <p class="small text-muted mb-2" id="rodoColsHelp">Zaznacz co najmniej jedną kolumnę. Liczba porządkowa jest zawsze.</p>
      <div class="mb-2">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-cols="all">Zaznacz wszystkie</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-cols="none">Odznacz wszystkie</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-cols="def">Domyślne</button>
      </div>
      <div class="row row-cols-1 row-cols-sm-2 g-1">
      <?php foreach ($cols as $k => [$label, $def]): ?>
        <div class="col"><div class="form-check">
          <input class="form-check-input" type="checkbox" name="kol[]" value="<?= h($k) ?>" id="kol_<?= h($k) ?>" data-def="<?= $def ? '1' : '0' ?>"<?= in_array($k, $sel, true) ? ' checked' : '' ?> aria-describedby="rodoColsHelp">
          <label class="form-check-label" for="kol_<?= h($k) ?>"><?= h($label) ?></label>
        </div></div>
      <?php endforeach; ?>
      </div>
      <div class="invalid-feedback d-block" id="rodoColsErr" role="alert" hidden>Zaznacz co najmniej jedną kolumnę.</div>
    </fieldset>
    <?php if (!empty($rowsChoice)): ?>
    <fieldset class="mb-3">
      <legend class="h6 mb-2">Pozycje na wydruku</legend>
      <p class="small text-muted mb-2" id="rodoRowsHelp">Domyślnie wszystkie (<?= count($rowsChoice) ?>). Odznacz te, których nie chcesz eksportować.</p>
      <div class="mb-2">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-rows="all">Zaznacz wszystkie</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-rows="none">Odznacz wszystkie</button>
      </div>
      <div class="row row-cols-1 row-cols-sm-2 g-1" style="max-height:22rem;overflow:auto">
      <?php foreach ($rowsChoice as $rid => $rname): ?>
        <div class="col"><div class="form-check">
          <input class="form-check-input" type="checkbox" name="ids[]" value="<?= (int)$rid ?>" id="row_<?= (int)$rid ?>"<?= in_array($rid, $rowsSel, true) ? ' checked' : '' ?> aria-describedby="rodoRowsHelp">
          <label class="form-check-label" for="row_<?= (int)$rid ?>"><?= h($rname) ?></label>
        </div></div>
      <?php endforeach; ?>
      </div>
      <div class="invalid-feedback d-block" id="rodoRowsErr" role="alert" hidden>Zaznacz co najmniej jedną pozycję.</div>
    </fieldset>
    <?php endif; ?>
    <div class="d-grid gap-2">
      <button type="submit" name="cel" value="ezd" class="btn btn-primary text-start p-3">
        <i class="bi bi-qr-code me-2" aria-hidden="true"></i><strong>Dokument do EZD</strong><br>
        <span class="small">Z kodem QR i kodem kreskowym, z numerem w rejestrze dokumentów</span>
      </button>
      <button type="submit" name="cel" value="wew" class="btn btn-outline-secondary text-start p-3">
        <i class="bi bi-file-earmark me-2" aria-hidden="true"></i><strong>Do użytku wewnętrznego</strong><br>
        <span class="small">Bez kodów i bez wpisu w rejestrze dokumentów</span>
      </button>
    </div>
  </form>
  <script>
  (function () {
    var f = document.getElementById('rodoColsForm'), err = document.getElementById('rodoColsErr');
    var boxes = function () { return f.querySelectorAll('input[name="kol[]"]'); };
    var rows = function () { return f.querySelectorAll('input[name="ids[]"]'); }, rerr = document.getElementById('rodoRowsErr');
    f.querySelectorAll('[data-rows]').forEach(function (b) {
      b.addEventListener('click', function () {
        var all = b.getAttribute('data-rows') === 'all';
        rows().forEach(function (c) { c.checked = all; });
        if (rerr) rerr.hidden = true;
      });
    });
    f.querySelectorAll('[data-cols]').forEach(function (b) {
      b.addEventListener('click', function () {
        var m = b.getAttribute('data-cols');
        boxes().forEach(function (c) { c.checked = m === 'all' || (m === 'def' && c.getAttribute('data-def') === '1'); });
        err.hidden = true;
      });
    });
    f.addEventListener('submit', function (e) {
      if (![].some.call(boxes(), function (c) { return c.checked; })) {
        e.preventDefault(); err.hidden = false; boxes()[0].focus(); return;
      }
      var r = rows();
      if (r.length) {
        var on = [].filter.call(r, function (c) { return c.checked; });
        if (!on.length) { e.preventDefault(); rerr.hidden = false; r[0].focus(); return; }
        if (on.length === r.length) r.forEach(function (c) { c.disabled = true; });   // wszystkie = bez parametru ids
      }
    });
  })();
  </script>
<?php else: ?>
  <div class="d-grid gap-2">
    <a class="btn btn-primary text-start p-3" href="<?= h($urls['ezd']) ?>">
      <i class="bi bi-qr-code me-2" aria-hidden="true"></i><strong>Dokument do EZD</strong><br>
      <span class="small">Z kodem QR i kodem kreskowym, z numerem w rejestrze dokumentów</span>
    </a>
    <a class="btn btn-outline-secondary text-start p-3" href="<?= h($urls['wew']) ?>">
      <i class="bi bi-file-earmark me-2" aria-hidden="true"></i><strong>Do użytku wewnętrznego</strong><br>
      <span class="small">Bez kodów i bez wpisu w rejestrze dokumentów</span>
    </a>
  </div>
<?php endif; ?>
  <p class="mt-3"><a href="<?= h(route('rodo.reports')) ?>">Wróć do raportów</a></p>
</div>
<?php include __DIR__ . '/_foot.php'; ?>
