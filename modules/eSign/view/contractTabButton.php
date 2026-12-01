<?php
/** modules/eSign/view/contractTabButton.php — przycisk zakładki „Podpis w SZO” w karcie umowy (para do contractCard.php). Zmienne: $TYPE, $id. */
$__es = '';
try {
    $__esRow = db_one("SELECT status FROM esign_envelopes WHERE source_type = ? AND source_id = ? ORDER BY id DESC LIMIT 1", ['contract_' . $TYPE, (int)$id]);
    $__es = (string)($__esRow['status'] ?? '');
} catch (\Throwable $e) {}   // tabele jeszcze nie istnieją — powstaną przy pierwszej wysyłce
?>
  <li class="nav-item" role="presentation">
    <button class="nav-link" id="tab-epodpis-btn" data-bs-toggle="tab" data-bs-target="#tab-epodpis" type="button" role="tab" aria-controls="tab-epodpis">
      <i class="bi bi-pen" aria-hidden="true"></i> Podpis w SZO
      <?php if ($__es === 'w_toku'): ?><span class="badge bg-warning text-dark ms-1" aria-label="w trakcie">●</span>
      <?php elseif ($__es === 'podpisana'): ?><span class="badge bg-success ms-1" aria-label="podpisana">✓</span>
      <?php elseif (in_array($__es, ['odrzucona', 'anulowana', 'wygasla'], true)): ?><span class="badge bg-danger ms-1" aria-label="niepodpisana">✗</span><?php endif; ?>
    </button>
  </li>
