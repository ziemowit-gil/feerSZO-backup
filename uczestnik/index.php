<?php
/** uczestnik/index.php — start Portalu beneficjenta: najważniejsze informacje z CRM i TI w jednym miejscu. */
require __DIR__ . '/_boot.php';
$c = portal_require();
$cid = (int)$c['id'];
$ti = crm_portal_section_on('kursant') ? crm_portal_ti($c) : ['courses' => [], 'upcoming' => [], 'accounts' => []];
$acts = crm_portal_section_on('dzialania') ? array_filter(crm_portal_actions($cid), fn($a) => !$a['data_do'] || $a['data_do'] >= date('Y-m-d')) : [];
$cases = crm_portal_section_on('sprawy') ? db_all("SELECT id FROM crm_cases WHERE contact_id=? AND " . crm_case_active_sql(), [$cid]) : [];
$replies = crm_portal_section_on('sprawy') ? (int)(db_one("SELECT COUNT(*) n FROM crm_case_notes n JOIN crm_cases k ON k.id=n.case_id WHERE k.contact_id=? AND n.portal=2 AND n.created_at >= ?", [$cid, date('Y-m-d', strtotime('-14 days'))])['n'] ?? 0) : 0;
portal_page_start('Dzień dobry' . (trim((string)$c['imie']) !== '' ? ', ' . trim((string)$c['imie']) : ''), $c);
?>
<?php $intro = trim(crm_setting('crm_portal_intro')); ?>
<section class="pu-intro mb-4" aria-label="Wstęp">
<?php if ($intro !== ''): ?>
  <?= nl2br(h($intro)) ?>
<?php else: ?>
  <p class="pu-intro-lead">Dobrze, że jesteś. Każda osoba, z którą działamy, ma prawo wiedzieć, co o niej zapisaliśmy, i decydować, jak się z nią kontaktujemy. Ten portal jest po to, żebyś mógł(-a) to zrobić sam(a), bez pisania próśb i czekania.</p>
  <p class="mb-0">Sprawdź swoje zgody i dane, popraw to, co się zmieniło, zobacz działania, w których bierzesz udział. Zgodę możesz zmienić w każdej chwili, a my się do tego zastosujemy. Jeśli coś jest niejasne, napisz do nas, odpowie człowiek.</p>
<?php endif; ?>
</section>

<?php
// Kursant TI: po każdym zalogowaniu propozycja przejścia do panelu kursanta (raz na sesję portalu)
$askTi = $ti['accounts'] && !crm_portal_is_preview() && empty($_SESSION['portal']['ti_asked']);
if ($askTi) $_SESSION['portal']['ti_asked'] = 1;
if ($askTi): ?>
<dialog class="pu-dialog" id="puTiDlg" aria-labelledby="puTiDlgH" aria-describedby="puTiDlgD">
  <h2 class="h4" id="puTiDlgH"><i class="bi bi-mortarboard me-2" aria-hidden="true"></i>Przejść do panelu kursanta?</h2>
  <p id="puTiDlgD">Masz konto w naszej instytucji szkoleniowej. Lekcje, zadania domowe i materiały masz już tutaj, w menu „Mój kurs”. Oceny, rozliczenia i wiadomości są jeszcze w panelu kursanta. Do 1 stycznia cały panel przeniesiemy do portalu.</p>
  <div class="d-flex flex-wrap gap-2">
    <form method="post" action="kursant.php" class="m-0"><?= portal_csrf_field() ?><input type="hidden" name="op" value="go"><input type="hidden" name="account" value="<?= (int)$ti['accounts'][0]['id'] ?>">
      <button class="btn btn-primary" autofocus><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Przejdź do panelu kursanta</button></form>
    <form method="dialog" class="m-0"><button class="btn btn-outline-secondary">Zostań w portalu</button></form>
  </div>
</dialog>
<script>(function(){ var d=document.getElementById('puTiDlg'); if (d && d.showModal) { d.showModal(); } else if (d) { d.setAttribute('open',''); } })();</script>
<?php endif; ?>
<?php if ($ti['accounts']): ?>
<section class="pu-card mb-4 d-flex flex-wrap align-items-center gap-3" aria-labelledby="hTi">
  <div class="flex-grow-1"><h2 class="h5 mb-1" id="hTi"><i class="bi bi-mortarboard me-2" aria-hidden="true"></i>Uczysz się w naszej instytucji szkoleniowej</h2>
    <p class="mb-0 pu-muted">Lekcje, zadania i materiały są w menu „Mój kurs”. Do 1 stycznia przeniesiemy tu cały panel kursanta.</p></div>
  <?php if (!crm_portal_is_preview()): ?>
  <form method="post" action="kursant.php" class="m-0"><?= portal_csrf_field() ?><input type="hidden" name="op" value="go"><input type="hidden" name="account" value="<?= (int)$ti['accounts'][0]['id'] ?>">
    <button class="btn btn-primary"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Przejdź do panelu kursanta</button></form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($ti['upcoming']): ?>
<section class="pu-card mb-4" aria-labelledby="hUp"><h2 class="h5" id="hUp"><i class="bi bi-calendar-check me-2" aria-hidden="true"></i>Najbliższe zajęcia</h2>
  <ul class="list-unstyled mb-2">
  <?php foreach (array_slice($ti['upcoming'], 0, 5) as $u): ?>
    <li class="py-1 border-bottom"><strong><?= portal_date($u['lesson_date']) ?><?= $u['time_from'] ? ', godz. ' . h(substr((string)$u['time_from'], 0, 5)) : '' ?></strong>: <?= h((string)$u['name']) ?><?= $u['topic'] ? ': ' . h((string)$u['topic']) : '' ?></li>
  <?php endforeach; ?>
  </ul>
  <a href="kursant.php?w=lekcje">Wszystkie lekcje i zmiany terminów</a>
</section>
<?php endif; ?>

<section aria-labelledby="hTiles"><h2 class="visually-hidden" id="hTiles">Sekcje portalu</h2>
<ul class="pu-tiles">
<?php
$tiles = [];
if (crm_portal_section_on('zgody')) $tiles[] = ['zgody.php', 'bi-shield-check', 'Moje zgody', 'zdecyduj, jak się z Tobą kontaktujemy'];
if (crm_portal_section_on('dane')) $tiles[] = ['dane.php', 'bi-person-vcard', 'Moje dane', 'sprawdź i popraw telefon i adres'];
if ($ti['courses']) $tiles[] = ['kursant.php', 'bi-mortarboard', 'Mój kurs', count(array_filter($ti['courses'], fn($x) => $x['active'])) . ' w trakcie' . ($ti['accounts'] ? ' · panel kursanta' : '')];
if (crm_portal_section_on('dzialania')) $tiles[] = ['dzialania.php', 'bi-calendar-event', 'Moje działania i zajęcia', $acts ? count($acts) . ' aktualne' : 'zobacz, w czym bierzesz udział'];
if (crm_portal_section_on('sprawy')) $tiles[] = ['sprawy.php', 'bi-chat-left-text', 'Sprawy i wiadomości', ($cases ? count($cases) . ' otwarte' : 'napisz do nas') . ($replies ? ' · nowe odpowiedzi: ' . $replies : '')];
if (crm_portal_section_on('darowizny') && db_one("SELECT 1 FROM donations WHERE contact_id=? AND deleted_at IS NULL LIMIT 1", [$cid])) $tiles[] = ['darowizny.php', 'bi-heart', 'Moje darowizny', 'historia i suma za rok'];
if (crm_portal_section_on('formularze')) $tiles[] = ['formularze.php', 'bi-ui-checks', 'Zapisy i formularze', 'zgłoś się na zajęcia lub wydarzenie'];
foreach ($tiles as [$href, $ico, $t, $sub]): ?>
  <li><a class="pu-tile" href="<?= h($href) ?>"><i class="bi <?= $ico ?>" aria-hidden="true"></i><span><strong><?= h($t) ?></strong><small><?= h($sub) ?></small></span></a></li>
<?php endforeach; ?>
</ul></section>
<?php portal_page_end();
