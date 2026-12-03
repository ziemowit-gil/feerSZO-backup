<?php
/**
 * uczestnik/upowaznieni.php — „Upoważnione osoby” w sekcji Ty Portalu beneficjenta (2026-12-04).
 * Podgląd osób upoważnionych w Ewidencji Uczestników TI (k30_ti_authorized_persons) do wglądu w konto kursanta:
 * imię i nazwisko, e-mail, od kiedy, kto dodał, cofnięcia. Zmiana (dodanie, cofnięcie) to prośba: zakłada sprawę
 * w CRM dla opiekuna kontaktu, a upoważnienie zmienia pracownik w Ewidencji (wymaga podpisanego skanu).
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
$cid = (int)$c['id'];
$accounts = crm_portal_student_accounts($cid);
if (!$accounts) { header('Location: index.php'); exit; }
$accById = array_column($accounts, null, 'id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    crm_portal_csrf_check();
    if (crm_portal_is_preview()) { portal_flash('err', 'W podglądzie nie można wysyłać próśb.'); header('Location: upowaznieni.php'); exit; }
    $op = (string)($_POST['op'] ?? '');
    $acc = $accById[(int)($_POST['account'] ?? 0)] ?? null;
    $note = trim((string)($_POST['note'] ?? ''));
    if (!$acc || !in_array($op, ['add', 'revoke'], true) || mb_strlen($note) > 2000) { portal_flash('err', 'Nie udało się wysłać prośby. Spróbuj jeszcze raz.'); header('Location: upowaznieni.php'); exit; }
    if ($op === 'revoke') {
        $p = db_one("SELECT name, email FROM k30_ti_authorized_persons WHERE id=? AND student_account_id=? AND revoked_at IS NULL", [(int)($_POST['person'] ?? 0), (int)$acc['id']]);
        if (!$p) { portal_flash('err', 'Nie ma takiej upoważnionej osoby.'); header('Location: upowaznieni.php'); exit; }
        $title = 'Cofnięcie upoważnienia: ' . $p['name'];
        $body = "Proszę o cofnięcie upoważnienia osoby {$p['name']}" . ($p['email'] !== '' ? " ({$p['email']})" : '') . " do konta kursanta {$acc['client_name']} (login {$acc['login']}).";
    } else {
        $name = trim((string)($_POST['name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            portal_flash('err', 'Wpisz imię i nazwisko osoby (i poprawny e-mail, jeśli go podajesz).'); header('Location: upowaznieni.php#hAdd'); exit;
        }
        $title = 'Nowe upoważnienie: ' . $name;
        $body = "Proszę o upoważnienie osoby {$name}" . ($email !== '' ? " ({$email})" : '') . " do wglądu w konto kursanta {$acc['client_name']} (login {$acc['login']}).";
    }
    if ($note !== '') $body .= "\n\nUwagi: " . $note;
    $now = date('Y-m-d H:i:s');
    $case_id = (int)db_insert('crm_cases', ['contact_id' => $cid, 'title' => 'Portal: ' . mb_substr($title, 0, 150), 'description' => $body,
        'status' => 'open', 'priority' => 'medium', 'owner_id' => ((int)$c['owner_id']) ?: null, 'created_by' => null, 'created_at' => $now, 'updated_at' => $now]);
    if (function_exists('crm_case_ensure_number')) { try { crm_case_ensure_number($case_id); } catch (\Throwable $e) {} }
    db_insert('crm_case_notes', ['case_id' => $case_id, 'body' => $body, 'created_by' => null, 'created_at' => $now, 'portal' => 1]);
    crm_portal_notify_owner($c, $title . ' (prośba z portalu)', APP_URL . '/crm/cases/view.php?id=' . $case_id);
    crm_portal_log($cid, 'authp_' . $op, (string)$case_id);
    portal_flash('ok', 'Prośba wysłana. Zmianę wprowadzi pracownik Fundacji, a odpowiedź zobaczysz w „Sprawach i wiadomościach”.');
    header('Location: upowaznieni.php'); exit;
}

$in = implode(',', array_map('intval', array_keys($accById)));
$people = [];
try { foreach (db_all("SELECT * FROM k30_ti_authorized_persons WHERE student_account_id IN ($in) ORDER BY revoked_at IS NOT NULL, created_at DESC") as $p) $people[(int)$p['student_account_id']][] = $p; } catch (\Throwable $e) {}

portal_page_start('Upoważnione osoby', $c);
?>
<p class="mb-4">Upoważniona osoba może zajrzeć do Twojego konta kursanta: lekcji, frekwencji i rozliczeń. Upoważnienie dodaje albo cofa pracownik Fundacji na podstawie podpisanego oświadczenia. Tu widzisz, kto je ma, i możesz poprosić o zmianę.</p>
<?php foreach ($accounts as $a): $list = $people[(int)$a['id']] ?? []; $active = array_filter($list, fn($p) => !$p['revoked_at'] && (int)$p['is_active'] === 1); ?>
<section class="pu-card mb-4" aria-labelledby="hAcc<?= (int)$a['id'] ?>">
  <h2 class="h5" id="hAcc<?= (int)$a['id'] ?>"><i class="bi bi-person-badge me-2" aria-hidden="true"></i><?= h((string)$a['client_name']) ?> <span class="pu-muted small fw-normal">(login <?= h((string)$a['login']) ?>)</span></h2>
  <?php if (!empty($a['is_minor'])): ?>
    <p class="mb-0 pu-muted">To konto osoby niepełnoletniej. Wgląd ma rodzic albo opiekun, upoważnień się tu nie dodaje.</p>
  <?php elseif (!$list): ?>
    <p class="pu-muted">Nikt nie jest upoważniony do tego konta.</p>
  <?php else: ?>
  <ul class="pu-authp">
    <?php foreach ($list as $p): $on = !$p['revoked_at'] && (int)$p['is_active'] === 1; ?>
    <li>
      <div class="flex-grow-1">
        <strong><?= h((string)$p['name']) ?></strong><?php if ($p['email'] !== ''): ?> <span class="pu-muted">· <?= h((string)$p['email']) ?></span><?php endif; ?>
        <span class="d-block small"><?= $on ? 'Upoważniona od ' . portal_date($p['created_at']) : 'Upoważnienie cofnięte ' . portal_date($p['revoked_at']) ?><?= $p['reason'] !== '' ? ' · ' . h((string)$p['reason']) : '' ?><?= $on && $p['last_login'] ? ' · ostatnio zajrzała ' . portal_date($p['last_login']) : '' ?></span>
      </div>
      <span class="pu-st <?= $on ? 'pu-st-done' : 'pu-st-off' ?>"><?= $on ? 'Aktywne' : 'Cofnięte' ?></span>
      <?php if ($on && !crm_portal_is_preview()): ?>
      <details class="w-100 mt-1"><summary>Poproś o cofnięcie<span class="visually-hidden"> upoważnienia osoby <?= h((string)$p['name']) ?></span></summary>
        <form method="post" class="mt-2"><?= portal_csrf_field() ?><input type="hidden" name="op" value="revoke"><input type="hidden" name="account" value="<?= (int)$a['id'] ?>"><input type="hidden" name="person" value="<?= (int)$p['id'] ?>">
          <label class="form-label" for="rn<?= (int)$p['id'] ?>">Uwagi (nieobowiązkowe)</label>
          <textarea class="form-control mb-2" id="rn<?= (int)$p['id'] ?>" name="note" rows="2" maxlength="2000"></textarea>
          <button class="btn btn-outline-danger">Wyślij prośbę o cofnięcie</button></form></details>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (empty($a['is_minor']) && !crm_portal_is_preview()): ?>
  <details class="mt-3"<?= $active ? '' : ' open' ?>><summary class="fw-semibold" id="hAdd">Poproś o upoważnienie nowej osoby</summary>
    <form method="post" class="mt-2" style="max-width:34rem"><?= portal_csrf_field() ?><input type="hidden" name="op" value="add"><input type="hidden" name="account" value="<?= (int)$a['id'] ?>">
      <label class="form-label" for="an<?= (int)$a['id'] ?>">Imię i nazwisko</label>
      <input class="form-control mb-2" id="an<?= (int)$a['id'] ?>" name="name" required maxlength="150" autocomplete="off">
      <label class="form-label" for="ae<?= (int)$a['id'] ?>">E-mail (nieobowiązkowy)</label>
      <input class="form-control mb-2" type="email" id="ae<?= (int)$a['id'] ?>" name="email" maxlength="200" autocomplete="off">
      <label class="form-label" for="ao<?= (int)$a['id'] ?>">Uwagi (nieobowiązkowe)</label>
      <textarea class="form-control mb-2" id="ao<?= (int)$a['id'] ?>" name="note" rows="2" maxlength="2000"></textarea>
      <p class="form-text">Przygotujemy oświadczenie do podpisu i odezwiemy się w „Sprawach i wiadomościach”.</p>
      <button class="btn btn-primary">Wyślij prośbę</button></form></details>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<style>
.pu-authp { list-style:none; padding:0; margin:0; }
.pu-authp > li { display:flex; flex-wrap:wrap; align-items:flex-start; gap:.5rem 1rem; padding:.75rem 0; border-top:1px solid var(--pu-line); }
.pu-authp > li:first-child { border-top:0; }
.pu-authp summary, .pu-card details > summary { min-height:2.75rem; display:inline-flex; align-items:center; cursor:pointer; color:var(--pu-blue-d); }
</style>
<?php portal_page_end();
