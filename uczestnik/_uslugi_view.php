<?php
/**
 * uczestnik/_uslugi_view.php — „Moje usługi” w Mój kurs (Portal beneficjenta, 2026-12-04).
 * Usługi i produkty kursanta (domeny, hosting, VPS i inne, modules/ti_products) i licencje na oprogramowanie
 * (k30_ti_client_licenses) — jak w panelu kursanta TI (_uslugi_view.php, _licencje_view.php), bez zarchiwizowanych.
 * Klucze i hasła licencji nie są tu pokazywane: wymagają oświadczenia o poufności w panelu kursanta.
 * Zmienne z kursant.php: $kid.
 */
require_once dirname(__DIR__) . '/modules/ti_products/logic/tiProducts.php';
try { $prods = array_values(array_filter(TiProducts::forClient($kid), fn($p) => $p['status'] !== 'archived')); } catch (\Throwable $e) { $prods = []; }
try { $lics = k30_ti_client_licenses($kid); } catch (\Throwable $e) { $lics = []; }
$today = date('Y-m-d');
?>
<?php if (!$prods && !$lics): ?>
  <p>Nie masz jeszcze usług ani licencji od Fundacji. Domeny, hosting, serwery i licencje na programy pojawią się tu, gdy je dla Ciebie uruchomimy.</p>
<?php endif; ?>
<?php if ($prods): ?>
<section class="mb-4" aria-labelledby="usH"><h2 class="h5" id="usH"><i class="bi bi-globe2 me-2" aria-hidden="true"></i>Usługi i produkty</h2>
  <p class="pu-muted">Domeny, hosting i inne usługi uruchomione w Twoim imieniu. Dane dostępowe przekazujemy osobno.</p>
  <ul class="pu-svc">
  <?php foreach ($prods as $p):
    $t = TiProducts::TYPES[$p['product_type']] ?? TiProducts::TYPES['other'];
    $st = TiProducts::STATUSES[$p['status']] ?? TiProducts::STATUSES['active'];
    $hint = TiProducts::dateHint($p); $dl = TiProducts::daysLeft($p); ?>
    <li class="pu-card">
      <div class="d-flex flex-wrap align-items-start gap-2 mb-2">
        <i class="bi <?= h($t['icon']) ?> pu-svc-ico" aria-hidden="true"></i>
        <div class="flex-grow-1" style="min-width:0"><h3 class="h6 mb-0 text-break<?= $p['product_type'] === 'domain' ? ' font-monospace' : '' ?>"><?= h($p['name']) ?></h3>
          <span class="pu-muted small"><?= h($t['label']) ?> · <?= h(TiProducts::providerName($p)) ?></span></div>
        <span class="pu-st <?= $p['status'] === 'active' ? 'pu-st-done' : 'pu-st-wait' ?>"><?= h($st['label']) ?></span>
      </div>
      <dl class="pu-svc-dl mb-0">
        <?php if ($p['product_type'] !== 'domain' && $p['server_details'] !== ''): ?><dt>Pakiet / serwer</dt><dd><?= h($p['server_details']) ?></dd><?php endif; ?>
        <dt>Ważna do</dt><dd><?= $p['expires_at'] ? portal_date((string)$p['expires_at']) : 'bez daty' ?><?php if ($hint === 'overdue'): ?> <strong class="pu-svc-warn">po terminie</strong><?php elseif ($hint === 'soon'): ?> <strong class="pu-svc-warn">za <?= (int)$dl ?> dni</strong><?php endif; ?></dd>
        <?php if ($p['invoice_own'] !== ''): ?><dt>Faktura</dt><dd class="font-monospace"><?= h($p['invoice_own']) ?></dd><?php endif; ?>
      </dl>
    </li>
  <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php if ($lics): ?>
<section class="mb-4" aria-labelledby="lcH"><h2 class="h5" id="lcH"><i class="bi bi-key me-2" aria-hidden="true"></i>Licencje na programy</h2>
  <p class="pu-muted">Klucze i dane logowania zobaczysz w panelu kursanta po zaakceptowaniu oświadczenia o poufności.</p>
  <ul class="pu-svc">
  <?php foreach ($lics as $l): $exp = !empty($l['expires_at']) && $l['expires_at'] < $today; ?>
    <li class="pu-card">
      <h3 class="h6 mb-0"><?= h((string)$l['license_name']) ?></h3>
      <span class="pu-muted small"><?= h((string)($l['vendor'] ?? '')) ?></span>
      <p class="mb-0 mt-2"><?= !empty($l['expires_at']) ? ($exp ? '<strong class="pu-svc-warn">Wygasła ' . portal_date((string)$l['expires_at']) . '</strong>' : 'Ważna do ' . portal_date((string)$l['expires_at'])) : 'Bez daty ważności' ?></p>
    </li>
  <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<style>
.pu-svc { list-style:none; padding:0; margin:0; display:grid; grid-template-columns:repeat(auto-fill, minmax(17rem, 1fr)); gap:.9rem; }
.pu-svc-ico { font-size:1.4rem; color:var(--pu-blue-d); }
.pu-svc-dl { display:grid; grid-template-columns:max-content 1fr; gap:.2rem .9rem; font-size:.92rem; }
.pu-svc-dl dt { font-weight:600; } .pu-svc-dl dd { margin:0; overflow-wrap:anywhere; }
.pu-svc-warn { color:#9B1C1C; }
</style>
