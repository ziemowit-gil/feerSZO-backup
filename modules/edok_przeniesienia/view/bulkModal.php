<?php
/**
 * modules/edok_przeniesienia/view/bulkModal.php — okienko „Przenieś koszt” dla zaznaczonych dokumentów na liście EODoK.
 * Przycisk jest w modules/edok_bulk/view/bar.php; ids[] dopisuje przy wysłaniu skrypt z edok_bulk/view/modals.php
 * (formularz [data-edb-ids]). Wymaga: $edbBack. Cały koszt każdego dokumentu trafia do jednego działania.
 */
require_once dirname(__DIR__) . '/logic/edokPrzeniesienia.php';
if (!edokPrzCanMove()) return;
$pbPin  = edok_pin_session_until((int)(current_user()['id'] ?? 0)) <= 0;
$pbProj = edokPrzProjekty();
?>
<div class="modal fade edb-modal" id="przBulkModal" tabindex="-1" aria-labelledby="przBulkTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" method="post" action="<?= h(APP_URL . '/modules/edok_przeniesienia/router.php?_route=/bulk') ?>" data-edb-ids>
      <div class="modal-header">
        <h2 class="modal-title h6 mb-0" id="przBulkTitle"><i class="bi bi-arrow-left-right me-2" style="color:#1E6DFF" aria-hidden="true"></i>Przenieś koszt zaznaczonych dokumentów</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Anuluj"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="back" value="<?= h($edbBack) ?>">
        <p class="small text-muted">Cały koszt każdego dokumentu trafi do wybranego działania. Część kwoty przeniesiesz na karcie dokumentu. Dekretacja i podpisy zostają. System pomija przychody, dokumenty odrzucone i wycofane.</p>
        <fieldset class="mb-3">
          <legend class="form-label mb-1">Dokąd</legend>
          <?php foreach (EDOK_RODZAJ_DZIALALNOSCI as $rk => $rl): ?>
          <div class="form-check"><input class="form-check-input pb-rodzaj" type="radio" name="rodzaj_do" id="pb_r_<?= h($rk) ?>" value="<?= h($rk) ?>" required><label class="form-check-label" for="pb_r_<?= h($rk) ?>"><?= h($rl) ?></label></div>
          <?php endforeach; ?>
        </fieldset>
        <label class="form-label" for="pb_projekt" id="pb_projekt_lbl">Projekt albo źródło finansowania (opcjonalnie)</label>
        <input type="text" class="form-control form-control-sm mb-3" id="pb_projekt" name="projekt_do" maxlength="200" list="pb_projekty" autocomplete="off">
        <datalist id="pb_projekty"><?php foreach ($pbProj as $pp): ?><option value="<?= h($pp) ?>"><?php endforeach; ?></datalist>
        <label class="form-label" for="pb_uz">Uzasadnienie (trafi do historii każdego dokumentu)</label>
        <textarea class="form-control form-control-sm mb-3" id="pb_uz" name="uzasadnienie" rows="2" minlength="<?= EDOK_PRZ_MIN_UZASADNIENIE ?>" maxlength="1000" required></textarea>
        <?php if ($pbPin): ?>
        <label class="form-label" for="pb_pin">PIN EODoK</label>
        <input type="password" class="form-control form-control-sm" id="pb_pin" name="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="off" required style="max-width:10rem">
        <?php endif; ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Przenieś</button>
      </div>
    </form>
  </div>
</div>
<script>
(function () {
  var lbl = document.getElementById('pb_projekt_lbl'), inp = document.getElementById('pb_projekt');
  document.querySelectorAll('#przBulkModal .pb-rodzaj').forEach(function (r) {
    r.addEventListener('change', function () {
      var p = r.value === 'projekt';
      inp.required = p;
      lbl.textContent = p ? 'Nazwa projektu albo źródła finansowania (wymagana)' : 'Projekt albo źródło finansowania (opcjonalnie)';
    });
  });
})();
</script>
