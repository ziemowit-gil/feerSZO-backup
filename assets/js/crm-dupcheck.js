/**
 * crm-dupcheck.js — ostrzeżenie „taki kontakt już jest w CRM” podczas wpisywania.
 *
 * Działa na formularzach z atrybutem data-dupcheck="<adres API>". Po zmianie pól
 * imie/nazwisko/imie_nazwisko/email/telefon/nip/krs/pesel pyta crm/api/dup_check.php
 * i pokazuje listę podobnych kartotek nad formularzem. Zapisu nie blokuje.
 */
(function () {
  'use strict';
  var FIELDS = ['imie', 'nazwisko', 'imie_nazwisko', 'email', 'telefon', 'nip', 'krs', 'pesel'];

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function init(form) {
    var api = form.getAttribute('data-dupcheck');
    if (!api) return;

    var box = document.createElement('div');
    box.className = 'crm-dupcheck mb-3';
    box.setAttribute('role', 'status');
    box.setAttribute('aria-live', 'polite');
    form.insertBefore(box, form.firstElementChild ? form.firstElementChild.nextSibling : null);

    var timer = null, last = '';
    var excludeInput = form.querySelector('input[name="id"]');
    var exclude = excludeInput ? excludeInput.value : (new URLSearchParams(location.search).get('id') || '');

    function collect() {
      var fd = new FormData();
      var any = false;
      FIELDS.forEach(function (n) {
        var el = form.querySelector('[name="' + n + '"]');
        if (el && el.value.trim() !== '') { fd.append(n, el.value.trim()); any = true; }
      });
      var csrf = form.querySelector('input[name="_csrf"]');
      if (csrf) fd.append('_csrf', csrf.value);
      if (exclude) fd.append('exclude', exclude);
      return any ? fd : null;
    }

    function render(items) {
      if (!items.length) { box.innerHTML = ''; return; }
      var html = '<div class="alert alert-warning py-2 px-3 mb-0" style="font-size:.9rem">' +
        '<div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>' +
        (items.length === 1 ? 'Taki kontakt może już być w CRM' : 'Podobne kontakty są już w CRM (' + items.length + ')') +
        '</div><ul class="mb-1 ps-3">';
      items.forEach(function (it) {
        var why = ' <span class="text-body-secondary">(' + esc(it.reason_labels.join(', ')) + ')</span>';
        if (it.restricted) {
          html += '<li>Kartoteka poza Twoimi grupami' + why + '</li>';
          return;
        }
        var extra = [it.organizacja, it.email, it.telefon].filter(Boolean).map(esc).join(' · ');
        html += '<li><a href="' + esc(it.url) + '" target="_blank" rel="noopener">' + esc(it.name) +
          '<span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>' +
          (extra ? ' — ' + extra : '') + why + '</li>';
      });
      html += '</ul><div class="text-body-secondary" style="font-size:.82rem">Sprawdź, zanim zapiszesz. ' +
        'Jeśli to inna osoba lub podmiot, możesz zapisać mimo to.</div></div>';
      box.innerHTML = html;
    }

    function check() {
      var fd = collect();
      if (!fd) { render([]); return; }
      var key = JSON.stringify(Array.from(fd.entries()).filter(function (e) { return e[0] !== '_csrf'; }));
      if (key === last) return;
      last = key;
      fetch(api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : { ok: false }; })
        .then(function (d) { if (d && d.ok) render(d.items || []); })
        .catch(function () { /* brak ostrzeżenia nie blokuje pracy */ });
    }

    function schedule() { clearTimeout(timer); timer = setTimeout(check, 500); }
    form.addEventListener('input', function (e) { if (FIELDS.indexOf(e.target.name) !== -1) schedule(); });
    form.addEventListener('change', function (e) { if (FIELDS.indexOf(e.target.name) !== -1) schedule(); });
    // Pola wypełniane skryptem (import z KRS/CEIDG, edycja) — sprawdź od razu
    setTimeout(check, 300);
  }

  function boot() { document.querySelectorAll('form[data-dupcheck]').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
