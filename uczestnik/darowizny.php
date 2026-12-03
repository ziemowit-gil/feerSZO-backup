<?php
/** uczestnik/darowizny.php — historia darowizn kontaktu (tabela donations) z sumą za każdy rok (np. do zeznania podatkowego). */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('darowizny')) { header('Location: index.php'); exit; }
$rows = db_all("SELECT donation_date, amount, currency, kind, purpose, channel FROM donations WHERE contact_id=? AND deleted_at IS NULL ORDER BY donation_date DESC", [(int)$c['id']]);
$years = [];
foreach ($rows as $r) if ($r['kind'] === 'pieniezna' && $r['currency'] === 'PLN') { $y = substr((string)$r['donation_date'], 0, 4); $years[$y] = ($years[$y] ?? 0) + (float)$r['amount']; }
portal_page_start('Moje darowizny', $c);
?>
<p>Dziękujemy za wsparcie! Poniżej są darowizny zapisane w naszej ewidencji.</p>
<?php if ($years): ?><div class="row g-3 mb-4"><?php foreach ($years as $y => $s): ?>
  <div class="col-sm-4"><div class="pu-card"><div class="pu-muted small">Rok <?= h($y) ?></div><div class="h4 mb-0"><?= number_format($s, 2, ',', ' ') ?> zł</div></div></div>
<?php endforeach; ?></div><?php endif; ?>
<?php if ($rows): ?>
<div class="table-responsive pu-card p-0"><table class="table mb-0"><caption class="visually-hidden">Darowizny</caption>
  <thead><tr><th scope="col">Data</th><th scope="col" class="text-end">Kwota</th><th scope="col">Cel</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><?= portal_date($r['donation_date']) ?></td>
    <td class="text-end"><?= $r['kind'] === 'pieniezna' ? number_format((float)$r['amount'], 2, ',', ' ') . ' ' . h($r['currency'] === 'PLN' ? 'zł' : $r['currency']) : 'rzeczowa' ?></td>
    <td><?= h((string)($r['purpose'] ?: 'cele statutowe')) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<p class="small pu-muted mt-2">Potrzebujesz potwierdzenia darowizny do rozliczenia podatkowego? Napisz do nas w „Sprawy i wiadomości”.</p>
<?php else: ?><p class="pu-muted">Brak zapisanych darowizn.</p><?php endif; ?>
<?php portal_page_end();
