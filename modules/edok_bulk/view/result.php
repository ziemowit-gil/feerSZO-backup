<?php
/**
 * modules/edok_bulk/view/result.php — podsumowanie ostatniej akcji zbiorczej (raz, w okienku po przeładowaniu).
 * Co zrobiono, co pominięto i dlaczego.
 */
require_once dirname(__DIR__) . '/logic/edokBulk.php';
$edbRes = edokBulkTakeResult();
if (!$edbRes) return;
$edbDone = $edbRes['done'] ?? [];
$edbSkip = $edbRes['skipped'] ?? [];
?>
<?php $edbCol = $edbDone ? '#007a00' : '#c25100'; ?>
<style>
html body #edbResultModal ul{margin:.35rem 0 0;padding-left:1.1rem;font-size:.86rem}
html body #edbResultModal li{margin:.1rem 0}
html body #edbResultModal summary{font-weight:600;margin-top:.5rem}
</style>
<div class="modal fade" id="edbResultModal" tabindex="-1" aria-labelledby="edbResultTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
    <div class="modal-content" style="border:0;border-top:6px solid <?= $edbCol ?>;border-radius:0">
      <div class="modal-header">
        <h2 class="modal-title h6 mb-0" id="edbResultTitle"><i class="bi <?= $edbDone ? 'bi-check2-square' : 'bi-exclamation-triangle' ?> me-2" style="color:<?= $edbCol ?>" aria-hidden="true"></i><?= h($edbRes['verb'] ?? 'Akcja zbiorcza') ?></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="mb-1">Wykonano: <strong><?= count($edbDone) ?></strong>, pominięto: <strong><?= count($edbSkip) ?></strong>.</p>
        <?php if ($edbDone): ?>
        <details<?= count($edbDone) <= 10 ? ' open' : '' ?>><summary>Wykonano</summary>
          <ul><?php foreach (array_slice($edbDone, 0, 100) as $dn): ?><li><?= h($dn) ?></li><?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
        <?php if ($edbSkip): ?>
        <details<?= count($edbSkip) <= 15 || !$edbDone ? ' open' : '' ?>><summary>Pominięto</summary>
          <ul>
            <?php foreach (array_slice($edbSkip, 0, 50) as $sk): ?>
            <li><code><?= h($sk['label']) ?></code><?= ($sk['title'] ?? '') !== '' ? ' ' . h(mb_strimwidth($sk['title'], 0, 70, '…')) : '' ?> — <em><?= h($sk['reason']) ?></em></li>
            <?php endforeach; ?>
            <?php if (count($edbSkip) > 50): ?><li>…i <?= count($edbSkip) - 50 ?> więcej</li><?php endif; ?>
          </ul>
        </details>
        <?php endif; ?>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button></div>
    </div>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var m = document.getElementById('edbResultModal');
  if (!m || !window.bootstrap) return;
  document.body.appendChild(m);
  var f = document.getElementById('edokFlashModal');
  // Jeśli jest też zwykły komunikat, wynik pokaż po jego zamknięciu.
  var show = function () { bootstrap.Modal.getOrCreateInstance(m).show(); };
  if (f) f.addEventListener('hidden.bs.modal', show, { once: true }); else show();
});
</script>
