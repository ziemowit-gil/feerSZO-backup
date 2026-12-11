<?php
/** Edycja czynności przetwarzania. Zmienne: $a, $toms (katalog środków), $tomSel (id powiązanych). */
$PAGE_TITLE = 'Czynność przetwarzania'; $active = 'rodo.activities';
include __DIR__ . '/_head.php';
$f = function (string $k, string $label, bool $area = false) use ($a) {
    $id = 'a-' . $k; $v = h($a[$k] ?? '');
    echo '<div class="mb-3"><label class="form-label" for="' . $id . '">' . h($label) . '</label>' .
        ($area ? '<textarea class="form-control" id="' . $id . '" name="' . $k . '" rows="2">' . $v . '</textarea>' : '<input class="form-control" id="' . $id . '" name="' . $k . '" value="' . $v . '">') . '</div>';
};
$sel = fn(string $k, string $label, array $opts) => print('<div class="mb-3"><label class="form-label" for="a-' . $k . '">' . h($label) . '</label><select class="form-select" id="a-' . $k . '" name="' . $k . '">' .
    implode('', array_map(fn($o) => '<option ' . (($a[$k] ?? '') === $o ? 'selected' : '') . '>' . h($o) . '</option>', $opts)) . '</select></div>');
?>
<form method="post" action="<?= h(route('rodo.activity.save', ['id' => (int)$a['id']])) ?>" class="row g-3"><?= csrf_field() ?>
  <div class="col-lg-8">
    <?php $f('zbior', 'Zbiór / czynność przetwarzania *'); $f('cel', 'Cel przetwarzania *', true); $f('podstawa', 'Podstawa prawna (art. 6 / 9 / 10)'); $f('kategorie_osob', 'Kategorie osób', true);
          $f('kategorie_danych', 'Kategorie danych', true); $f('odbiorcy', 'Odbiorcy danych', true); $f('transfer_poza_eog', 'Transfer poza EOG (kraj, podstawa)'); $f('retencja', 'Planowany termin usunięcia', true);
          $f('srodki', 'Środki bezpieczeństwa (opis ogólny)', true); ?>
    <div class="mb-3" style="max-width:16rem"><label class="form-label" for="a-rm">Okres przechowywania (miesiące)</label>
      <input class="form-control" type="number" min="0" max="1200" id="a-rm" name="retencja_mies" value="<?= h((string)($a['retencja_mies'] ?? '')) ?>" aria-describedby="a-rm-h">
      <div class="form-text" id="a-rm-h">Liczba do reguł retencji; puste = tylko opis słowny powyżej.</div></div>

    <fieldset class="border rounded p-3 mb-3" id="art9-box">
      <legend class="h6 float-none w-auto px-1 mb-1">Podstawa z art. 9 ust. 2 RODO (dane szczególnych kategorii, np. niepełnosprawność)</legend>
      <p class="small text-muted mb-2" id="art9-h">Wymagana, gdy zaznaczono „Dane szczególnych kategorii”. Bez niej wpisu nie da się zatwierdzić.</p>
      <?php $a9 = array_filter(explode(',', (string)($a['podstawa_art9'] ?? ''))); foreach (RODO_ART9 as $k => $l): ?>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="podstawa_art9[]" value="<?= h($k) ?>" id="a9-<?= h(str_replace('.', '-', $k)) ?>"<?= in_array($k, $a9, true) ? ' checked' : '' ?> aria-describedby="art9-h">
          <label class="form-check-label" for="a9-<?= h(str_replace('.', '-', $k)) ?>"><?= h($l) ?></label></div>
      <?php endforeach; ?>
    </fieldset>

    <fieldset class="border rounded p-3 mb-3">
      <legend class="h6 float-none w-auto px-1 mb-1">Ocena ryzyka</legend>
      <div class="row g-2">
        <div class="col-sm-6"><label class="form-label" for="a-rp">Prawdopodobieństwo</label>
          <select class="form-select" id="a-rp" name="ryzyko_p"><option value="">nieocenione</option><?php foreach (RODO_RISK_P as $k => $l): ?><option value="<?= $k ?>"<?= (int)($a['ryzyko_p'] ?? 0) === $k ? ' selected' : '' ?>><?= $k ?> — <?= h($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-sm-6"><label class="form-label" for="a-rs">Skutek dla osób</label>
          <select class="form-select" id="a-rs" name="ryzyko_s"><option value="">nieocenione</option><?php foreach (RODO_RISK_S as $k => $l): ?><option value="<?= $k ?>"<?= (int)($a['ryzyko_s'] ?? 0) === $k ? ' selected' : '' ?>><?= $k ?> — <?= h($l) ?></option><?php endforeach; ?></select></div>
      </div>
      <?php $lv = rodoRiskLevel(($a['ryzyko_p'] ?? null) ? (int)$a['ryzyko_p'] : null, ($a['ryzyko_s'] ?? null) ? (int)$a['ryzyko_s'] : null); ?>
      <p class="mt-2 mb-2">Wynik: <span class="badge <?= h($lv[2]) ?>" id="risk-out" aria-live="polite"><?= h(rodoRiskText(($a['ryzyko_p'] ?? null) ? (int)$a['ryzyko_p'] : null, ($a['ryzyko_s'] ?? null) ? (int)$a['ryzyko_s'] : null)) ?></span></p>
      <label class="form-label" for="a-ro">Zagrożenia i uzasadnienie oceny</label>
      <textarea class="form-control" id="a-ro" name="ryzyko_opis" rows="2"><?= h($a['ryzyko_opis'] ?? '') ?></textarea>
    </fieldset>

    <fieldset class="border rounded p-3 mb-3">
      <legend class="h6 float-none w-auto px-1 mb-1">Wdrożone środki (TOMs)</legend>
      <?php if (!$toms): ?><p class="small text-muted mb-0">Katalog jest pusty — dodaj środki w zakładce „Środki (TOMs)”.</p><?php endif; ?>
      <?php foreach (['techniczny' => 'Techniczne', 'organizacyjny' => 'Organizacyjne'] as $typ => $tl): $grp = array_filter($toms, fn($t) => $t['typ'] === $typ); if (!$grp) continue; ?>
        <p class="small fw-semibold mb-1 mt-2"><?= h($tl) ?></p>
        <?php foreach ($grp as $t): ?>
          <div class="form-check"><input class="form-check-input" type="checkbox" name="toms[]" value="<?= (int)$t['id'] ?>" id="tom-<?= (int)$t['id'] ?>"<?= in_array((int)$t['id'], $tomSel, true) ? ' checked' : '' ?>>
            <label class="form-check-label" for="tom-<?= (int)$t['id'] ?>"><?= h($t['nazwa']) ?><?= $t['status'] !== 'wdrozony' ? ' <span class="small text-muted">(' . h(RODO_TOM_STATUS[$t['status']] ?? $t['status']) . ')</span>' : '' ?></label></div>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </fieldset>
  </div>
  <div class="col-lg-4">
    <div class="mb-3"><label class="form-label" for="a-forma">Forma zbioru</label><select class="form-select" id="a-forma" name="forma"><?php foreach (RODO_FORMY as $k => $l): ?><option value="<?= $k ?>" <?= ($a['forma'] ?? 'elektroniczna') === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
    <?php $f('lokalizacja', 'Miejsce przechowywania (system, szafa, pomieszczenie)'); $f('wlasciciel', 'Właściciel merytoryczny'); $f('moduly', 'Moduły / tabele w SZO', true); $sel('rola', 'Rola', ['administrator', 'procesor', 'wspoladministrator']); $sel('dpia', 'DPIA', ['nie_dotyczy', 'wymagane', 'wykonana']); $sel('status', 'Status', ['szkic', 'zatwierdzone']); ?>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="a-sz" name="szczegolne" value="1" <?= !empty($a['szczegolne']) ? 'checked' : '' ?>><label class="form-check-label" for="a-sz">Dane szczególnych kategorii (art. 9) lub o karalności (art. 10)</label></div>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="a-pr" name="przeglad" value="1"><label class="form-check-label" for="a-pr">Oznacz jako przejrzane dzisiaj</label></div>
    <button class="btn btn-primary" type="submit">Zapisz</button> <a class="btn btn-link" href="<?= h(route('rodo.activities')) ?>">Wróć</a>
  </div>
</form>
<script>
(function () {
  var p = document.getElementById('a-rp'), s = document.getElementById('a-rs'), out = document.getElementById('risk-out');
  var lv = function (w) { return w <= 4 ? ['niskie', 'text-bg-success'] : w <= 9 ? ['średnie', 'text-bg-info'] : w <= 15 ? ['wysokie', 'text-bg-warning'] : ['bardzo wysokie', 'text-bg-danger']; };
  function upd() {
    var a = +p.value, b = +s.value;
    if (!a || !b) { out.textContent = 'nieocenione'; out.className = 'badge text-bg-light border'; return; }
    var l = lv(a * b); out.textContent = 'P' + a + ' × S' + b + ' = ' + (a * b) + ' (' + l[0] + ')'; out.className = 'badge ' + l[1];
  }
  p.addEventListener('change', upd); s.addEventListener('change', upd);
  var sz = document.getElementById('a-sz'), box = document.getElementById('art9-box');
  function art9() { box.disabled = !sz.checked; box.classList.toggle('opacity-50', !sz.checked); }
  sz.addEventListener('change', art9); art9();
})();
</script>
<?php include __DIR__ . '/_foot.php'; ?>
