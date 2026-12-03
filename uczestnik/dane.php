<?php
/**
 * uczestnik/dane.php — moje dane: podgląd i samodzielna zmiana telefonu i adresu (historia zmian kartoteki
 * crm_contact_audit z autorem „Portal beneficjenta”, powiadomienie opiekuna). Zmiana e-maila (to także login)
 * i nazwiska — prośba do zespołu (sprawa w CRM).
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('dane')) { header('Location: index.php'); exit; }
$cid = (int)$c['id'];
$F = ['telefon' => 'Telefon', 'addr_street' => 'Ulica', 'addr_house' => 'Numer domu', 'addr_flat' => 'Numer mieszkania', 'addr_postal' => 'Kod pocztowy', 'addr_city' => 'Miejscowość'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    crm_portal_csrf_check();
    if (($_POST['op'] ?? '') === 'save') {
        $new = []; $err = '';
        foreach ($F as $f => $l) $new[$f] = mb_substr(trim((string)($_POST[$f] ?? '')), 0, 120);
        if ($new['telefon'] !== '' && !preg_match('/^[+0-9 ()-]{7,20}$/', $new['telefon'])) $err = 'Numer telefonu może mieć tylko cyfry, spacje i znak +.';
        if ($new['addr_postal'] !== '' && !preg_match('/^\d{2}-\d{3}$/', $new['addr_postal'])) $err = 'Kod pocztowy wpisz w formacie 00-000.';
        if ($err) { portal_flash('err', $err); header('Location: dane.php'); exit; }
        $diff = array_filter($new, fn($v, $f) => (string)$c[$f] !== $v, ARRAY_FILTER_USE_BOTH);
        if ($diff) {
            foreach ($diff as $f => $v) {
                db_insert('crm_contact_audit', ['contact_id' => $cid, 'field' => $f, 'old_value' => $c[$f], 'new_value' => $v, 'user_id' => null, 'user_name' => 'Portal beneficjenta', 'created_at' => date('Y-m-d H:i:s')]);
            }
            $sets = implode(', ', array_map(fn($f) => "$f=?", array_keys($diff)));
            db_exec("UPDATE crm_contacts SET $sets, updated_at=? WHERE id=?", [...array_values($diff), date('Y-m-d H:i:s'), $cid]);
            if (isset($diff['addr_street']) || isset($diff['addr_city']) || isset($diff['addr_postal']) || isset($diff['addr_house']) || isset($diff['addr_flat'])) {
                $a = array_merge($c, $diff);
                $adr = trim($a['addr_street'] . ' ' . $a['addr_house'] . ($a['addr_flat'] !== '' ? '/' . $a['addr_flat'] : '') . ', ' . $a['addr_postal'] . ' ' . $a['addr_city'], ' ,');
                db_exec("UPDATE crm_contacts SET adres=? WHERE id=?", [$adr, $cid]);
            }
            crm_portal_notify_owner($c, 'Zmiana danych w portalu: ' . implode(', ', array_map(fn($f) => $F[$f], array_keys($diff))), APP_URL . '/crm/contact/view.php?id=' . $cid . '#cv-tab-data');
            crm_portal_log($cid, 'data_changed', implode(',', array_keys($diff)));
            portal_flash('ok', 'Zapisaliśmy zmiany.');
        } else portal_flash('ok', 'Nic się nie zmieniło.');
    } elseif (($_POST['op'] ?? '') === 'request') {
        $msg = trim((string)($_POST['msg'] ?? ''));
        if ($msg !== '') {
            $now = date('Y-m-d H:i:s');
            $case_id = (int)db_insert('crm_cases', ['contact_id' => $cid, 'title' => 'Portal: prośba o zmianę danych', 'description' => $msg, 'status' => 'open', 'priority' => 'medium',
                'owner_id' => ((int)$c['owner_id']) ?: null, 'created_at' => $now, 'updated_at' => $now]);
            if (function_exists('crm_case_ensure_number')) { try { crm_case_ensure_number($case_id); } catch (\Throwable $e) {} }
            db_insert('crm_case_notes', ['case_id' => $case_id, 'body' => $msg, 'created_at' => $now, 'portal' => 1]);
            crm_portal_notify_owner($c, 'Prośba o zmianę danych (portal)', APP_URL . '/crm/cases/view.php?id=' . $case_id);
            portal_flash('ok', 'Przekazaliśmy prośbę. Odpowiedź zobaczysz w „Sprawy i wiadomości”.');
        }
    }
    header('Location: dane.php'); exit;
}
portal_page_start('Moje dane', $c);
?>
<section class="pu-card mb-4" aria-labelledby="hStale"><h2 class="h5" id="hStale">Dane, które zmienia zespół</h2>
  <dl class="row mb-0">
    <dt class="col-sm-4">Imię i nazwisko</dt><dd class="col-sm-8"><?= h($c['imie_nazwisko']) ?></dd>
    <dt class="col-sm-4">E-mail (także do logowania)</dt><dd class="col-sm-8"><?= h($c['email'] ?: '—') ?></dd>
  </dl>
  <form method="post" class="mt-3"><?= portal_csrf_field() ?><input type="hidden" name="op" value="request">
    <label class="form-label" for="msg">Coś się zmieniło? Napisz, co poprawić</label>
    <textarea class="form-control mb-2" id="msg" name="msg" rows="2" maxlength="2000"></textarea>
    <button class="btn btn-outline-primary btn-sm"<?= crm_portal_is_preview() ? ' disabled' : '' ?>>Wyślij prośbę</button>
  </form>
</section>
<form method="post" class="pu-card" aria-labelledby="hEdit"><?= portal_csrf_field() ?><input type="hidden" name="op" value="save">
  <h2 class="h5" id="hEdit">Dane, które możesz zmienić sam(a)</h2>
  <div class="row g-3">
  <?php foreach ($F as $f => $l): $ac = ['telefon' => 'tel', 'addr_street' => 'address-line1', 'addr_postal' => 'postal-code', 'addr_city' => 'address-level2'][$f] ?? 'off'; ?>
    <div class="<?= $f === 'addr_street' || $f === 'addr_city' ? 'col-md-8' : 'col-md-4' ?>"><label class="form-label" for="f_<?= $f ?>"><?= h($l) ?></label>
      <input class="form-control" id="f_<?= $f ?>" name="<?= $f ?>" value="<?= h((string)$c[$f]) ?>" autocomplete="<?= $ac ?>"<?= $f === 'telefon' ? ' type="tel" inputmode="tel"' : '' ?><?= $f === 'addr_postal' ? ' inputmode="numeric" placeholder="00-000"' : '' ?>></div>
  <?php endforeach; ?>
  </div>
  <button class="btn btn-primary mt-3"<?= crm_portal_is_preview() ? ' disabled' : '' ?>>Zapisz zmiany</button>
</form>
<?php portal_page_end();
