<?php
/**
 * uczestnik/kursant.php — instytucja szkoleniowa w portalu (TI): kursy z frekwencją, plan na 14 dni, przejście do panelu kursanta.
 * POST op=go {account}: logowanie do panelu kursanta bez ponownego wpisywania hasła (wspólne logowanie).
 *   Wolno, gdy w portal weszło się loginem panelu kursanta albo gdy e-mail w kartotece TI = e-mail w CRM.
 *   Pierwsze logowanie / ponowna autoryzacja (kod SMS) zawsze przez stronę logowania TI.
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('kursant')) { header('Location: index.php'); exit; }
$ti = crm_portal_ti($c);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'go') {
    crm_portal_csrf_check();
    $root = dirname(__DIR__);
    require_once $root . '/includes/karty30.php';
    require_once $root . '/includes/ti_messages.php';
    require_once $root . '/includes/ti_student_otp.php';
    require_once $root . '/includes/ti_student_reauth.php';
    require_once $root . '/karty30/ti/kursant/auth.php';
    require_once $root . '/modules/ti_login/logic/TiLogin.php';
    $acc = null;
    foreach ($ti['accounts'] as $a) if ((int)$a['id'] === (int)($_POST['account'] ?? 0)) $acc = $a;
    if (!$acc) { portal_flash('err', 'Nie znaleziono konta panelu kursanta.'); header('Location: kursant.php'); exit; }
    $client = db_one("SELECT email FROM k30_clients WHERE id=?", [(int)$acc['client_id']]);
    $trusted = (int)($_SESSION['portal_student'] ?? 0) === (int)$acc['id']
        || ($client && mb_strtolower(trim((string)$client['email'])) !== '' && mb_strtolower(trim((string)$client['email'])) === mb_strtolower(trim((string)$c['email'])));
    if (!$trusted || TiLogin::needsReauth($acc)) { header('Location: ' . TiLogin::url(['tab' => 'kursant', 'next' => 'panel'])); exit; }
    crm_portal_log((int)$c['id'], 'to_kursant', (string)$acc['login']);
    session_write_close();
    student_login_user($acc, 'portal', 'wejście z Portalu beneficjenta');
    header('Location: ' . tiPanelUrl('kursant', 'index.php')); exit;
}
portal_page_start('Moje kursy', $c);
?>
<?php if ($ti['accounts']): ?>
<section class="pu-card mb-4" aria-labelledby="hPk"><h2 class="h5" id="hPk">Panel kursanta</h2>
  <p>Lekcje, materiały, zadania, oceny, rozliczenia i wiadomości od prowadzących.</p>
  <?php foreach ($ti['accounts'] as $a): ?>
  <form method="post" class="d-inline-block me-2 mb-2"><?= portal_csrf_field() ?><input type="hidden" name="op" value="go"><input type="hidden" name="account" value="<?= (int)$a['id'] ?>">
    <button class="btn btn-primary"<?= crm_portal_is_preview() ? ' disabled' : '' ?>><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Otwórz panel kursanta<?= count($ti['accounts']) > 1 ? ': ' . h((string)$a['client_name']) : '' ?></button></form>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<section class="mb-4" aria-labelledby="hPlan"><h2 class="h5" id="hPlan">Plan na najbliższe 2 tygodnie</h2>
<?php if ($ti['upcoming']): ?>
  <div class="table-responsive pu-card p-0"><table class="table mb-0"><caption class="visually-hidden">Najbliższe zajęcia</caption>
    <thead><tr><th scope="col">Data</th><th scope="col">Godzina</th><th scope="col">Kurs</th><th scope="col">Temat</th></tr></thead><tbody>
    <?php foreach ($ti['upcoming'] as $u): ?><tr><td><?= portal_date($u['lesson_date']) ?></td><td><?= h(substr((string)$u['time_from'], 0, 5) . ($u['time_to'] ? '–' . substr((string)$u['time_to'], 0, 5) : '')) ?></td><td><?= h((string)$u['name']) ?></td><td><?= h((string)$u['topic']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
<?php else: ?><p class="pu-muted">Brak zaplanowanych zajęć w najbliższych dwóch tygodniach.</p><?php endif; ?>
</section>

<section aria-labelledby="hKursy"><h2 class="h5" id="hKursy">Kursy</h2>
<?php if ($ti['courses']): ?>
  <ul class="list-unstyled">
  <?php foreach ($ti['courses'] as $k): ?>
    <li class="pu-card mb-2"><strong><?= h($k['name']) ?></strong> — <?= $k['active'] ? 'w trakcie' : 'zakończony' ?>
      <span class="d-block pu-muted small"><?= h(trim(portal_date($k['start']) . ($k['end'] ? ' – ' . portal_date($k['end']) : ''))) ?><?= $k['lessons'] ? ' · obecność ' . (int)$k['pct'] . '% (' . (int)$k['lessons'] . ' zajęć)' : '' ?></span></li>
  <?php endforeach; ?>
  </ul>
<?php else: ?><p class="pu-muted">Nie ma jeszcze kursów powiązanych z Twoim kontem.</p><?php endif; ?>
</section>
<?php portal_page_end();
