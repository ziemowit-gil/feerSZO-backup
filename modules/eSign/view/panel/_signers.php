<?php
/**
 * modules/eSign/view/panel/_signers.php — edytor listy podpisujących (wspólny: nowa koperta i kreator umów).
 * Zmienne: $me (zalogowany: id, name, email, phone), $rows (opcjonalnie: wiersze do odtworzenia po błędzie).
 * Pola: signer[name][], signer[email][], signer[phone][], signer[auth][], signer[ord][], signer[role][], signer[user_id][].
 */
$rows = $rows ?? [];
if (!$rows) $rows = [['name' => '', 'email' => '', 'phone' => '', 'auth' => 'email', 'ord' => 1, 'role' => '', 'user_id' => '']];
$esSms = ESign::smsEnabled();
$esRow = static function (array $r, int $i) use ($esSms): string {
    $v = fn($k, $d = '') => h((string)($r[$k] ?? $d));
    $auth = ($r['auth'] ?? 'email') === 'sms' && $esSms ? 'sms' : 'email';
    return '<fieldset class="es-row border rounded p-2 mb-2" data-row>'
        . '<legend class="float-none w-auto px-1 fs-6 mb-0 fw-semibold">Osoba <span data-n>' . ($i + 1) . '</span></legend>'
        . '<input type="hidden" name="signer[user_id][]" value="' . $v('user_id') . '">'
        . '<div class="row g-2">'
        . '<div class="col-md-4"><label class="form-label small mb-0" for="es-n' . $i . '">Imię i nazwisko</label><input class="form-control form-control-sm" id="es-n' . $i . '" name="signer[name][]" value="' . $v('name') . '" autocomplete="off"></div>'
        . '<div class="col-md-4"><label class="form-label small mb-0" for="es-e' . $i . '">E-mail (link do podpisu)</label><input type="email" class="form-control form-control-sm" id="es-e' . $i . '" name="signer[email][]" value="' . $v('email') . '" autocomplete="off"></div>'
        . '<div class="col-md-4"><label class="form-label small mb-0" for="es-p' . $i . '">Telefon (nieobowiązkowy)</label><input type="tel" class="form-control form-control-sm" id="es-p' . $i . '" name="signer[phone][]" value="' . $v('phone') . '" autocomplete="off"></div>'
        . '<div class="col-md-4"><label class="form-label small mb-0" for="es-r' . $i . '">Rola w dokumencie (opcjonalnie)</label><input class="form-control form-control-sm" id="es-r' . $i . '" name="signer[role][]" value="' . $v('role') . '" placeholder="np. Zleceniobiorca, Prezes Zarządu"></div>'
        . '<div class="col-6 col-md-3"><label class="form-label small mb-0" for="es-a' . $i . '">Kod potwierdzenia</label><select class="form-select form-select-sm" id="es-a' . $i . '" name="signer[auth][]"><option value="email"' . ($auth === 'email' ? ' selected' : '') . '>E-mail</option><option value="sms"' . ($auth === 'sms' ? ' selected' : '') . ($esSms ? '' : ' disabled') . '>SMS' . ($esSms ? ' (wyjątkowo)' : ' (chwilowo niedostępny)') . '</option></select></div>'
        . '<div class="col-6 col-md-2"><label class="form-label small mb-0" for="es-o' . $i . '">Kolejność</label><input type="number" min="1" max="20" class="form-control form-control-sm" id="es-o' . $i . '" name="signer[ord][]" value="' . $v('ord', '1') . '"></div>'
        . '<div class="col-md-3 d-flex align-items-end"><button type="button" class="btn btn-outline-danger btn-sm" data-del>Usuń osobę</button></div>'
        . '</div></fieldset>';
};
?>
<div id="esSigners">
  <?php foreach (array_values($rows) as $i => $r) echo $esRow($r, $i); ?>
</div>
<template id="esTpl"><?= $esRow(['ord' => 1], 99) ?></template>
<div class="d-flex flex-wrap gap-2 mb-2">
  <button type="button" class="btn btn-outline-primary btn-sm" id="esAdd"><i class="bi bi-person-plus" aria-hidden="true"></i> Dodaj osobę</button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="esMe"
          data-name="<?= h($me['name']) ?>" data-email="<?= h($me['email']) ?>" data-phone="<?= h($me['phone']) ?>" data-id="<?= (int)$me['id'] ?>">
    <i class="bi bi-person-check" aria-hidden="true"></i> Dodaj mnie (podpis za organizację)</button>
</div>
<p class="form-text mt-0">Ten sam numer kolejności = osoby podpisują równolegle. Wyższy numer dostaje link dopiero po podpisach poprzednich (np. 1 — druga strona, 2 — reprezentant FEER). Po wszystkich podpisach system dołącza kartę podpisów i opatruje PDF pieczęcią systemową.</p>
<script>
(function () {
  var box = document.getElementById('esSigners'), tpl = document.getElementById('esTpl');
  var seq = 100;
  function renum() {
    box.querySelectorAll('[data-row]').forEach(function (f, i) { f.querySelector('[data-n]').textContent = i + 1; });
  }
  function add(vals) {
    var html = tpl.innerHTML.replace(/"es-(\w)99"/g, '"es-$1' + seq + '"'); seq++;
    var w = document.createElement('div'); w.innerHTML = html; var f = w.firstElementChild;
    var maxOrd = 1; box.querySelectorAll('input[name="signer[ord][]"]').forEach(function (o) { maxOrd = Math.max(maxOrd, parseInt(o.value || '1', 10)); });
    f.querySelector('input[name="signer[ord][]"]').value = vals && vals.ord ? vals.ord : maxOrd;
    if (vals) {
      f.querySelector('input[name="signer[name][]"]').value = vals.name || '';
      f.querySelector('input[name="signer[email][]"]').value = vals.email || '';
      f.querySelector('input[name="signer[phone][]"]').value = vals.phone || '';
      f.querySelector('input[name="signer[role][]"]').value = vals.role || '';
      f.querySelector('input[name="signer[user_id][]"]').value = vals.user_id || '';
      if (vals.auth) f.querySelector('select[name="signer[auth][]"]').value = vals.auth;
    }
    box.appendChild(f); renum();
    f.querySelector('input[name="signer[name][]"]').focus();
    return f;
  }
  window.esignAddSigner = function (vals) {
    var rows = box.querySelectorAll('[data-row]');
    if (rows.length === 1) {   // pierwszy pusty wiersz wypełniamy zamiast dodawać nowy
      var f = rows[0], n = f.querySelector('input[name="signer[name][]"]');
      if (!n.value && !f.querySelector('input[name="signer[email][]"]').value) { f.remove(); }
    }
    return add(vals);
  };
  document.getElementById('esAdd').addEventListener('click', function () { add(null); });
  document.getElementById('esMe').addEventListener('click', function () {
    var b = this, maxOrd = 1;
    box.querySelectorAll('input[name="signer[ord][]"]').forEach(function (o) { maxOrd = Math.max(maxOrd, parseInt(o.value || '1', 10)); });
    var hasOther = Array.prototype.some.call(box.querySelectorAll('input[name="signer[name][]"]'), function (i) { return i.value.trim() !== ''; });
    window.esignAddSigner({ name: b.dataset.name, email: b.dataset.email, phone: b.dataset.phone, user_id: b.dataset.id,
      role: 'w imieniu organizacji', auth: 'email', ord: hasOther ? maxOrd + 1 : 1 });
  });
  box.addEventListener('click', function (ev) {
    var d = ev.target.closest('[data-del]'); if (!d) return;
    if (box.querySelectorAll('[data-row]').length === 1) { d.closest('[data-row]').querySelectorAll('input').forEach(function (i) { if (i.type !== 'number') i.value = ''; }); return; }
    d.closest('[data-row]').remove(); renum();
    var first = box.querySelector('input[name="signer[name][]"]'); if (first) first.focus();
  });
})();
</script>
