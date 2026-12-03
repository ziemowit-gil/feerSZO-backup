<?php
/**
 * crm/settings/portal.php — Portal beneficjenta: włączenie, sekcje, formularze do zapisów, statystyka logowań.
 * Portal: /uczestnik/ (includes/crm_portal.php). Wspólne logowanie z panelem kursanta TI.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_portal.php';
require_login();
require_module_enabled('crm_enabled', 'CRM');
crm_require('settings', 'write');
crm_migrate();
crm_portal_migrate();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    crm_setting_save('crm_portal_enabled', !empty($_POST['enabled']) ? '1' : '0');
    $sec = array_values(array_intersect(array_keys(CRM_PORTAL_SECTIONS), (array)($_POST['sections'] ?? [])));
    crm_setting_save('crm_portal_sections', json_encode($sec));
    crm_setting_save('crm_portal_forms', json_encode(array_values(array_map('intval', (array)($_POST['forms'] ?? [])))));
    flash_set('success', 'Zapisano ustawienia portalu beneficjenta.');
    header('Location: ' . APP_URL . '/crm/settings/portal.php'); exit;
}
$on = crm_portal_enabled();
$secs = crm_portal_sections();
$forms_sel = json_decode(crm_setting('crm_portal_forms'), true) ?: [];
$forms = db_all("SELECT id, title, slug FROM crm_web_forms WHERE is_active=1 ORDER BY title");
$stats = db_one("SELECT COUNT(DISTINCT CASE WHEN event='login' THEN contact_id END) AS users,
    SUM(CASE WHEN event='login' AND created_at >= ? THEN 1 ELSE 0 END) AS logins30,
    SUM(CASE WHEN event='invite_sent' THEN 1 ELSE 0 END) AS invites FROM crm_portal_log", [date('Y-m-d', strtotime('-30 days'))]);
$last = db_all("SELECT l.created_at, l.event, l.detail, c.id AS cid, c.imie_nazwisko FROM crm_portal_log l LEFT JOIN crm_contacts c ON c.id=l.contact_id
    WHERE l.event NOT IN ('preview') ORDER BY l.id DESC LIMIT 15");
$EV = ['login' => 'Logowanie', 'invite_sent' => 'Zaproszenie', 'link_sent' => 'Link logowania', 'consents' => 'Zmiana zgód', 'data_changed' => 'Zmiana danych',
       'from_ti' => 'Z panelu kursanta', 'case_new' => 'Nowa sprawa', 'case_reply' => 'Odpowiedź w sprawie', 'reply_notified' => 'Powiadomienie o odpowiedzi', 'to_ti' => 'Do panelu kursanta'];

$PAGE_TITLE = 'CRM — Portal beneficjenta';
include dirname(__DIR__) . '/includes/header_crm.php';
require __DIR__ . '/_nav.php';
?>
<h1 class="h5 mb-1"><i class="bi bi-person-badge me-2" aria-hidden="true"></i>Portal beneficjenta</h1>
<p class="small text-body-secondary mb-3">Jedno miejsce dla uczestników wszystkich działań fundacji (nie tylko instytucji szkoleniowej): ich działania, kursy TI (jeśli są kursantami), sprawy i wiadomości, dane, zgody na kontakt (CRM i TI), darowizny i zapisy.
  Logowanie: kod wysłany na e-mail z kartoteki (każdy beneficjent) albo login panelu kursanta (kursanci TI), na jednej stronie logowania.
  Portal włącza się każdej osobie osobno przyciskiem <strong>„Aktywuj portal”</strong> w kartotece (od razu wysyła zaproszenie). Osoby bez aktywacji nie wejdą, a kursanci logują się wtedy prosto do panelu kursanta.
  Adres: <a href="<?= h(crm_portal_url()) ?>" target="_blank" rel="noopener"><?= h(crm_portal_url()) ?></a></p>
<form method="post" class="card mb-3"><div class="card-body"><?= csrf_field() ?>
  <div class="form-check form-switch mb-3">
    <input class="form-check-input" type="checkbox" role="switch" name="enabled" value="1" id="pEn"<?= $on ? ' checked' : '' ?>>
    <label class="form-check-label fw-semibold" for="pEn">Portal włączony</label>
    <div class="small text-body-secondary">Gdy wyłączony, adres portalu pokazuje komunikat, a w panelu kursanta nie ma przycisku „Portal beneficjenta”.</div>
  </div>
  <fieldset class="mb-3"><legend class="h6">Sekcje widoczne w portalu</legend>
  <?php foreach (CRM_PORTAL_SECTIONS as $k => [$l, $i]): ?>
    <div class="form-check"><input class="form-check-input" type="checkbox" name="sections[]" value="<?= h($k) ?>" id="ps_<?= h($k) ?>"<?= in_array($k, $secs, true) ? ' checked' : '' ?>>
      <label class="form-check-label" for="ps_<?= h($k) ?>"><i class="bi <?= h($i) ?> me-1" aria-hidden="true"></i><?= h($l) ?></label></div>
  <?php endforeach; ?>
  </fieldset>
  <fieldset class="mb-3"><legend class="h6">Formularze w sekcji „Zapisy i formularze”</legend>
  <?php foreach ($forms as $f): ?>
    <div class="form-check"><input class="form-check-input" type="checkbox" name="forms[]" value="<?= (int)$f['id'] ?>" id="pf_<?= (int)$f['id'] ?>"<?= in_array((int)$f['id'], array_map('intval', $forms_sel), true) ? ' checked' : '' ?>>
      <label class="form-check-label" for="pf_<?= (int)$f['id'] ?>"><?= h($f['title']) ?></label></div>
  <?php endforeach; ?>
  <?php if (!$forms): ?><p class="small text-body-secondary mb-0">Brak aktywnych formularzy.</p><?php endif; ?>
  </fieldset>
  <button class="btn btn-crm-primary btn-sm">Zapisz</button>
</div></form>
<div class="row g-3 mb-3">
  <div class="col-sm-4"><div class="card"><div class="card-body"><div class="small text-body-secondary">Osoby, które się zalogowały</div><div class="h4 mb-0"><?= (int)($stats['users'] ?? 0) ?></div></div></div></div>
  <div class="col-sm-4"><div class="card"><div class="card-body"><div class="small text-body-secondary">Logowania w 30 dni</div><div class="h4 mb-0"><?= (int)($stats['logins30'] ?? 0) ?></div></div></div></div>
  <div class="col-sm-4"><div class="card"><div class="card-body"><div class="small text-body-secondary">Wysłane zaproszenia</div><div class="h4 mb-0"><?= (int)($stats['invites'] ?? 0) ?></div></div></div></div>
</div>
<?php if ($last): ?>
<div class="card"><div class="card-body"><h2 class="h6">Ostatnie zdarzenia</h2>
<table class="table table-sm mb-0"><thead><tr><th scope="col">Kiedy</th><th scope="col">Kto</th><th scope="col">Co</th></tr></thead><tbody>
<?php foreach ($last as $r): ?><tr><td><?= date('d.m.Y H:i', strtotime($r['created_at'])) ?></td>
  <td><?php if ($r['cid']): ?><a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$r['cid'] ?>"><?= h($r['imie_nazwisko']) ?></a><?php else: ?>—<?php endif; ?></td>
  <td><?= h($EV[$r['event']] ?? $r['event']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/_nav_end.php'; ?>
<?php include __DIR__ . '/../includes/footer_crm.php'; ?>
