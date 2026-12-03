<?php
/**
 * uczestnik/zgody.php — zgody na komunikację: stan każdego celu (crm_consent_purposes) i zmiana przez uczestnika.
 * Każda zmiana to nowe zdarzenie w historii zgód (source 'portal', IP, treść klauzuli w chwili udzielenia).
 * Rezygnacja z e-maili marketingowych (crm_contacts.email_opt_out) też tutaj.
 */
require __DIR__ . '/_boot.php';
require_once dirname(__DIR__) . '/includes/crm_consent.php';
if (is_file(dirname(__DIR__) . '/includes/ti_messages.php')) require_once dirname(__DIR__) . '/includes/ti_messages.php';
$c = portal_require();
if (!crm_portal_section_on('zgody')) { header('Location: index.php'); exit; }
$cid = (int)$c['id'];
$purposes = crm_consent_purposes(true);
$states = crm_consent_states($cid);
// Instytucja szkoleniowa: ustawienia powiadomień kont panelu kursanta (te same pola co zakładka Ustawienia w panelu)
const PORTAL_TI_PREFS = [
    'notify_email_messages'  => ['Wiadomości od prowadzących', 'e-mail'],
    'notify_sms_messages'    => ['Wiadomości od prowadzących', 'SMS'],
    'notify_sms_lessons'     => ['Przypomnienia o zajęciach', 'SMS'],
    'notify_email_dydaktyka' => ['Nowe materiały i zadania', 'e-mail'],
    'notify_sms_dydaktyka'   => ['Nowe materiały i zadania', 'SMS'],
];
$ti_accs = crm_portal_section_on('kursant') ? crm_portal_student_accounts($cid) : [];
$ti_ids = array_values(array_unique(array_map(fn($a) => (int)$a['client_id'], $ti_accs)));
$ti_clients = $ti_ids ? db_all("SELECT id, name, consent, preferred_contact_method FROM k30_clients WHERE id IN (" . implode(',', $ti_ids) . ")") : [];
$ti_nabor = [];
if ($ti_ids) { try { $ti_nabor = db_all("SELECT n.created_at, n.marketing_consent, n.image_consent, n.gdpr_accepted FROM ti_nabor_consents n JOIN ti_nabor_submissions s ON s.id=n.submission_id
    WHERE s.client_id IN (" . implode(',', $ti_ids) . ") ORDER BY n.created_at DESC LIMIT 1"); } catch (\Throwable $e) {} }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    crm_portal_csrf_check();
    $want = array_map('intval', (array)($_POST['on'] ?? []));
    $changed = 0;
    foreach ($purposes as $p) {
        $pid = (int)$p['id'];
        $st = $states[$pid] ?? null;
        $has = $st && (int)$st['granted'] === 1 && !crm_consent_is_expired($st, $p);
        $w = in_array($pid, $want, true);
        if ($w === $has) continue;
        crm_consent_record($cid, $pid, $w, ['source' => 'portal', 'source_detail' => 'Portal beneficjenta', 'ip' => $_SERVER['REMOTE_ADDR'] ?? null]);
        $changed++;
    }
    $opt = !empty($_POST['opt_out']) ? 1 : 0;
    if ($opt !== (int)$c['email_opt_out']) {
        db_exec("UPDATE crm_contacts SET email_opt_out=?, email_opt_out_at=? WHERE id=?", [$opt, $opt ? date('Y-m-d H:i:s') : null, $cid]);
        $changed++;
    }
    foreach ($ti_accs as $a) {
        $upd = [];
        foreach (PORTAL_TI_PREFS as $f => $_) {
            $v = !empty($_POST['ti'][(int)$a['id']][$f]) ? 1 : 0;
            if ($v !== (int)$a[$f]) $upd[$f] = $v;
        }
        if (!$upd) continue;
        db_update('k30_ti_student_accounts', $upd, (int)$a['id']);
        if (function_exists('ti_account_log')) ti_account_log((int)$a['id'], 'prefs_portal', 'Portal beneficjenta: ' . implode(', ', array_map(fn($f, $v) => $f . '=' . $v, array_keys($upd), $upd)), null, 'Portal beneficjenta', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $changed += count($upd);
    }
    if ($changed) crm_portal_log($cid, 'consents', $changed . ' zmian');
    portal_flash('ok', $changed ? 'Zapisaliśmy Twoje zgody.' : 'Nic się nie zmieniło.');
    header('Location: zgody.php'); exit;
}
portal_page_start('Zgody na kontakt', $c);
?>
<p>Zdecyduj, jak możemy się z Tobą kontaktować. Zgodę możesz w każdej chwili wycofać — nie wpływa to na to, co zrobiliśmy wcześniej.
  Wiadomości dotyczące Twoich zajęć i spraw wysyłamy niezależnie od zgód marketingowych.</p>
<form method="post" class="pu-card"><?= portal_csrf_field() ?>
  <fieldset><legend class="h5">Moje zgody</legend>
  <?php foreach ($purposes as $p): $pid = (int)$p['id']; $st = $states[$pid] ?? null;
    $has = $st && (int)$st['granted'] === 1 && !crm_consent_is_expired($st, $p); [$lbl] = crm_consent_state_label($st, $p); ?>
    <div class="form-check form-switch mb-3">
      <input class="form-check-input" type="checkbox" role="switch" name="on[]" value="<?= $pid ?>" id="z<?= $pid ?>"<?= $has ? ' checked' : '' ?> aria-describedby="zd<?= $pid ?>">
      <label class="form-check-label fw-semibold" for="z<?= $pid ?>"><?= h($p['nazwa']) ?></label>
      <div class="small pu-muted" id="zd<?= $pid ?>"><?= h(trim((string)($p['opis'] ?: $p['klauzula']))) ?>
        <span class="d-block">Teraz: <?= h($lbl) ?><?= $st ? ' (' . portal_date($st['event_at']) . ')' : '' ?></span></div>
    </div>
  <?php endforeach; ?>
  <?php if (!$purposes): ?><p class="pu-muted">Nie ma zgód do ustawienia.</p><?php endif; ?>
  </fieldset>
  <div class="form-check mb-3 border-top pt-3">
    <input class="form-check-input" type="checkbox" name="opt_out" value="1" id="optout"<?= (int)$c['email_opt_out'] ? ' checked' : '' ?>>
    <label class="form-check-label" for="optout">Nie chcę dostawać newsletterów ani wiadomości informacyjnych e-mailem</label>
  </div>
  <?php if ($ti_accs): ?>
  <fieldset class="border-top pt-3 mb-3"><legend class="h5">Kursy (instytucja szkoleniowa) — jak mamy Cię powiadamiać</legend>
    <p class="small pu-muted">To te same ustawienia co w panelu kursanta. Wiadomości o zmianach zajęć i rozliczeniach wysyłamy zawsze.</p>
    <?php foreach ($ti_accs as $a): $aid = (int)$a['id']; ?>
      <?php if (count($ti_accs) > 1): ?><p class="fw-semibold mb-1"><?= h($a['client_name']) ?> (login <?= h($a['login'] ?? '') ?>)</p><?php endif; ?>
      <div class="table-responsive"><table class="table table-sm align-middle mb-3"><caption class="visually-hidden">Powiadomienia z panelu kursanta</caption>
        <thead><tr><th scope="col">Rodzaj</th><th scope="col" class="text-center">E-mail</th><th scope="col" class="text-center">SMS</th></tr></thead><tbody>
        <?php $rows = []; foreach (PORTAL_TI_PREFS as $f => [$l, $ch]) $rows[$l][$ch] = $f;
        foreach ($rows as $l => $chs): ?><tr><th scope="row" class="fw-normal"><?= h($l) ?></th>
          <?php foreach (['e-mail', 'SMS'] as $ch): $f = $chs[$ch] ?? null; ?><td class="text-center"><?php if ($f): ?>
            <input class="form-check-input" type="checkbox" name="ti[<?= $aid ?>][<?= $f ?>]" value="1" id="ti<?= $aid ?>_<?= $f ?>"<?= (int)$a[$f] ? ' checked' : '' ?>>
            <label class="visually-hidden" for="ti<?= $aid ?>_<?= $f ?>"><?= h($l . ' — ' . $ch) ?></label><?php else: ?><span aria-label="nie dotyczy">—</span><?php endif; ?></td><?php endforeach; ?>
        </tr><?php endforeach; ?></tbody></table></div>
    <?php endforeach; ?>
    <ul class="small pu-muted mb-0">
      <?php foreach ($ti_clients as $k): ?><li>Zgoda na przetwarzanie danych w instytucji szkoleniowej<?= count($ti_clients) > 1 ? ' (' . h($k['name']) . ')' : '' ?>: <strong><?= (int)$k['consent'] ? 'udzielona' : 'brak' ?></strong><?= $k['preferred_contact_method'] ? ' · preferowany kontakt: ' . h($k['preferred_contact_method'] === 'phone' ? 'telefon' : ($k['preferred_contact_method'] === 'sms' ? 'SMS' : 'e-mail')) : '' ?></li><?php endforeach; ?>
      <?php foreach ($ti_nabor as $n): ?><li>Zgłoszenie na kurs z <?= portal_date($n['created_at']) ?>: informacje marketingowe — <strong><?= (int)$n['marketing_consent'] ? 'tak' : 'nie' ?></strong>, wizerunek — <strong><?= (int)$n['image_consent'] ? 'tak' : 'nie' ?></strong>. Chcesz to zmienić? Napisz w „Sprawy i wiadomości”.</li><?php endforeach; ?>
    </ul>
  </fieldset>
  <?php endif; ?>
  <button class="btn btn-primary"<?= crm_portal_is_preview() ? ' disabled' : '' ?>>Zapisz zgody</button>
</form>
<?php portal_page_end();
