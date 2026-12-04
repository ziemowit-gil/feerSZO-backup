<?php
/**
 * uczestnik/dane.php — moje dane: podgląd i samodzielna zmiana telefonu i adresu (historia zmian kartoteki
 * crm_contact_audit z autorem „Portal beneficjenta”, powiadomienie opiekuna). Zmiana e-maila (to także login)
 * i nazwiska — prośba do zespołu (sprawa w CRM). „Usuń moje dane” — wniosek potwierdzany mailem (includes/crm_privacy.php,
 * strona potwierdzenia uczestnik/usun-dane.php).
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
    } elseif (($_POST['op'] ?? '') === 'erase') {
        // Wniosek o usunięcie danych: mail z linkiem, dane znikają dopiero po potwierdzeniu (includes/crm_privacy.php)
        if (crm_portal_is_preview()) { header('Location: dane.php'); exit; }
        require_once dirname(__DIR__) . '/includes/crm_privacy.php';
        if (empty($_POST['understand'])) { portal_flash('err', 'Zaznacz pole „Rozumiem…”, żeby wysłać prośbę o usunięcie danych.'); header('Location: dane.php'); exit; }
        $r = crm_privacy_request_create($cid, 'portal');
        crm_portal_log($cid, 'erase_requested', $r['status'] ?: 'error');
        if (!$r['ok']) portal_flash('err', $r['error']);
        elseif ($r['status'] === 'blocked') portal_flash('ok', 'Przyjęliśmy wniosek' . ($r['ezd_znak'] !== '' ? ' i zarejestrowaliśmy go jako sprawę nr ' . $r['ezd_znak'] : '') . '. Części Twoich danych nie możemy usunąć od razu, bo łączą się z umową albo dokumentami, które musimy przechowywać. Zespół sprawdzi wniosek i odpowie Ci w ciągu miesiąca.');
        else portal_flash('ok', ($r['ezd_znak'] !== '' ? 'Zarejestrowaliśmy sprawę nr ' . $r['ezd_znak'] . '. ' : '') . 'Wysłaliśmy e-mail na adres ' . $c['email'] . '. Kliknij w nim przycisk, żeby potwierdzić usunięcie danych. Link jest ważny 7 dni.');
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
<?php require_once dirname(__DIR__) . '/includes/crm_privacy.php';
$eraseLast = crm_privacy_request_last($cid);
$erasePending = $eraseLast && $eraseLast['status'] === 'pending' && (string)$eraseLast['expires_at'] >= date('Y-m-d H:i:s'); ?>
<section class="pu-card mt-4" aria-labelledby="hErase"><h2 class="h5" id="hErase">Usuń moje dane</h2>
  <p>Możesz poprosić o usunięcie swoich danych z naszej bazy kontaktów. Wyślemy Ci e-mail z linkiem. Dane usuniemy dopiero wtedy, gdy klikniesz w nim przycisk i potwierdzisz.</p>
  <div class="row">
    <div class="col-md-6"><h3 class="h6">Co usuniemy</h3>
      <ul><li>imię i nazwisko, e-mail, telefon i adres</li><li>notatki i treść korespondencji z nami</li><li>zapisy na wydarzenia, tagi i dostęp do tego portalu</li></ul></div>
    <div class="col-md-6"><h3 class="h6">Co musi zostać</h3>
      <ul><li>umowy i dokumenty, które musimy przechowywać z mocy prawa (np. księgowe)</li><li>dane w systemie Fundacji poza bazą kontaktów, np. kadry i ewidencja szkoleń</li><li>informacja, że nie chcesz dostawać od nas wiadomości</li><li>Twój wniosek w rejestrze spraw (to dowód, że go wykonaliśmy)</li></ul></div>
  </div>
  <?php if ($erasePending): ?>
  <p class="mb-0" role="status"><strong>Czekamy na Twoje potwierdzenie<?= !empty($eraseLast['ezd_znak']) ? ' (sprawa nr ' . h($eraseLast['ezd_znak']) . ')' : '' ?>.</strong> Wysłaliśmy e-mail z linkiem, który jest ważny do <?= h(portal_date($eraseLast['expires_at'])) ?>. Jeśli maila nie ma, sprawdź folder ze spamem albo wyślij prośbę jeszcze raz.</p>
  <?php endif; ?>
  <button type="button" class="btn btn-outline-danger mt-2" data-pu-dialog="dErase" aria-haspopup="dialog"<?= crm_portal_is_preview() ? ' disabled' : '' ?>><i class="bi bi-trash me-1" aria-hidden="true"></i><?= $erasePending ? 'Wyślij prośbę jeszcze raz' : 'Usuń moje dane' ?></button>
</section>
<dialog class="pu-dialog" id="dErase" aria-labelledby="dEraseH" aria-describedby="dEraseD">
  <form method="post"><?= portal_csrf_field() ?><input type="hidden" name="op" value="erase">
    <h2 class="h4" id="dEraseH">Usunąć Twoje dane?</h2>
    <p id="dEraseD">Wyślemy e-mail na adres <strong><?= h($c['email'] ?: '—') ?></strong>. Dane usuniemy dopiero po kliknięciu przycisku w tym mailu. Potem nie zalogujesz się już do portalu, a usuniętych danych nie da się przywrócić.</p>
    <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="eraseOk" name="understand" value="1" required>
      <label class="form-check-label" for="eraseOk">Rozumiem, że po potwierdzeniu w mailu moich danych nie da się przywrócić.</label></div>
    <div class="d-flex flex-wrap gap-2 mt-3"><button class="btn btn-danger">Wyślij e-mail z potwierdzeniem</button><button type="button" class="btn btn-outline-dark" data-pu-close>Anuluj</button></div>
  </form>
</dialog>
<?php portal_page_end();
