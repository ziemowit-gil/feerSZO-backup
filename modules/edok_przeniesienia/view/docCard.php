<?php
/**
 * modules/edok_przeniesienia/view/docCard.php — karta „Przeniesienia kosztu” na edok/view.php (pod „Dekretacją”).
 * Wejście: $doc (wiersz edok_documents). Pokazuje bieżący podział kosztu, historię przeniesień, okienko
 * „Przenieś koszt” i okienko anulowania. Zapis: modules/edok_przeniesienia/router.php (?_route=/add, /cancel).
 */
require_once dirname(__DIR__) . '/logic/edokPrzeniesienia.php';
edokPrzMigrate();

$przAll   = edokPrzList((int)$doc['id'], true);
$przAct   = array_values(array_filter($przAll, fn($p) => empty($p['anulowane_at'])));
$przAlok  = edokPrzAlokacja($doc, $przAct);
$przBlock = edokPrzDocBlocked($doc);
$przCan   = edokPrzCanMove() && $przBlock === null;
if (!$przAll && !$przCan) return;   // nic do pokazania ani do zrobienia

$przWal   = $doc['waluta'] ?: 'PLN';
$przFmt   = fn(float $v) => number_format($v, 2, ',', ' ') . ' ' . h($przWal);
$przPin   = edok_pin_session_until((int)(current_user()['id'] ?? 0)) <= 0;
$przUrl   = APP_URL . '/modules/edok_przeniesienia/router.php?_route=';
$przProj  = edokPrzProjekty();
$przBase  = edokPrzKey((string)$doc['rodzaj_dzialalnosci'], (string)$doc['projekt']);
?>
<?php if ($przAll): /* karta tylko gdy są przeniesienia; okienko dodawania otwiera „Zmień dekretację” */ ?>
<div class="edok-card" id="przeniesienia">
  <div class="edok-card__hd"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Przeniesienia kosztu</div>
  <div class="edok-card__bd">
    <?php if ($przAct): ?>
    <p class="tw-text-sm tw-mb-1 tw-font-semibold">Koszt jest teraz podzielony tak:</p>
    <table class="edok-kv tw-mb-3">
      <tbody>
      <?php foreach ($przAlok as $k => $v): ?>
        <tr><td><?= h(edokPrzLabel(...edokPrzSplitKey($k))) ?><?= $k === $przBase ? ' <span class="tw-text-slate-500">(z dekretacji)</span>' : '' ?></td><td class="tw-font-mono tw-text-right"><?= $przFmt($v) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?>
    <p class="tw-text-sm tw-text-slate-500 tw-mb-2">Cały koszt jest na działaniu z dekretacji: <?= h(edokPrzLabel((string)$doc['rodzaj_dzialalnosci'], (string)$doc['projekt'])) ?>.</p>
    <?php endif; ?>

    <?php if ($przAll): ?>
    <ul class="tw-text-sm tw-pl-4 tw-mb-2">
      <?php foreach (array_reverse($przAll) as $p): $anul = !empty($p['anulowane_at']); ?>
      <li class="tw-mb-1<?= $anul ? ' tw-text-slate-500' : '' ?>">
        <?= $anul ? '<s>' : '' ?><strong class="tw-font-mono"><?= $przFmt((float)$p['kwota']) ?></strong>
        z „<?= h(edokPrzLabel($p['rodzaj_z'], $p['projekt_z'])) ?>” do „<?= h(edokPrzLabel($p['rodzaj_do'], $p['projekt_do'])) ?>”<?= $anul ? '</s>' : '' ?>
        <div class="tw-text-xs tw-text-slate-600"><?= h(date('d.m.Y H:i', strtotime($p['created_at']))) ?>, <?= h($p['creator_name']) ?>. <?= h($p['uzasadnienie']) ?></div>
        <?php if ($anul): ?>
        <div class="tw-text-xs">Anulowane <?= h(date('d.m.Y H:i', strtotime($p['anulowane_at']))) ?>, <?= h($p['anulowane_kto']) ?>: <?= h($p['anulowane_powod']) ?></div>
        <?php elseif (edokPrzCanMove()): ?>
        <button type="button" class="btn btn-link btn-sm p-0 text-danger" data-bs-toggle="modal" data-bs-target="#przCancelModal"
          data-id="<?= (int)$p['id'] ?>" data-opis="<?= h(number_format((float)$p['kwota'], 2, ',', ' ') . ' ' . $przWal . ' do „' . edokPrzLabel($p['rodzaj_do'], $p['projekt_do']) . '”') ?>">Anuluj przeniesienie</button>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?php if ($przCan): ?>
    <?php if ($przCan): ?><p class="tw-text-xs tw-text-slate-500 tw-mb-0">Kolejne przeniesienie: „Zmień dekretację” w ramce Dekretacja.</p><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($przCan): ?>
<div class="modal fade" id="przAddModal" tabindex="-1" aria-labelledby="przAddTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" action="<?= h($przUrl . '/add') ?>" class="modal-content" style="border:0;border-top:6px solid #1E6DFF;border-radius:0">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
      <div class="modal-header">
        <h2 class="modal-title h6 mb-0" id="przAddTitle"><i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>Przenieś koszt <?= h($doc['number']) ?></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Anuluj"></button>
      </div>
      <div class="modal-body">
        <label class="form-label fw-semibold" for="prz_z">Skąd</label>
        <select class="form-select mb-3" id="prz_z" name="z" required>
          <?php foreach ($przAlok as $k => $v): if ($v <= 0) continue; ?>
          <option value="<?= h($k) ?>" data-max="<?= h(number_format($v, 2, ',', '')) ?>"><?= h(edokPrzLabel(...edokPrzSplitKey($k))) ?>: <?= $przFmt($v) ?></option>
          <?php endforeach; ?>
        </select>

        <fieldset class="mb-3">
          <legend class="form-label fw-semibold mb-1">Dokąd</legend>
          <?php foreach (EDOK_RODZAJ_DZIALALNOSCI as $rk => $rl): ?>
          <div class="form-check"><input class="form-check-input prz-rodzaj" type="radio" name="rodzaj_do" id="prz_r_<?= h($rk) ?>" value="<?= h($rk) ?>" required><label class="form-check-label" for="prz_r_<?= h($rk) ?>"><?= h($rl) ?></label></div>
          <?php endforeach; ?>
          <label class="form-label small mt-2 mb-1" for="prz_projekt" id="prz_projekt_lbl">Projekt albo źródło finansowania (opcjonalnie)</label>
          <input type="text" class="form-control" id="prz_projekt" name="projekt_do" maxlength="200" list="prz_projekty" autocomplete="off">
          <datalist id="prz_projekty"><?php foreach ($przProj as $pp): ?><option value="<?= h($pp) ?>"><?php endforeach; ?></datalist>
        </fieldset>

        <label class="form-label fw-semibold" for="prz_kwota">Kwota brutto (<?= h($przWal) ?>)</label>
        <input type="text" class="form-control" id="prz_kwota" name="kwota" inputmode="decimal" placeholder="cała kwota" aria-describedby="prz_kwota_help">
        <div class="form-text mb-3" id="prz_kwota_help">Zostaw puste, żeby przenieść całą kwotę z wybranego działania.</div>

        <label class="form-label fw-semibold" for="prz_uz">Uzasadnienie</label>
        <textarea class="form-control mb-3" id="prz_uz" name="uzasadnienie" rows="2" minlength="<?= EDOK_PRZ_MIN_UZASADNIENIE ?>" maxlength="1000" required placeholder="Na przykład: koszt rozliczony w projekcie zgodnie z budżetem"></textarea>

        <?php if ($przPin): ?>
        <label class="form-label fw-semibold" for="prz_pin">PIN EdEK</label>
        <input type="password" class="form-control" id="prz_pin" name="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="off" required style="max-width:10rem">
        <?php endif; ?>
        <p class="small text-muted mt-3 mb-0">Dekretacja i podpisy na dokumencie się nie zmieniają. Przeniesienie trafi do historii dokumentu i do rejestru przeniesień.</p>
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
  var lbl = document.getElementById('prz_projekt_lbl'), inp = document.getElementById('prz_projekt');
  document.querySelectorAll('#przAddModal .prz-rodzaj').forEach(function (r) {
    r.addEventListener('change', function () {
      var p = r.value === 'projekt';
      inp.required = p;
      lbl.textContent = p ? 'Nazwa projektu albo źródła finansowania (wymagana)' : 'Projekt albo źródło finansowania (opcjonalnie)';
    });
  });
  var z = document.getElementById('prz_z'), k = document.getElementById('prz_kwota');
  function ph() { var o = z.options[z.selectedIndex]; k.placeholder = o ? 'cała kwota: ' + o.dataset.max : 'cała kwota'; }
  if (z) { z.addEventListener('change', ph); ph(); }
})();
</script>
<?php endif; ?>

<?php if ($przAct && edokPrzCanMove()): ?>
<div class="modal fade" id="przCancelModal" tabindex="-1" aria-labelledby="przCancelTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" action="<?= h($przUrl . '/cancel') ?>" class="modal-content" style="border:0;border-top:6px solid #a20025;border-radius:0">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="id" id="przCancelId">
      <div class="modal-header">
        <h2 class="modal-title h6 mb-0" id="przCancelTitle">Anuluj przeniesienie</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p id="przCancelOpis" class="fw-semibold"></p>
        <label class="form-label" for="przCancelPowod">Powód</label>
        <textarea class="form-control mb-3" id="przCancelPowod" name="powod" rows="2" minlength="3" maxlength="500" required></textarea>
        <?php if ($przPin): ?>
        <label class="form-label" for="przCancelPin">PIN EdEK</label>
        <input type="password" class="form-control" id="przCancelPin" name="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="off" required style="max-width:10rem">
        <?php endif; ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zostaw</button>
        <button type="submit" class="btn btn-danger">Anuluj przeniesienie</button>
      </div>
    </form>
  </div>
</div>
<script>
document.getElementById('przCancelModal').addEventListener('show.bs.modal', function (e) {
  var b = e.relatedTarget; if (!b) return;
  document.getElementById('przCancelId').value = b.dataset.id;
  document.getElementById('przCancelOpis').textContent = b.dataset.opis;
});
</script>
<?php endif; ?>
<script>
// Okienka poza kolumną karty (inaczej tło okienka przykrywa formularz).
document.addEventListener('DOMContentLoaded', function () {
  ['przAddModal', 'przCancelModal'].forEach(function (id) { var m = document.getElementById(id); if (m) document.body.appendChild(m); });
});
</script>
