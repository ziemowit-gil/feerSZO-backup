<?php
/** Karta naruszenia. Zmienne: $b, $actions (dziennik działań naprawczych). */
$PAGE_TITLE = 'Naruszenie ochrony danych'; $active = 'rodo.breaches';
include __DIR__ . '/_head.php';
$dt = fn($v) => $v ? str_replace(' ', 'T', substr((string)$v, 0, 16)) : '';
$ta = fn(string $k, string $l, int $rows = 3) => print('<div class="mb-3"><label class="form-label" for="b-' . $k . '">' . h($l) . '</label><textarea class="form-control" id="b-' . $k . '" name="' . $k . '" rows="' . $rows . '">' . h($b[$k] ?? '') . '</textarea></div>');
?>
<?php if (!empty($b['id']) && !empty($b['near_miss'])): ?><div class="alert alert-secondary">Bliska wpadka (zdarzenie bez naruszenia) — odnotowana dla wniosków, bez terminu zgłoszenia do UODO.</div>
<?php elseif (!empty($b['id'])): ?><div class="alert <?= !empty($b['uodo_po_terminie']) ? 'alert-danger' : 'alert-info' ?>">Termin zgłoszenia do UODO (72 h): <strong><?= h($b['uodo_do']) ?></strong><?php if (empty($b['zgloszono_uodo_at']) && !in_array($b['status'], ['bez_zgloszenia', 'zamkniete'], true)):
    $left = (int)floor((strtotime($b['uodo_do']) - time()) / 3600); ?> — <?= $left >= 0 ? 'zostało ' . $left . ' h' : '<strong>termin minął ' . abs($left) . ' h temu</strong>' ?><?php endif; ?>. Opis i skutki są zapisane w bazie zaszyfrowane.</div><?php endif; ?>
<form method="post" action="<?= h(route('rodo.breach.save', ['id' => (int)$b['id']])) ?>" class="row g-3" style="max-width:56rem"><?= csrf_field() ?>
  <div class="col-md-4"><label class="form-label" for="b-w">Stwierdzono (data i godzina) *</label><input id="b-w" type="datetime-local" name="wykryto_at" class="form-control" value="<?= h($dt($b['wykryto_at'])) ?>" required></div>
  <div class="col-md-4"><label class="form-label" for="b-l">Liczba osób (szacunkowo)</label><input id="b-l" type="number" min="0" name="liczba_osob" class="form-control" value="<?= h($b['liczba_osob'] ?? '') ?>"></div>
  <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="b-nm" name="near_miss" value="1"<?= !empty($b['near_miss']) ? ' checked' : '' ?> aria-describedby="b-nm-h">
    <label class="form-check-label" for="b-nm">Bliska wpadka (near-miss)</label></div>
    <div class="form-text" id="b-nm-h">Zdarzenie, które mogło skończyć się naruszeniem, ale do niego nie doszło (np. mail zatrzymany przed wysłaniem). Nie zgłasza się go do UODO.</div></div>

  <fieldset class="col-12 border rounded p-3" id="enisa">
    <legend class="h6 float-none w-auto px-1 mb-1">Kalkulator dotkliwości (metoda ENISA)</legend>
    <p class="small text-muted">Pomaga zdecydować o zgłoszeniu do UODO. Wynik to wskazówka — decyzję i jej uzasadnienie wpisz poniżej.</p>
    <?php $oi = $b['ocena_in'] ?? []; ?>
    <div class="row g-2">
      <div class="col-md-6"><label class="form-label" for="e-dpc">Rodzaj danych</label><select class="form-select" id="e-dpc" name="enisa_dpc"><option value="">— wybierz —</option>
        <?php foreach (RODO_ENISA_DPC as $k => $l): ?><option value="<?= h($k) ?>"<?= (string)($oi['dpc'] ?? '') === (string)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-6"><label class="form-label" for="e-ei">Łatwość identyfikacji osób</label><select class="form-select" id="e-ei" name="enisa_ei"><option value="">— wybierz —</option>
        <?php foreach (RODO_ENISA_EI as $k => $l): ?><option value="<?= h($k) ?>"<?= (string)($oi['ei'] ?? '') === (string)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
    </div>
    <p class="small fw-semibold mb-1 mt-2">Okoliczności (zaznacz wszystkie, które dotyczą)</p>
    <?php foreach (RODO_ENISA_CB as $k => [$l, $w]): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="enisa_cb[<?= h($k) ?>]" value="1" id="e-cb-<?= h($k) ?>" data-w="<?= h((string)$w) ?>"<?= !empty($oi['cb'][$k]) ? ' checked' : '' ?>>
      <label class="form-check-label" for="e-cb-<?= h($k) ?>"><?= h($l) ?></label></div><?php endforeach; ?>
    <?php $sc = rodoBreachScore($oi); ?>
    <div class="mt-2" aria-live="polite" id="e-out"><span class="badge <?= h($sc['klasa']) ?>" id="e-badge"><?= $sc['poziom'] === 'brak' ? 'nieoceniono' : h('Wynik ' . $sc['se'] . ' — ' . $sc['etykieta']) ?></span>
      <p class="small mb-0 mt-1" id="e-zal"><?= h($sc['zalecenie']) ?></p></div>
  </fieldset>

  <div class="col-md-4"><label class="form-label" for="b-r">Ocena ryzyka</label><select id="b-r" name="ryzyko" class="form-select"><?php foreach (['nieoceniono' => 'nieoceniono', 'nieprawdopodobne' => 'ryzyko nieprawdopodobne', 'ryzyko' => 'ryzyko', 'wysokie' => 'wysokie ryzyko'] as $k => $l): ?><option value="<?= $k ?>" <?= ($b['ryzyko'] ?? '') === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <div class="col-12"><?php $ta('opis', 'Opis naruszenia * (co, jak, kiedy, jak wykryto)', 4); $ta('kategorie_danych', 'Kategorie danych i osób, których dotyczy', 2); $ta('skutki', 'Możliwe skutki dla osób'); $ta('srodki_zaradcze', 'Podjęte i planowane środki zaradcze'); ?></div>
  <div class="col-md-4"><label class="form-label" for="b-u">Zgłoszono do UODO</label><input id="b-u" type="datetime-local" name="zgloszono_uodo_at" class="form-control" value="<?= h($dt($b['zgloszono_uodo_at'] ?? '')) ?>"></div>
  <div class="col-md-4"><label class="form-label" for="b-o">Powiadomiono osoby (art. 34)</label><input id="b-o" type="datetime-local" name="powiadomiono_osoby_at" class="form-control" value="<?= h($dt($b['powiadomiono_osoby_at'] ?? '')) ?>"></div>
  <div class="col-md-4"><label class="form-label" for="b-s">Status</label><select id="b-s" name="status" class="form-select"><?php foreach (RODO_BREACH_STATUS as $k => [$l]): ?><option value="<?= $k ?>" <?= ($b['status'] ?? '') === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <div class="col-12"><?php $ta('uzasadnienie_braku_zgloszenia', 'Uzasadnienie braku zgłoszenia do UODO (jeśli dotyczy)', 2); ?><button class="btn btn-primary" type="submit">Zapisz</button> <a class="btn btn-link" href="<?= h(route('rodo.breaches')) ?>">Wróć</a></div>
</form>

<?php if (!empty($b['id'])): ?>
<section class="mt-4" style="max-width:56rem" aria-labelledby="act-h">
  <h2 class="h5" id="act-h">Działania naprawcze</h2>
  <div class="table-responsive"><table class="table table-sm align-middle"><caption class="visually-hidden">Dziennik działań naprawczych</caption>
  <thead><tr><th scope="col">Działanie</th><th scope="col">Odpowiedzialny</th><th scope="col">Termin</th><th scope="col">Stan</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead><tbody>
  <?php foreach ($actions as $x): $late = $x['status'] !== 'wykonane' && $x['termin'] && $x['termin'] < date('Y-m-d'); ?><tr>
    <td><?= nl2br(h($x['opis'])) ?><br><span class="small text-muted">dodał(a) <?= h($x['autor'] ?: '—') ?>, <?= h(substr((string)$x['created_at'], 0, 16)) ?></span></td>
    <td><?= h($x['odpowiedzialny'] ?: '—') ?></td><td><?= h($x['termin'] ?: '—') ?><?= $late ? ' <span class="badge text-bg-danger">po terminie</span>' : '' ?></td>
    <td><?= $x['status'] === 'wykonane' ? '<span class="badge text-bg-success">wykonane</span> <span class="small">' . h(substr((string)$x['wykonano_at'], 0, 10)) . '</span>' : '<span class="badge text-bg-secondary">otwarte</span>' ?></td>
    <td><?php if ($x['status'] !== 'wykonane'): ?><form method="post" action="<?= h(route('rodo.breach.action', ['id' => (int)$b['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="wykonano" value="<?= (int)$x['id'] ?>">
      <button class="btn btn-sm btn-outline-success" type="submit">Wykonane<span class="visually-hidden">: <?= h(mb_substr($x['opis'], 0, 60)) ?></span></button></form><?php endif; ?></td></tr><?php endforeach; ?>
  <?php if (!$actions): ?><tr><td colspan="5" class="text-muted">Brak działań.</td></tr><?php endif; ?>
  </tbody></table></div>
  <form method="post" action="<?= h(route('rodo.breach.action', ['id' => (int)$b['id']])) ?>" class="row g-2 align-items-end"><?= csrf_field() ?>
    <div class="col-md-6"><label class="form-label" for="x-o">Nowe działanie *</label><input class="form-control" id="x-o" name="opis" required aria-required="true" maxlength="2000"></div>
    <div class="col-md-3"><label class="form-label" for="x-r">Odpowiedzialny</label><input class="form-control" id="x-r" name="odpowiedzialny" maxlength="200"></div>
    <div class="col-md-2"><label class="form-label" for="x-t">Termin</label><input class="form-control" type="date" id="x-t" name="termin"></div>
    <div class="col-md-1"><button class="btn btn-outline-primary w-100" type="submit">Dodaj</button></div>
  </form>
</section>
<?php endif; ?>
<script>
(function () {
  var dpc = document.getElementById('e-dpc'), ei = document.getElementById('e-ei'), badge = document.getElementById('e-badge'), zal = document.getElementById('e-zal');
  var cbs = document.querySelectorAll('#enisa input[data-w]');
  var L = [[2, 'niska dotkliwość', 'text-bg-success', 'Ryzyko naruszenia praw osób nieprawdopodobne — odnotuj w rejestrze, zgłoszenie do UODO zwykle niepotrzebne (wpisz uzasadnienie).'],
           [3, 'średnia dotkliwość', 'text-bg-info', 'Istnieje ryzyko — zgłoś naruszenie do UODO w ciągu 72 godzin od stwierdzenia.'],
           [4, 'wysoka dotkliwość', 'text-bg-warning', 'Wysokie ryzyko — zgłoś do UODO w 72 godziny i zawiadom osoby, których dane dotyczą (art. 34).'],
           [99, 'bardzo wysoka dotkliwość', 'text-bg-danger', 'Bardzo wysokie ryzyko — niezwłocznie zgłoś do UODO i zawiadom osoby (art. 34); rozważ dodatkowe środki ochrony osób.']];
  function upd() {
    if (!dpc.value || !ei.value) { badge.className = 'badge text-bg-light border'; badge.textContent = 'nieoceniono'; zal.textContent = 'Uzupełnij kalkulator.'; return; }
    var se = (+dpc.value) * (+ei.value); cbs.forEach(function (c) { if (c.checked) se += +c.dataset.w; }); se = Math.round(se * 100) / 100;
    var l = L.find(function (x) { return se < x[0]; }); badge.className = 'badge ' + l[2]; badge.textContent = 'Wynik ' + se + ' — ' + l[1]; zal.textContent = l[3];
  }
  [dpc, ei].forEach(function (e) { e.addEventListener('change', upd); }); cbs.forEach(function (c) { c.addEventListener('change', upd); });
})();
</script>
<?php include __DIR__ . '/_foot.php'; ?>
