/**
 * assets/js/crm-panels.js — zwijanie i ukrywanie paneli karty kontaktu (.cv-panel z nagłówkiem .cv-shead).
 *
 * Każdy panel dostaje w nagłówku dwa przyciski: „Zwiń/Rozwiń” i „Ukryj”. Ukryte panele danej
 * zakładki można przywrócić z paska „Ukryte panele” na górze zakładki. Stan idzie za kontem
 * (user_prefs, klucz cv_panels) — zapis przez crm/api/cv_panels.php; start z window.CV_PANELS.
 */
(function () {
  'use strict';
  var cfg = window.CV_PANELS_CFG || {};
  var state = cfg.state && typeof cfg.state === 'object' ? cfg.state : {};
  state.c = state.c || {}; state.h = state.h || {};
  var saveTimer = null;

  function save() {
    clearTimeout(saveTimer);
    saveTimer = setTimeout(function () {
      var fd = new FormData();
      fd.append('_csrf', cfg.csrf || '');
      fd.append('state', JSON.stringify(state));
      fetch(cfg.url, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () {});
    }, 300);
  }

  function slug(s) {
    return (s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ł/g, 'l')
      .replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60);
  }

  function icon(name) { var i = document.createElement('i'); i.className = 'bi ' + name; i.setAttribute('aria-hidden', 'true'); return i; }

  var panels = [];
  document.querySelectorAll('.cv-panel').forEach(function (p) {
    var head = p.querySelector('.cv-shead'); var title = head && head.querySelector('.cv-shead__title');
    if (!head || !title) return;
    var pane = p.closest('.tab-pane');
    var key = p.dataset.panelKey || ((pane ? pane.id.replace(/^cv-tab-/, '') : 'top') + ':' + slug(title.textContent));
    p.dataset.panelKey = key;
    var name = title.textContent.trim();
    var body = p.querySelector('.cv-panel__body') || p;
    var wrap = document.createElement('div');
    wrap.className = 'cv-panel__tools d-flex gap-1 ms-2';

    var bc = document.createElement('button');
    bc.type = 'button'; bc.className = 'btn btn-sm btn-link p-0 px-1 text-body-secondary';
    var bodyId = 'cvp-' + slug(key);
    var bh = document.createElement('button');
    bh.type = 'button'; bh.className = 'btn btn-sm btn-link p-0 px-1 text-body-secondary';
    bh.setAttribute('aria-label', 'Ukryj panel: ' + name); bh.title = 'Ukryj panel';
    bh.appendChild(icon('bi-eye-slash'));
    wrap.appendChild(bc); wrap.appendChild(bh);
    var aside = head.querySelector('.cv-shead__aside');
    if (aside) aside.appendChild(wrap); else { wrap.classList.add('ms-auto'); head.appendChild(wrap); }

    // Treść panelu (wszystko poza nagłówkiem) w jednym kontenerze — do aria-controls
    var content = document.createElement('div'); content.id = bodyId;
    Array.prototype.slice.call(body.children).forEach(function (ch) { if (ch !== head) content.appendChild(ch); });
    body.appendChild(content);
    bc.setAttribute('aria-controls', bodyId);

    function paintCollapse() {
      var c = !!state.c[key];
      content.hidden = c;
      p.classList.toggle('cv-panel--collapsed', c);
      bc.setAttribute('aria-expanded', c ? 'false' : 'true');
      bc.setAttribute('aria-label', (c ? 'Rozwiń' : 'Zwiń') + ' panel: ' + name);
      bc.title = c ? 'Rozwiń' : 'Zwiń';
      bc.textContent = ''; bc.appendChild(icon(c ? 'bi-chevron-down' : 'bi-chevron-up'));
    }
    bc.addEventListener('click', function () { if (state.c[key]) delete state.c[key]; else state.c[key] = 1; paintCollapse(); save(); });
    bh.addEventListener('click', function () {
      state.h[key] = 1; p.hidden = true; save(); paintBars();
      var bar = pane ? pane.querySelector('.cv-hidden-bar button') : document.querySelector('.cv-hidden-bar button');
      if (bar) bar.focus();
    });
    paintCollapse();
    p.hidden = !!state.h[key];
    panels.push({ el: p, key: key, name: name, pane: pane });
  });

  // Pasek „Ukryte panele” na górze każdej zakładki
  function paintBars() {
    document.querySelectorAll('.cv-hidden-bar').forEach(function (b) { b.remove(); });
    var byPane = new Map();
    panels.forEach(function (x) { if (!state.h[x.key]) return; var k = x.pane || document.body; if (!byPane.has(k)) byPane.set(k, []); byPane.get(k).push(x); });
    byPane.forEach(function (list, pane) {
      var bar = document.createElement('div');
      bar.className = 'cv-hidden-bar small d-flex flex-wrap align-items-center gap-2 mb-2 text-body-secondary';
      bar.appendChild(document.createTextNode('Ukryte panele:'));
      list.forEach(function (x) {
        var b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm btn-outline-secondary py-0';
        b.setAttribute('aria-label', 'Pokaż panel: ' + x.name);
        b.appendChild(icon('bi-eye')); b.appendChild(document.createTextNode(' ' + x.name));
        b.addEventListener('click', function () { delete state.h[x.key]; x.el.hidden = false; save(); paintBars(); var t = x.el.querySelector('.cv-panel__tools button'); if (t) t.focus(); });
        bar.appendChild(b);
      });
      if (list.length > 1) {
        var all = document.createElement('button'); all.type = 'button'; all.className = 'btn btn-sm btn-link py-0';
        all.textContent = 'Pokaż wszystkie';
        all.addEventListener('click', function () { list.forEach(function (x) { delete state.h[x.key]; x.el.hidden = false; }); save(); paintBars(); });
        bar.appendChild(all);
      }
      if (pane === document.body) { var first = list[0].el; first.parentNode.insertBefore(bar, first); }
      else pane.insertBefore(bar, pane.firstChild);
    });
  }
  paintBars();
})();
