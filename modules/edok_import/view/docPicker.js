/**
 * modules/edok_import/view/docPicker.js — wyszukiwanie dokumentu EODoK i dane dokumentu przy podpowiedziach
 * (podgląd importu wyciągu, strona wyciągów). Kontener [data-doc-picker] (opcjonalnie data-kierunek):
 *   select                — lista podpowiedzi; opcje mają data-hint (JSON z edok_bank_doc_hint) i title,
 *   [data-doc-fill]       — zamiast select: pole tekstowe wypełniane numerem EODoK (strona wyciągów),
 *   .doc-picker-q         — pole wyszukiwania, .doc-picker-res — wyniki, .doc-picker-card — karta wybranego dokumentu.
 * Elementy z [data-doc-tip] dostają etykietkę Bootstrap z treścią atrybutu title (wiele wierszy).
 * Adres wyszukiwarki: data-url na znaczniku <script>.
 */
(function () {
  var script = document.currentScript;
  var url = script ? script.dataset.url : '';
  if (!document.getElementById('edok-doc-tip-css')) {
    var st = document.createElement('style');
    st.id = 'edok-doc-tip-css';
    st.textContent = '.edok-doc-tip .tooltip-inner{white-space:pre-line;text-align:left;max-width:380px}'
      + '.doc-picker-card{font-size:.8125rem;line-height:1.35}.doc-picker-res{max-height:14rem;overflow:auto}';
    document.head.appendChild(st);
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function tip(el, text) {
    if (text) el.setAttribute('title', text);
    if (!window.bootstrap || !bootstrap.Tooltip) return;
    var t = bootstrap.Tooltip.getInstance(el);
    if (t) t.dispose();
    new bootstrap.Tooltip(el, { customClass: 'edok-doc-tip', placement: 'left', trigger: 'hover focus', container: 'body' });
  }
  function cardHtml(h) {
    return '<div><a href="' + esc(h.url) + '" target="_blank" rel="noopener"><strong>' + esc(h.number) + '</strong><span class="visually-hidden"> (otwiera się w nowej karcie)</span></a> · ' + esc(h.status) + '</div>'
      + '<div>' + esc(h.kontrahent) + (h.nip ? ' <span class="text-muted">NIP ' + esc(h.nip) + '</span>' : '') + '</div>'
      + '<div>' + esc(h.typ || 'Dokument') + (h.nr_faktury ? ' nr ' + esc(h.nr_faktury) : '') + (h.data ? ' z ' + esc(h.data) : '') + ' · <strong>' + esc(h.kwota) + '</strong></div>'
      + (h.opis ? '<div class="text-muted">' + esc(h.opis) + '</div>' : '')
      + (h.ma_wplate ? '<div class="text-warning-emphasis">Ma już powiązaną operację z wyciągu.</div>' : '');
  }
  document.querySelectorAll('[data-doc-tip]').forEach(function (el) { tip(el); });
  document.querySelectorAll('[data-doc-picker]').forEach(function (box) {
    var sel = box.querySelector('select'), fill = box.querySelector('[data-doc-fill]');
    var inp = box.querySelector('.doc-picker-q'), res = box.querySelector('.doc-picker-res'), card = box.querySelector('.doc-picker-card');
    var kier = box.dataset.kierunek || '';
    function show(h) {
      if (!card) return;
      if (!h) { card.hidden = true; card.innerHTML = ''; if (sel) sel.removeAttribute('title'); return; }
      card.hidden = false; card.innerHTML = cardHtml(h);
      if (sel) tip(sel, h.title);
    }
    function current() {
      var o = sel && sel.selectedOptions[0];
      try { return o && o.dataset.hint ? JSON.parse(o.dataset.hint) : null; } catch (e) { return null; }
    }
    if (sel) { sel.addEventListener('change', function () { show(current()); }); show(current()); }
    function pick(h) {
      if (sel) {
        var o = sel.querySelector('option[value="' + h.id + '"]');
        if (!o) {
          o = new Option(h.number + ' · ' + String(h.kontrahent || '').slice(0, 24) + ' · ' + h.kwota + ' (wyszukany)', h.id);
          o.dataset.hint = JSON.stringify(h); o.title = h.title;
          sel.appendChild(o);
        }
        sel.value = String(h.id);
        sel.dispatchEvent(new Event('change'));
      }
      if (fill) { fill.value = h.number; show(h); }
      if (res) res.innerHTML = '';
      if (inp) inp.value = '';
    }
    if (!inp || !res || !url) return;
    var timer, seq = 0;
    inp.addEventListener('input', function () {
      clearTimeout(timer);
      var q = inp.value.trim();
      if (q.length < 2) { res.innerHTML = ''; return; }
      timer = setTimeout(function () {
        var my = ++seq;
        fetch(url + '&q=' + encodeURIComponent(q) + '&kierunek=' + encodeURIComponent(kier), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (j) {
            if (my !== seq) return;
            res.innerHTML = '';
            if (!j.items || !j.items.length) { res.innerHTML = '<div class="small text-muted px-1 py-1">Brak dokumentów dla „' + esc(q) + '”.</div>'; return; }
            j.items.forEach(function (h) {
              var b = document.createElement('button');
              b.type = 'button';
              b.className = 'list-group-item list-group-item-action py-1 small text-start';
              b.textContent = h.number + ' · ' + h.kontrahent + ' · ' + h.kwota + (h.ma_wplate ? ' · ma już wpłatę' : '');
              b.addEventListener('click', function () { pick(h); });
              res.appendChild(b);
              tip(b, h.title);
            });
          })
          .catch(function () { res.innerHTML = '<div class="small text-danger px-1 py-1">Nie udało się wyszukać. Spróbuj ponownie.</div>'; });
      }, 250);
    });
    inp.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault();
      var f = res.querySelector('button');
      if (f) f.click();
    });
  });
})();
