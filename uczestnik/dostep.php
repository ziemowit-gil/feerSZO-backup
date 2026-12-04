<?php
/**
 * uczestnik/dostep.php — „Dostęp do moich danych”: kto i w jakim celu otwierał kartotekę osoby w CRM
 * (modules/crmAccessLog). Tylko wpisy oznaczone jako widoczne dla beneficjenta; bez wewnętrznych
 * szczegółów celu wpisanych przez pracownika.
 */
require __DIR__ . '/_boot.php';
require_once dirname(__DIR__) . '/modules/crmAccessLog/logic/crmAccessLog.php';
$c = portal_require();
if (!crm_portal_section_on('dostep')) { header('Location: index.php'); exit; }
$rows = crmAccessForPortal((int)$c['id'], 200);
portal_page_start('Dostęp do moich danych', $c);
?>
<p>Tu widzisz, kto z naszego zespołu otwierał Twoje dane w systemie i w jakim celu. Każdy pracownik przed otwarciem
  Twojej kartoteki musi podać cel. Pokazujemy wejścia związane z obsługą Ciebie i Twoich spraw.
  Masz pytanie albo coś Cię niepokoi? Napisz do nas w „Sprawach i wiadomościach”.</p>
<div class="pu-card">
  <?php if (!$rows): ?>
  <p class="mb-0">Nikt jeszcze nie otwierał Twojej kartoteki, odkąd prowadzimy ten dziennik.</p>
  <?php else: ?>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <caption class="visually-hidden">Wejścia w Twoje dane, najnowsze pierwsze</caption>
      <thead><tr><th scope="col">Kiedy</th><th scope="col">Kto</th><th scope="col">Cel</th><th scope="col">Ile razy otwarto</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $t0 = strtotime((string)$r['created_at']); $t1 = strtotime((string)$r['last_at']); ?>
      <tr>
        <td class="text-nowrap"><?= h(date('d.m.Y H:i', $t0)) ?><?php if ($t1 - $t0 >= 60): ?><span class="d-block small pu-muted">do <?= h(date(date('Y-m-d', $t0) === date('Y-m-d', $t1) ? 'H:i' : 'd.m.Y H:i', $t1)) ?></span><?php endif; ?></td>
        <td><?= h((string)$r['user_name'] ?: 'Pracownik') ?></td>
        <td><?= h((string)$r['reason_label']) ?></td>
        <td><?= (int)$r['views'] ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php portal_page_end();
