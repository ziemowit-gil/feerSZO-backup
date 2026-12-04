<?php
/**
 * crm/includes/secret_send_modal.php — okno „Wyślij sekret” na karcie kontaktu (crm/contact/view.php).
 * Wymaga $contact (wiersz crm_contacts). Wysyłka: crm/api/secret_send.php. Sekret wpisany w pole idzie
 * tylko do API i po wysyłce jest czyszczony z formularza.
 */
if (!isset($contact) || !function_exists('crm_sekrety_enabled')) return;
$_ss_cid   = (int)$contact['id'];
$_ss_email = trim((string)($contact['email'] ?? ''));
$_ss_phone = trim((string)($contact['telefon'] ?? ''));
$_ss_hasEmail = (bool)filter_var($_ss_email, FILTER_VALIDATE_EMAIL);
$_ss_hasPhone = strlen(preg_replace('/\D/', '', $_ss_phone)) >= 9;
$_ss_rows  = crm_sekrety_shares($_ss_cid, 10);
?>
<style>
#secretSendModal .ss-help { color:#4A4A4A; }
#secretSendModal .ss-ok { color:#0F5132; }
#secretSendModal .ss-bad { color:#9B1C1C; }
#secretSendModal textarea { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; }
</style>
<div class="modal fade" id="secretSendModal" tabindex="-1" aria-labelledby="secretSendTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <form id="secretSendForm" autocomplete="off" novalidate>
        <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="contact_id" value="<?= $_ss_cid ?>">
        <input type="hidden" name="op" value="send">
        <div class="modal-header py-2">
          <h2 class="modal-title h6 fw-bold" id="secretSendTitle"><i class="bi bi-key-fill me-2" aria-hidden="true"></i>Wyślij hasło jednorazowym linkiem</h2>
          <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>
        <div class="modal-body">
          <p class="ss-help small">Wklej hasło albo dane dostępowe. SZO zaszyfruje je, założy jednorazowy link w Sekretach FEER i wyśle go kontaktowi. Treści nie zapisujemy w SZO; zostaje tylko informacja o wysyłce.</p>
          <div class="mb-3">
            <label class="form-label fw-semibold" for="ssSecret">Sekret</label>
            <textarea class="form-control" id="ssSecret" name="secret" rows="4" maxlength="10000" required spellcheck="false" autocomplete="off" autocapitalize="off" data-lpignore="true"></textarea>
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold" for="ssLabel">Czego dotyczy (opcjonalnie)</label>
            <input type="text" class="form-control" id="ssLabel" name="label" maxlength="60" aria-describedby="ssLabelHelp" placeholder="np. konto w Panelu Kursanta">
            <div id="ssLabelHelp" class="form-text ss-help">Opis trafi do wiadomości i historii kontaktu, więc nie wpisuj tu hasła.</div>
          </div>
          <fieldset class="mb-3">
            <legend class="form-label fw-semibold fs-6">Wyślij przez</legend>
            <div class="form-check">
              <input class="form-check-input" type="radio" name="channel" id="ssChEmail" value="email"<?= $_ss_hasEmail ? ' checked' : ' disabled' ?>>
              <label class="form-check-label" for="ssChEmail">E-mail<?= $_ss_hasEmail ? ': ' . h($_ss_email) : ' (kontakt nie ma adresu)' ?></label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="radio" name="channel" id="ssChSms" value="sms"<?= $_ss_hasPhone ? (!$_ss_hasEmail ? ' checked' : '') : ' disabled' ?>>
              <label class="form-check-label" for="ssChSms">SMS<?= $_ss_hasPhone ? ': ' . h(crm_sekrety_mask_phone($_ss_phone)) : ' (kontakt nie ma numeru)' ?></label>
            </div>
          </fieldset>
          <div class="row g-3">
            <div class="col-sm-6">
              <label class="form-label fw-semibold" for="ssExpires">Link ważny przez</label>
              <select class="form-select" id="ssExpires" name="expires">
                <?php foreach (CRM_SEKRETY_EXPIRES as $_k => $_l): ?><option value="<?= h($_k) ?>"<?= $_k === '1D' ? ' selected' : '' ?>><?= h($_l) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-semibold" for="ssViews">Ile razy można otworzyć</label>
              <select class="form-select" id="ssViews" name="max_views">
                <?php for ($_i = 1; $_i <= 5; $_i++): ?><option value="<?= $_i ?>"><?= $_i ?></option><?php endfor; ?>
              </select>
            </div>
          </div>
          <div id="ssResult" class="mt-3 fw-semibold" role="status" aria-live="polite"></div>

          <h3 class="h6 fw-bold mt-4">Wysłane do tego kontaktu</h3>
          <div class="table-responsive"><table class="table table-sm align-middle mb-0" id="ssTable">
            <caption class="visually-hidden">Wysłane linki z sekretami</caption>
            <thead><tr><th scope="col">Kiedy</th><th scope="col">Kanał</th><th scope="col">Kto</th><th scope="col">Ważny do</th><th scope="col">Stan</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
            <tbody>
            <?php if (!$_ss_rows): ?><tr class="ss-empty"><td colspan="6" class="ss-help">Jeszcze nic nie wysłano.</td></tr><?php endif; ?>
            <?php foreach ($_ss_rows as $_r): $_active = $_r['status'] === 'wysłany' && strtotime((string)$_r['expires_at']) > time(); ?>
              <tr>
                <td><?= h(date('d.m.Y H:i', strtotime((string)$_r['created_at']))) ?></td>
                <td><?= $_r['channel'] === 'sms' ? 'SMS' : 'e-mail' ?><?= $_r['label'] !== '' ? '<span class="d-block small ss-help">' . h((string)$_r['label']) . '</span>' : '' ?></td>
                <td><?= h((string)$_r['sent_by_name']) ?></td>
                <td><?= h(date('d.m.Y H:i', strtotime((string)$_r['expires_at']))) ?></td>
                <td><?= h($_r['status'] === 'wysłany' && !$_active ? 'wygasł' : (string)$_r['status']) ?></td>
                <td><?php if ($_active): ?><button type="button" class="btn btn-sm btn-outline-danger ss-revoke" data-id="<?= (int)$_r['id'] ?>">Unieważnij</button><?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
        <div class="modal-footer py-2">
          <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Zamknij</button>
          <button type="submit" class="btn btn-primary btn-sm" id="ssSubmit"<?= ($_ss_hasEmail || $_ss_hasPhone) ? '' : ' disabled' ?>><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij link</button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
(function () {
  var form = document.getElementById('secretSendForm');
  if (!form) return;
  var api = <?= json_encode(APP_URL . '/crm/api/secret_send.php') ?>;
  var out = document.getElementById('ssResult'), btn = document.getElementById('ssSubmit'), secret = document.getElementById('ssSecret');
  var modal = document.getElementById('secretSendModal');
  function say(ok, msg) { out.className = 'mt-3 fw-semibold ' + (ok ? 'ss-ok' : 'ss-bad'); out.textContent = msg; }
  function td(text) { var c = document.createElement('td'); c.textContent = text; return c; }
  // Po zamknięciu okna sekret znika z formularza.
  modal.addEventListener('hidden.bs.modal', function () { secret.value = ''; out.textContent = ''; });
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (secret.value.trim() === '') { say(false, 'Wpisz sekret do wysłania.'); secret.focus(); return; }
    btn.disabled = true; say(true, 'Wysyłam…');
    fetch(api, { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        btn.disabled = false;
        if (d.ok) secret.value = '';
        say(!!d.ok, d.ok ? d.message : (d.error || 'Nie udało się wysłać.'));
        if (d.share) {
          var tb = document.querySelector('#ssTable tbody'), empty = tb.querySelector('.ss-empty');
          if (empty) empty.remove();
          var tr = document.createElement('tr');
          [d.share.created, d.share.channel, d.share.by, d.share.expires, d.share.status].forEach(function (v) { tr.appendChild(td(v)); });
          tr.appendChild(td(''));
          tb.insertBefore(tr, tb.firstChild);
        }
      })
      .catch(function () { btn.disabled = false; say(false, 'Brak połączenia z SZO. Spróbuj ponownie.'); });
  });
  document.getElementById('ssTable').addEventListener('click', function (e) {
    var b = e.target.closest('.ss-revoke');
    if (!b || !confirm('Unieważnić ten link? Kontakt nie otworzy już sekretu.')) return;
    var fd = new FormData();
    fd.append('_csrf', form.elements['_csrf'].value); fd.append('contact_id', form.elements['contact_id'].value);
    fd.append('op', 'revoke'); fd.append('share_id', b.dataset.id);
    b.disabled = true;
    fetch(api, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      say(!!d.ok, d.ok ? d.message : d.error);
      if (d.ok) { b.closest('tr').children[4].textContent = 'unieważniony'; b.remove(); } else b.disabled = false;
    }).catch(function () { b.disabled = false; say(false, 'Brak połączenia z SZO.'); });
  });
})();
</script>
