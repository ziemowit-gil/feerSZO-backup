<?php
/**
 * uczestnik/sekrety.php — „Hasła i poufne dane” (2026-12-04): beneficjent przekazuje Fundacji hasło, numer konta albo inne
 * poufne dane jednorazowym linkiem Sekrety FEER (includes/crm_sekrety.php → crm_sekrety_receive: mail do opiekuna kontaktu
 * albo na adres Fundacji, link 3 dni, 1 otwarcie) i widzi, kiedy Fundacja wysłała mu dane (bez treści i bez linków).
 * W SZO nie ma treści ani klucza linku. Pracownik działający w imieniu beneficjenta też może przekazać dane (podpisane jego nazwiskiem).
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/includes/crm_sekrety.php';
if (!crm_portal_section_on('sekrety') || !crm_sekrety_enabled()) { header('Location: index.php'); exit; }
$cid = (int)$c['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    crm_portal_csrf_check();
    $r = crm_sekrety_receive($c, (string)($_POST['secret'] ?? ''), (string)($_POST['label'] ?? ''), crm_portal_actor());
    unset($_POST['secret']);
    if ($r['ok']) {
        crm_portal_log($cid, 'secret_in', mb_substr(trim((string)($_POST['label'] ?? '')), 0, 60));
        crm_portal_notify_owner($c, 'Poufne dane z portalu', APP_URL . '/crm/contact/view.php?id=' . $cid);
        portal_flash('ok', 'Gotowe. Dane trafiły bezpiecznie do: ' . $r['to'] . '. Nie musisz ich już nigdzie wysyłać.');
    } else {
        portal_flash('err', $r['error']);
    }
    header('Location: sekrety.php'); exit;
}

crm_sekrety_migrate();
$rows = crm_all("SELECT * FROM crm_secret_shares WHERE contact_id=? AND status='wysłany' ORDER BY id DESC LIMIT 30", [$cid]);
$out = array_values(array_filter($rows, fn($r) => ($r['direction'] ?? 'out') === 'out'));
$in  = array_values(array_filter($rows, fn($r) => ($r['direction'] ?? 'out') === 'in'));
$to  = crm_sekrety_inbox_for($c);
$state = function (array $r): string {
    if (!empty($r['deleted_at'])) return 'Unieważniony';
    return strtotime((string)$r['expires_at']) > time() ? 'Ważny do ' . date('d.m.Y H:i', strtotime((string)$r['expires_at'])) : 'Wygasł';
};

portal_page_start('Hasła i poufne dane', $c);
?>
<p class="pu-muted" style="max-width:44rem">Tu bezpiecznie przekażesz nam hasło, numer konta albo inne poufne dane. Nie wysyłaj ich zwykłym mailem ani w wiadomości w sprawie.</p>

<section class="pu-card mb-4" aria-labelledby="skNew">
  <h2 id="skNew" class="h5">Przekaż nam dane</h2>
  <?php if (crm_portal_is_preview()): ?>
  <p class="mb-0">W podglądzie pracownika przekazywanie danych jest wyłączone.</p>
  <?php elseif ($to['email'] === ''): ?>
  <p class="mb-0">Przekazywanie danych jest chwilowo niedostępne. Napisz do nas w <a href="sprawy.php">sprawach i wiadomościach</a>.</p>
  <?php else: ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= h(crm_portal_csrf()) ?>">
    <div class="mb-3">
      <label class="form-label fw-semibold" for="skLabel">Czego dotyczą dane <span class="fw-normal">(nieobowiązkowe)</span></label>
      <input type="text" class="form-control" id="skLabel" name="label" maxlength="60" aria-describedby="skLabelHelp">
      <div class="form-text" id="skLabelHelp">Na przykład „hasło do ePUAP”. Nie wpisuj tu samych danych, ten opis widać w historii.</div>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="skSecret">Dane do przekazania</label>
      <textarea class="form-control" id="skSecret" name="secret" rows="4" maxlength="10000" required spellcheck="false" autocomplete="off" aria-describedby="skSecretHelp"></textarea>
      <div class="form-text" id="skSecretHelp">Dostanie je <?= h($to['uid'] ? 'Twój opiekun w Fundacji: ' . $to['name'] : 'biuro Fundacji') ?>, jednorazowym linkiem ważnym 3 dni. Link otworzy się tylko raz. Nie zapisujemy tych danych w systemie.</div>
    </div>
    <button type="submit" class="btn btn-primary"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Przekaż bezpiecznie</button>
  </form>
  <?php endif; ?>
</section>

<section class="pu-card mb-4" aria-labelledby="skOut">
  <h2 id="skOut" class="h5">Dane, które Ci wysłaliśmy</h2>
  <?php if (!$out): ?>
  <p class="mb-0 pu-muted">Nie wysyłaliśmy Ci jeszcze żadnych haseł ani poufnych danych.</p>
  <?php else: ?>
  <p class="pu-muted small">Link przyszedł e-mailem albo SMS-em i działa tylko przez podany czas. Gdy wygaśnie, napisz do nas, wyślemy nowy.</p>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <caption class="visually-hidden">Dane wysłane przez Fundację</caption>
    <thead><tr><th scope="col">Kiedy</th><th scope="col">Czego dotyczy</th><th scope="col">Jak</th><th scope="col">Kto wysłał</th><th scope="col">Stan</th></tr></thead>
    <tbody><?php foreach ($out as $r): ?>
      <tr><td><?= h(date('d.m.Y H:i', strtotime((string)$r['created_at']))) ?></td><td><?= h((string)$r['label'] ?: 'Dane dostępowe') ?></td>
        <td><?= $r['channel'] === 'sms' ? 'SMS' : 'e-mail' ?></td><td><?= h((string)$r['sent_by_name']) ?></td><td><?= h($state($r)) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php if ($in): ?>
<section class="pu-card mb-4" aria-labelledby="skIn">
  <h2 id="skIn" class="h5">Dane, które nam przekazano</h2>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <caption class="visually-hidden">Dane przekazane Fundacji przez portal</caption>
    <thead><tr><th scope="col">Kiedy</th><th scope="col">Czego dotyczy</th><th scope="col">Kto przekazał</th><th scope="col">Link</th></tr></thead>
    <tbody><?php foreach ($in as $r): ?>
      <tr><td><?= h(date('d.m.Y H:i', strtotime((string)$r['created_at']))) ?></td><td><?= h((string)$r['label'] ?: 'Poufne dane') ?></td>
        <td><?= h(str_starts_with((string)$r['sent_by_name'], 'Pracownik') ? (string)$r['sent_by_name'] : 'Ty') ?></td><td><?= h($state($r)) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
</section>
<?php endif; ?>
<?php portal_page_end();
