<?php
/**
 * uczestnik/_rozliczenia_view.php — „Rozliczenia i płatności” w Portalu beneficjenta (2026-12-03).
 * Te same dane co zakładki Płatności/Rozliczenia panelu kursanta: saldo z księgi wpłat (ti_client_balance), dane do wpłaty
 * (k30_ti_client_payment), saldo per grupa (ti_client_group_balances) i rozliczenia miesięczne (k30_ti_client_billing).
 * Płacenie online: przycisk loguje do portalu płatności (/platnosci, pp_portal_login_participant).
 * Zmienne z kursant.php: $kid, $self, $billState ('ok' | 'minor' | 'hidden').
 */
if ($billState === 'hidden'): ?>
  <p class="pu-muted">Rozliczenia i płatności nie są dostępne w portalu. W sprawie płatności skontaktuj się z sekretariatem.</p>
<?php return; endif;
if ($billState === 'minor'): ?>
  <p class="pu-muted">Rozliczenia i płatności za zajęcia osoby niepełnoletniej prowadzi rodzic lub opiekun prawny.</p>
<?php return; endif;

require_once dirname(__DIR__) . '/includes/ti_payments.php';
$zl = fn(float $v) => number_format($v, 2, ',', "\u{00A0}") . "\u{00A0}zł";
$months = [1 => 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
try { $billing = k30_ti_client_billing($kid); } catch (\Throwable $e) { $billing = []; }
$onlyHo = false; try { $onlyHo = ti_client_only_hours_only($kid); } catch (\Throwable $e) {}
$bal = ['charges' => 0.0, 'payments' => 0.0, 'credit' => 0.0, 'debt' => 0.0]; try { $bal = ti_client_balance($kid); } catch (\Throwable $e) {}
$pay = ['account' => '', 'title' => '', 'codes' => [], 'virtual' => false]; try { $pay = k30_ti_client_payment($kid) + $pay; } catch (\Throwable $e) {}
$groups = ['groups' => [], 'general_credit' => 0.0]; try { $groups = ti_client_group_balances($kid); } catch (\Throwable $e) {}

// Miesiące (kilka grup w jednym miesiącu = jeden wiersz z podsumowaniem)
$byMonth = [];
foreach ($billing as $b) {
    if (($b['status'] ?? '') === 'cancelled') continue;
    $k = sprintf('%04d-%02d', (int)$b['year'], (int)$b['month']);
    $byMonth[$k] ??= ['y' => (int)$b['year'], 'm' => (int)$b['month'], 'due' => 0.0, 'h' => 0.0, 'st' => [], 'date' => '', 'ho' => true, 'inv' => [], 'groups' => []];
    $g = &$byMonth[$k];
    $g['due'] += (float)$b['amount'] + (float)($b['adjustment'] ?? 0);
    $g['h']   += (float)$b['hours_billed'];
    $g['st'][] = (string)$b['status'];
    if (empty($b['hours_only'])) $g['ho'] = false;
    if ($g['date'] === '' && !empty($b['due_date'])) $g['date'] = (string)$b['due_date'];
    if (!empty($b['invoice_path'])) $g['inv'][] = (int)$b['id'];
    if (!empty($b['course_name'])) $g['groups'][] = (string)$b['course_name'];
    unset($g);
}
krsort($byMonth);
$today = date('Y-m-d');
?>
<div class="pu-lv">
  <div class="pu-toolbar">
    <?php if (!$onlyHo && !crm_portal_is_preview()): ?>
    <form method="post" class="m-0"><?= portal_csrf_field() ?><input type="hidden" name="op" value="pay"><input type="hidden" name="k" value="<?= (int)$kid ?>">
      <button class="btn btn-primary"><i class="bi bi-credit-card me-1" aria-hidden="true"></i>Zapłać online</button></form>
    <?php endif; ?>
    <?php if (!$onlyHo): ?><a class="btn btn-outline-dark" href="<?= h($self('rozliczenia')) ?>&amp;ledger=1"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>Historia pobrań za lekcje (PDF)</a><?php endif; ?>
  </div>

  <?php if ($onlyHo): $hAll = 0.0; foreach ($billing as $b) $hAll += (float)$b['hours_billed']; ?>
  <p class="pu-card">Zajęcia są rozliczane tylko w godzinach, bez kwot do zapłaty. Rozliczone godziny: <strong><?= number_format($hAll, 2, ',', ' ') ?>&nbsp;h</strong>.</p>
  <?php else: ?>
  <ul class="pu-stats" aria-label="Saldo">
    <?php if ($bal['debt'] > 0.005): ?><li><strong style="color:#B42318"><?= h($zl($bal['debt'])) ?></strong><span>do zapłaty</span></li>
    <?php elseif ($bal['credit'] > 0.005): ?><li><strong style="color:#1E7A3C"><?= h($zl($bal['credit'])) ?></strong><span>nadpłata na kolejne zajęcia</span></li>
    <?php else: ?><li><strong style="color:#1E7A3C"><?= h($zl(0)) ?></strong><span>saldo rozliczone</span></li><?php endif; ?>
    <li><strong><?= h($zl((float)$bal['payments'])) ?></strong><span>wpłacone</span></li>
    <li><strong><?= h($zl((float)$bal['charges'])) ?></strong><span>suma należności</span></li>
  </ul>

  <?php if ($pay['account'] !== '' || $pay['title'] !== ''): ?>
  <section class="pu-card mb-4" aria-labelledby="rzW"><h2 class="h5" id="rzW">Dane do przelewu</h2>
    <dl class="pu-dl mb-0">
      <?php if ($pay['account'] !== ''): ?>
      <div class="pu-dl-row"><dt>Numer rachunku</dt><dd><span class="font-monospace" id="rzAcc"><?= h($pay['account']) ?></span>
        <button type="button" class="btn btn-sm btn-outline-dark ms-2" x-data="{ ok:false }" @click="navigator.clipboard.writeText(document.getElementById('rzAcc').textContent.replace(/\s+/g,'')).then(()=>{ ok=true; setTimeout(()=>ok=false,2000) })">
          <i class="bi bi-clipboard me-1" aria-hidden="true"></i><span x-text="ok ? 'Skopiowano' : 'Kopiuj numer'">Kopiuj numer</span></button></dd></div>
      <?php endif; ?>
      <?php if ($pay['title'] !== ''): ?><div class="pu-dl-row"><dt>Tytuł przelewu</dt><dd><?= h($pay['title']) ?></dd></div><?php endif; ?>
      <?php if ($pay['codes']): ?><div class="pu-dl-row"><dt>Kod rozliczeń</dt><dd><?= h(implode(', ', array_map(fn($c) => (int)$c === 9999 ? '9999 (indywidualny)' : (string)(int)$c, $pay['codes']))) ?></dd></div><?php endif; ?>
    </dl>
  </section>
  <?php endif; ?>

  <?php if (count($groups['groups']) > 1): ?>
  <section class="mb-4" aria-labelledby="rzG"><h2 class="h5" id="rzG">Saldo w grupach</h2>
    <div class="table-responsive pu-card p-0 pu-ltable"><table class="table mb-0">
      <caption class="visually-hidden">Należności, wpłaty i saldo w podziale na grupy</caption>
      <thead><tr><th scope="col">Grupa</th><th scope="col">Należności</th><th scope="col">Pokryte</th><th scope="col">Saldo</th></tr></thead>
      <tbody><?php foreach ($groups['groups'] as $g): ?>
        <tr><th scope="row" class="fw-semibold"><?= h($g['course_name']) ?></th>
          <td data-l="Należności"><?= h($zl((float)$g['charges'])) ?></td><td data-l="Pokryte"><?= h($zl((float)$g['paid'])) ?></td>
          <td data-l="Saldo"><?php if ($g['debt'] > 0.005): ?><span class="pu-st pu-st-off">do zapłaty <?= h($zl((float)$g['debt'])) ?></span><?php elseif ($g['credit'] > 0.005): ?><span class="pu-st pu-st-done">nadpłata <?= h($zl((float)$g['credit'])) ?></span><?php else: ?><span class="pu-st pu-st-plan">rozliczone</span><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php if ($groups['general_credit'] > 0.005): ?><p class="small pu-muted mt-2">Nadpłata ogólna <?= h($zl((float)$groups['general_credit'])) ?> zostanie zaliczona na zajęcia w dowolnej grupie.</p><?php endif; ?>
  </section>
  <?php endif; ?>
  <?php endif; ?>

  <section aria-labelledby="rzM"><h2 class="h5" id="rzM">Rozliczenia miesięczne</h2>
  <?php if (!$byMonth): ?><p class="pu-muted">Nie ma jeszcze rozliczeń. Pojawią się po pierwszym miesiącu zajęć.</p>
  <?php else: ?>
    <div class="table-responsive pu-card p-0 pu-ltable"><table class="table mb-0">
      <caption class="visually-hidden">Rozliczenia za kolejne miesiące</caption>
      <thead><tr><th scope="col">Miesiąc</th><th scope="col">Godziny</th><?php if (!$onlyHo): ?><th scope="col">Kwota</th><th scope="col">Termin</th><th scope="col">Status</th><?php endif; ?><th scope="col">Faktura</th></tr></thead>
      <tbody><?php foreach ($byMonth as $g):
        $paid = !array_diff($g['st'], ['paid']); $draft = !array_diff($g['st'], ['draft']);
        $late = !$paid && !$draft && $g['date'] !== '' && $g['date'] < $today && !$g['ho'];
        $st = $g['ho'] ? ['Tylko godziny', 'plan'] : ($paid ? ['Opłacone', 'done'] : ($draft ? ['W przygotowaniu', 'plan'] : ($late ? ['Po terminie', 'off'] : ['Do zapłaty', 'wait']))); ?>
        <tr>
          <th scope="row" class="fw-normal"><span class="fw-semibold"><?= h(mb_convert_case($months[$g['m']], MB_CASE_TITLE) . ' ' . $g['y']) ?></span><?php if (count(array_unique($g['groups'])) > 1): ?><span class="d-block small pu-muted"><?= h(implode(', ', array_unique($g['groups']))) ?></span><?php endif; ?></th>
          <td data-l="Godziny"><?= h(rtrim(rtrim(number_format($g['h'], 2, ',', ''), '0'), ',') ?: '0') ?>&nbsp;h</td>
          <?php if (!$onlyHo): ?>
          <td data-l="Kwota"><?= $g['ho'] ? '<span class="pu-muted">—</span>' : h($zl(round($g['due'], 2))) ?></td>
          <td data-l="Termin" class="text-nowrap"><?= $g['date'] !== '' ? h(date('d.m.Y', strtotime($g['date']))) : '<span class="pu-muted">—</span>' ?></td>
          <td data-l="Status"><span class="pu-st pu-st-<?= $st[1] ?>"><?= h($st[0]) ?></span></td>
          <?php endif; ?>
          <td data-l="Faktura"><?php if ($g['inv']): ?><div class="pu-lcard-actions pu-tacts justify-content-start"><?php foreach ($g['inv'] as $n => $iid): $nn = count($g['inv']) > 1 ? ' ' . ($n + 1) : ''; ?>
            <a class="btn btn-outline-dark" href="<?= h($self('rozliczenia')) ?>&amp;inv=<?= (int)$iid ?>" target="_blank" rel="noopener"><i class="bi bi-eye" aria-hidden="true"></i><span class="pu-bt">Podgląd faktury<?= $nn ?></span><span class="visually-hidden"> za <?= h($months[$g['m']] . ' ' . $g['y']) ?> (otwiera się w nowej karcie)</span></a>
            <a class="btn btn-outline-dark" href="<?= h($self('rozliczenia')) ?>&amp;inv=<?= (int)$iid ?>&amp;dl=1"><i class="bi bi-download" aria-hidden="true"></i><span class="pu-bt">Pobierz fakturę<?= $nn ?></span><span class="visually-hidden"> za <?= h($months[$g['m']] . ' ' . $g['y']) ?></span></a>
          <?php endforeach; ?></div><?php else: ?><span class="pu-muted">—</span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
  </section>
</div>
