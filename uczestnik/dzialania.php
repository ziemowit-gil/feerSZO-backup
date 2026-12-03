<?php
/** uczestnik/dzialania.php — działania (projekty, zajęcia, wydarzenia), w których kontakt bierze udział (crm_action_links). */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('dzialania')) { header('Location: index.php'); exit; }
$acts = crm_portal_actions((int)$c['id']);
$today = date('Y-m-d');
$now = array_filter($acts, fn($a) => !$a['data_do'] || $a['data_do'] >= $today);
$past = array_filter($acts, fn($a) => $a['data_do'] && $a['data_do'] < $today);
portal_page_start('Moje działania i zajęcia', $c);
$show = function (array $list) {
    foreach ($list as $a): ?>
    <article class="pu-card mb-3">
      <h3 class="h5 mb-1"><?= h($a['nazwa']) ?></h3>
      <p class="mb-2 pu-muted"><?= h(trim(portal_date($a['data_od']) . ($a['data_do'] && $a['data_do'] !== $a['data_od'] ? ' – ' . portal_date($a['data_do']) : ''))) ?>
        <?= $a['lokalizacja'] ? ' · ' . h($a['lokalizacja']) : '' ?><?= $a['forma'] ? ' · ' . h($a['forma']) : '' ?><?= $a['rola'] && $a['rola'] !== 'uczestnik' ? ' · Twoja rola: ' . h($a['rola']) : '' ?></p>
      <?php if (trim((string)$a['opis']) !== ''): ?><p class="mb-2"><?= nl2br(h(mb_strimwidth(strip_tags((string)$a['opis']), 0, 600, '…'))) ?></p><?php endif; ?>
      <?php if ($a['link_online'] && filter_var($a['link_online'], FILTER_VALIDATE_URL)): ?><a class="btn btn-primary btn-sm" href="<?= h($a['link_online']) ?>" target="_blank" rel="noopener">Dołącz online<span class="visually-hidden"> (otwiera się w nowej karcie)</span></a><?php endif; ?>
    </article>
    <?php endforeach;
};
?>
<h2 class="h5">Teraz</h2>
<?php if ($now) $show($now); else echo '<p class="pu-muted">Nie bierzesz teraz udziału w żadnym działaniu. Zobacz <a href="formularze.php">zapisy</a>.</p>'; ?>
<?php if ($past): ?><h2 class="h5 mt-4">Zakończone</h2><?php $show($past); endif; ?>
<?php portal_page_end();
