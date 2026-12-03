/**
 * assets/js/crm-card-layout.js — układ karty kontaktu dla całej organizacji + edytor (2026-12-03).
 *
 * Nakłada układ z window.CV_LAYOUT_CFG.layout (includes/crm_card_layout.php): kolejność i ukrycie zakładek,
 * zakładka domyślna, kolejność paneli w zakładce, jedna/dwie kolumny, panele ukryte dla wszystkich.
 * Działa PO assets/js/crm-panels.js (klucze paneli, zwijanie i ukrywanie per użytkownik).
 * Edytor (przycisk #cvLayoutBtn) to panel boczny z podglądem na żywo; zapis: crm/api/card_layout.php.
 */
(function () {
  'use strict';
  var cfg = window.CV_LAYOUT_CFG; if (!cfg) return;
  var tabsUl = document.getElementById('cvTabs'); if (!tabsUl) return;
  var EMPTY = { tabs: [], hidden_tabs: [], def: '', modes: {}, panels: {}, hidden_panels: [] };
  function clone(o) { return JSON.parse(JSON.stringify(o)); }
  var saved = cfg.layout ? Object.assign(clone(EMPTY), cfg.layout) : clone(EMPTY);
  var lay = clone(saved);

  // ── Inwentarz karty ──────────────────────────────────────────────────
  function tabKey(li) { var b = li.querySelector('[data-bs-target]'); return b ? b.getAttribute('data-bs-target').replace('#cv-tab-', '') : ''; }
  function tabLabel(li) { var b = li.querySelector('button'); var t = ''; b.childNodes.forEach(function (n) { if (n.nodeType === 3) t += n.textContent; }); return t.trim(); }
  var TABS = [].slice.call(tabsUl.children).map(function (li, i) {
    var k = tabKey(li); return { k: k, li: li, label: tabLabel(li), pane: document.getElementById('cv-tab-' + k), i: i };
  }).filter(function (t) { return t.k && t.pane; });
  TABS.forEach(function (t) {
    t.panels = [].slice.call(t.pane.querySelectorAll('.cv-panel[data-panel-key]')).filter(function (p) { return p.closest('.tab-pane') === t.pane; })
      .map(function (p, i) {
        var title = p.querySelector('.cv-shead__title');
        return { k: p.dataset.panelKey, el: p, home: p.parentNode, next: p.nextSibling, name: title ? title.textContent.trim() : p.dataset.panelKey, i: i, right: p.classList.contains('cv-col-right') };
      });
    t.container = t.panels.length ? t.panels[0].home : null;
    t.is2col = t.pane.classList.contains('cv-2col');
    t.isGrid = t.container && t.container.classList.contains('cv-datagrid');
  });
  function byKey(list, k) { for (var i = 0; i < list.length; i++) if (list[i].k === k) return list[i]; return null; }
  function sorted(list, order) {
    return list.slice().sort(function (a, b) {
      var ia = order.indexOf(a.k), ib = order.indexOf(b.k);
      if (ia < 0) ia = 1000 + a.i; if (ib < 0) ib = 1000 + b.i; return ia - ib;
    });
  }
  function panelCol(t, p) { var e = (lay.panels[t.k] || []).filter(function (x) { return x.k === p.k; })[0]; return e ? e.c : (p.right ? 'r' : 'l'); }

  // ── Nakładanie układu ───────────────────────────────────────────────
  function apply(editing) {
    var order = lay.tabs || [];
    sorted(TABS, order).forEach(function (t) { tabsUl.appendChild(t.li); });
    TABS.forEach(function (t) {
      var hid = (lay.hidden_tabs || []).indexOf(t.k) >= 0;
      t.li.hidden = hid && !editing; t.li.classList.toggle('cv-lay-off', hid && editing);
      if (hid && !editing && t.pane.classList.contains('active')) {
        var first = TABS.filter(function (x) { return !x.li.hidden; })[0];
        if (first && window.bootstrap) bootstrap.Tab.getOrCreateInstance(first.li.querySelector('button')).show();
      }
      if (!t.container) return;
      var mode = (lay.modes || {})[t.k] || 'auto';
      // cofnij poprzednie kolumny
      t.container.querySelectorAll(':scope > .cv-lay-col').forEach(function (w) { while (w.firstChild) t.container.insertBefore(w.firstChild, w); w.remove(); });
      t.container.classList.remove('cv-lay-1', 'cv-lay-2');
      t.pane.classList.toggle('cv-2col', t.is2col && mode === 'auto');
      t.container.classList.toggle('cv-datagrid', !!t.isGrid && mode === 'auto');
      var list = sorted(t.panels, (lay.panels[t.k] || []).map(function (x) { return x.k; }));
      if (mode === '2') {
        var L = document.createElement('div'), R = document.createElement('div');
        L.className = 'cv-lay-col'; R.className = 'cv-lay-col';
        t.container.appendChild(L); t.container.appendChild(R); t.container.classList.add('cv-lay-2');
        list.forEach(function (p) { p.el.classList.remove('cv-col-right'); (panelCol(t, p) === 'r' ? R : L).appendChild(p.el); });
      } else {
        if (mode === '1') t.container.classList.add('cv-lay-1');
        list.forEach(function (p) { p.el.classList.toggle('cv-col-right', mode === 'auto' && p.right); t.container.appendChild(p.el); });
      }
      t.panels.forEach(function (p) {
        var off = (lay.hidden_panels || []).indexOf(p.k) >= 0;
        if (off) { p.el.hidden = !editing; p.el.dataset.layOff = '1'; }
        else if (p.el.dataset.layOff) { p.el.hidden = false; delete p.el.dataset.layOff; }
        p.el.classList.toggle('cv-lay-off', off && editing);
      });
    });
  }
  apply(false);
  // Zakładka domyślna — gdy adres nie wskazuje zakładki i kartoteka nie jest kursantem (wtedy zostaje „Instytucja szkoleniowa”)
  if (lay.def && !location.hash && !byKey(TABS, 'ti')) {
    var d = byKey(TABS, lay.def);
    if (d && !d.li.hidden && window.bootstrap) bootstrap.Tab.getOrCreateInstance(d.li.querySelector('button')).show();
  }

  // ── Edytor ──────────────────────────────────────────────────────────
  var btn = document.getElementById('cvLayoutBtn');
  if (!btn || !cfg.canEdit) return;
  var box, live;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function say(t) { live.textContent = ''; setTimeout(function () { live.textContent = t; }, 30); }
  function tabOrder() { return sorted(TABS, lay.tabs || []); }
  function panelOrder(t) { return sorted(t.panels, (lay.panels[t.k] || []).map(function (x) { return x.k; })); }
  function setPanels(t, list) {
    var prev = lay.panels[t.k] || [];
    lay.panels[t.k] = list.map(function (p) { return { k: p.k, c: panelCol(t, p) }; })
      .concat(prev.filter(function (x) { return !byKey(t.panels, x.k); }));   // panele spoza tej kartoteki zostają
  }
  function setTabs(list) {
    var rest = (lay.tabs || []).filter(function (k) { return !byKey(TABS, k); });
    lay.tabs = list.map(function (t) { return t.k; }).concat(rest);
  }
  function render(focusSel) {
    var h = '<div class="cvl-head"><h2 class="h6 mb-1" id="cvlH">Układ karty — ' + esc(cfg.variantLabel) + '</h2>'
      + '<p class="small mb-2">Zmiana dotyczy <strong>wszystkich użytkowników</strong> i wszystkich kartotek tego rodzaju. Podgląd widać na karcie od razu. Każdy może dodatkowo zwinąć lub ukryć panel u siebie.</p></div>'
      + '<fieldset class="mb-2"><legend class="small fw-semibold mb-1">Zakładka otwierana na start</legend>'
      + '<select class="form-select form-select-sm" id="cvlDef"><option value="">Jak dotąd (Aktywność)</option>'
      + tabOrder().map(function (t) { return '<option value="' + t.k + '"' + (lay.def === t.k ? ' selected' : '') + '>' + esc(t.label) + '</option>'; }).join('')
      + '</select><div class="form-text">U kursanta karta zawsze otwiera się na „Instytucja szkoleniowa”.</div></fieldset>'
      + '<ol class="cvl-tabs list-unstyled mb-0">';
    tabOrder().forEach(function (t, ti, all) {
      var off = (lay.hidden_tabs || []).indexOf(t.k) >= 0, mode = (lay.modes || {})[t.k] || 'auto';
      h += '<li class="cvl-tab" data-t="' + t.k + '" draggable="true"><div class="cvl-row">'
        + '<span class="cvl-grip" aria-hidden="true"><i class="bi bi-grip-vertical"></i></span>'
        + '<button type="button" class="btn btn-link btn-sm p-0 me-auto text-start fw-semibold cvl-name" data-go="' + t.k + '">' + esc(t.label) + '</button>'
        + '<button type="button" class="btn btn-sm btn-light border" data-tup="' + t.k + '" aria-label="Zakładka ' + esc(t.label) + ' wyżej"' + (ti ? '' : ' disabled') + '><i class="bi bi-arrow-up" aria-hidden="true"></i></button>'
        + '<button type="button" class="btn btn-sm btn-light border" data-tdn="' + t.k + '" aria-label="Zakładka ' + esc(t.label) + ' niżej"' + (ti < all.length - 1 ? '' : ' disabled') + '><i class="bi bi-arrow-down" aria-hidden="true"></i></button>'
        + '<div class="form-check form-switch m-0 ms-1"><input class="form-check-input" type="checkbox" id="cvlT_' + t.k + '" data-tvis="' + t.k + '"' + (off ? '' : ' checked') + (t.k === 'activity' ? ' disabled' : '') + '>'
        + '<label class="form-check-label small" for="cvlT_' + t.k + '">widoczna</label></div></div>';
      if (t.panels.length) {
        h += '<div class="cvl-mode"><label class="small me-1" for="cvlM_' + t.k + '">Panele:</label><select class="form-select form-select-sm w-auto d-inline-block" id="cvlM_' + t.k + '" data-mode="' + t.k + '">'
          + [['auto', 'układ standardowy'], ['1', 'jedna kolumna'], ['2', 'dwie kolumny']].map(function (o) { return '<option value="' + o[0] + '"' + (mode === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('')
          + '</select></div><ol class="cvl-panels list-unstyled" data-t="' + t.k + '" aria-label="Panele zakładki ' + esc(t.label) + '">';
        panelOrder(t).forEach(function (p, pi, pl) {
          var poff = (lay.hidden_panels || []).indexOf(p.k) >= 0;
          h += '<li class="cvl-panel" data-p="' + esc(p.k) + '" draggable="true"><span class="cvl-grip" aria-hidden="true"><i class="bi bi-grip-vertical"></i></span>'
            + '<span class="me-auto small">' + esc(p.name) + '</span>'
            + (mode === '2' ? '<label class="visually-hidden" for="cvlC_' + esc(p.k) + '">Kolumna panelu ' + esc(p.name) + '</label><select class="form-select form-select-sm w-auto cvl-col" id="cvlC_' + esc(p.k) + '" data-pcol="' + esc(p.k) + '"><option value="l">lewa</option><option value="r"' + (panelCol(t, p) === 'r' ? ' selected' : '') + '>prawa</option></select>' : '')
            + '<button type="button" class="btn btn-sm btn-light border" data-pup="' + esc(p.k) + '" aria-label="Panel ' + esc(p.name) + ' wyżej"' + (pi ? '' : ' disabled') + '><i class="bi bi-arrow-up" aria-hidden="true"></i></button>'
            + '<button type="button" class="btn btn-sm btn-light border" data-pdn="' + esc(p.k) + '" aria-label="Panel ' + esc(p.name) + ' niżej"' + (pi < pl.length - 1 ? '' : ' disabled') + '><i class="bi bi-arrow-down" aria-hidden="true"></i></button>'
            + '<input class="form-check-input ms-1" type="checkbox" data-pvis="' + esc(p.k) + '"' + (poff ? '' : ' checked') + ' aria-label="Panel ' + esc(p.name) + ' widoczny" title="widoczny"></li>';
        });
        h += '</ol>';
      }
      h += '</li>';
    });
    h += '</ol>';
    box.querySelector('.cvl-body').innerHTML = h;
    if (focusSel) { var f = box.querySelector(focusSel); if (f && !f.disabled) f.focus(); else { f = box.querySelector('#cvlH'); f && f.focus(); } }
  }
  function tabOf(pk) { return byKey(TABS, pk.split(':')[0]) || TABS.filter(function (t) { return byKey(t.panels, pk); })[0]; }
  function move(arr, i, j) { var x = arr.splice(i, 1)[0]; arr.splice(j, 0, x); return arr; }
  function changed(focusSel, msg) { apply(true); render(focusSel); if (msg) say(msg); }

  function open() {
    if (!box) {
      box = document.createElement('div');
      box.className = 'cvl-box'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-labelledby', 'cvlH'); box.setAttribute('aria-modal', 'false');
      box.innerHTML = '<div class="cvl-body"></div><p class="visually-hidden" aria-live="polite"></p>'
        + '<div class="cvl-foot"><button type="button" class="btn btn-crm-primary btn-sm" data-save>Zapisz dla wszystkich</button>'
        + '<button type="button" class="btn btn-crm-outline btn-sm" data-cancel>Anuluj</button>'
        + '<button type="button" class="btn btn-link btn-sm ms-auto" data-reset>Przywróć standardowy</button></div>';
      document.body.appendChild(box);
      live = box.querySelector('[aria-live]');
      box.addEventListener('click', onClick); box.addEventListener('change', onChange);
      box.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(true); });
      dnd();
    }
    document.body.classList.add('cvl-editing');
    box.hidden = false; btn.setAttribute('aria-expanded', 'true');
    apply(true); render('#cvlH');
  }
  function close(revert) {
    if (revert) { lay = clone(saved); }
    apply(false); box.hidden = true; document.body.classList.remove('cvl-editing');
    btn.setAttribute('aria-expanded', 'false'); btn.focus();
  }
  function post(data) {
    var fd = new FormData(); fd.append('_csrf', cfg.csrf); fd.append('variant', cfg.variant);
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(cfg.url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function onClick(e) {
    var b = e.target.closest('button'); if (!b) return;
    var d = b.dataset;
    if ('save' in d) {
      b.disabled = true;
      post({ layout: JSON.stringify(lay) }).then(function (r) {
        b.disabled = false;
        if (!r.ok) { say(r.error || 'Nie zapisano.'); alert(r.error || 'Nie zapisano układu.'); return; }
        saved = clone(lay); say('Zapisano układ karty dla wszystkich.'); close(false);
      }).catch(function () { b.disabled = false; alert('Nie udało się zapisać układu.'); });
    } else if ('cancel' in d) close(true);
    else if ('reset' in d) {
      if (!confirm('Przywrócić standardowy układ karty dla wszystkich użytkowników?')) return;
      post({ reset: '1' }).then(function () { location.reload(); });
    } else if (d.go) { var t = byKey(TABS, d.go); if (t && window.bootstrap) bootstrap.Tab.getOrCreateInstance(t.li.querySelector('button')).show(); }
    else if (d.tup || d.tdn) {
      var list = tabOrder(), k = d.tup || d.tdn, i = list.indexOf(byKey(TABS, k)), j = d.tup ? i - 1 : i + 1;
      if (j < 0 || j >= list.length) return; setTabs(move(list, i, j));
      changed('[data-' + (d.tup ? 'tup' : 'tdn') + '="' + k + '"]', 'Zakładka przeniesiona na pozycję ' + (j + 1) + '.');
    } else if (d.pup || d.pdn) {
      var pk = d.pup || d.pdn, t = tabOf(pk), pl = panelOrder(t), pi = pl.indexOf(byKey(t.panels, pk)), pj = d.pup ? pi - 1 : pi + 1;
      if (pj < 0 || pj >= pl.length) return; setPanels(t, move(pl, pi, pj));
      changed('[data-' + (d.pup ? 'pup' : 'pdn') + '="' + pk + '"]', 'Panel przeniesiony na pozycję ' + (pj + 1) + '.');
    }
  }
  function onChange(e) {
    var el = e.target, d = el.dataset;
    if (el.id === 'cvlDef') { lay.def = el.value; say('Zakładka startowa ustawiona.'); return; }
    if (d.tvis) {
      lay.hidden_tabs = (lay.hidden_tabs || []).filter(function (k) { return k !== d.tvis; });
      if (!el.checked) { lay.hidden_tabs.push(d.tvis); if (lay.def === d.tvis) lay.def = ''; }
      changed('#cvlT_' + d.tvis, el.checked ? 'Zakładka widoczna.' : 'Zakładka ukryta dla wszystkich.');
    } else if (d.mode) {
      lay.modes = lay.modes || {}; lay.modes[d.mode] = el.value;
      var t = byKey(TABS, d.mode); setPanels(t, panelOrder(t));
      changed('#cvlM_' + d.mode, 'Układ paneli zmieniony.');
    } else if (d.pcol) {
      var tt = tabOf(d.pcol); setPanels(tt, panelOrder(tt));
      (lay.panels[tt.k] || []).forEach(function (x) { if (x.k === d.pcol) x.c = el.value; });
      changed('[data-pcol="' + d.pcol + '"]', 'Panel w kolumnie ' + (el.value === 'r' ? 'prawej.' : 'lewej.'));
    } else if (d.pvis) {
      lay.hidden_panels = (lay.hidden_panels || []).filter(function (k) { return k !== d.pvis; });
      if (!el.checked) lay.hidden_panels.push(d.pvis);
      changed('[data-pvis="' + d.pvis + '"]', el.checked ? 'Panel widoczny.' : 'Panel ukryty dla wszystkich.');
    }
  }
  // Przeciąganie na liście edytora (zakładki między sobą, panele w obrębie zakładki)
  function dnd() {
    var drag = null;
    box.addEventListener('dragstart', function (e) {
      drag = e.target.closest('.cvl-panel') || e.target.closest('.cvl-tab'); if (!drag) return;
      e.stopPropagation(); drag.classList.add('is-drag'); e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setData('text/plain', ''); } catch (x) {}
    });
    box.addEventListener('dragover', function (e) {
      if (!drag) return;
      var over = e.target.closest(drag.classList.contains('cvl-panel') ? '.cvl-panel' : '.cvl-tab');
      if (!over || over === drag || over.parentNode !== drag.parentNode) return;
      e.preventDefault();
      var r = over.getBoundingClientRect(), after = e.clientY > r.top + r.height / 2;
      over.parentNode.insertBefore(drag, after ? over.nextSibling : over);
    });
    box.addEventListener('dragend', function () {
      if (!drag) return; drag.classList.remove('is-drag');
      if (drag.classList.contains('cvl-panel')) {
        var t = byKey(TABS, drag.parentNode.dataset.t);
        setPanels(t, [].map.call(drag.parentNode.children, function (li) { return byKey(t.panels, li.dataset.p); }).filter(Boolean));
      } else {
        setTabs([].map.call(drag.parentNode.children, function (li) { return byKey(TABS, li.dataset.t); }).filter(Boolean));
      }
      drag = null; changed(null, 'Przeniesiono.');
    });
  }
  btn.addEventListener('click', function () { if (box && !box.hidden) close(true); else open(); });
  if (/[?&]layout_edit=1/.test(location.search)) open();
})();
