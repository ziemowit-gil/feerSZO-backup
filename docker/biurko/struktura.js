// Biurko FEER — przeglądarka struktury: wybór jednostki w schemacie, wizytówka osoby w oknie, wyszukiwarka.
// Tylko widok; niczego nie zapisuje. Bez JS strona działa na kotwicach i linkach do profilu w SZO.
(function () {
  var dataEl = document.getElementById('org-data');
  if (!dataEl) return;
  var data = JSON.parse(dataEl.textContent || '{}');
  var people = data.people || {};
  var cards = Array.prototype.slice.call(document.querySelectorAll('.unit-card'));
  var nodes = Array.prototype.slice.call(document.querySelectorAll('.oc-node'));
  document.documentElement.classList.add('org-js');

  // ── Jednostki: pokazujemy jedną kartę naraz ──
  function show(id, focus) {
    var card = document.getElementById('j' + id);
    if (!card) return;
    cards.forEach(function (c) { c.hidden = c !== card; });
    nodes.forEach(function (n) {
      if (n.getAttribute('data-unit') === String(id)) n.setAttribute('aria-current', 'true');
      else n.removeAttribute('aria-current');
    });
    if (history.replaceState) history.replaceState(null, '', '#j' + id);
    if (focus) {
      var h = card.querySelector('h3');
      if (h) h.focus();
      card.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    }
  }
  var start = (location.hash.match(/^#j(\d+)$/) || [])[1] || (nodes[0] && nodes[0].getAttribute('data-unit')) || (cards[0] && cards[0].id.slice(1));
  if (start !== undefined && start !== null) show(start, false);

  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-unit]');
    if (a && !e.ctrlKey && !e.metaKey && !e.shiftKey) { e.preventDefault(); show(a.getAttribute('data-unit'), true); return; }
    var p = e.target.closest('[data-person]');
    if (p && !e.ctrlKey && !e.metaKey && !e.shiftKey) { e.preventDefault(); openCard(p.getAttribute('data-person'), p); }
  });

  // ── Wizytówka ──
  var dlg = document.getElementById('card'), body = document.getElementById('card-body'), opener = null;
  function el(tag, cls, text) { var x = document.createElement(tag); if (cls) x.className = cls; if (text != null) x.textContent = text; return x; }
  function initials(n) { return (n || '?').trim().split(/\s+/).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('') || '?'; }

  function openCard(id, from) {
    var p = people[id];
    if (!p || !dlg || typeof dlg.showModal !== 'function') { if (p) location.href = p.profile_url; return; }
    opener = from;
    body.textContent = '';
    var top = el('div', 'vc-top');
    if (p.avatar) { var img = el('img', 'vc-av'); img.src = 'foto.php?id=' + encodeURIComponent(id); img.alt = 'Zdjęcie: ' + p.name; top.appendChild(img); }
    else { var s = el('span', 'vc-av av-i', initials(p.name)); s.setAttribute('aria-hidden', 'true'); top.appendChild(s); }
    var t = el('div');
    var h = el('h2', null, p.name); h.id = 'card-name'; t.appendChild(h);
    if (p.position) t.appendChild(el('p', 'vc-pos', p.position));
    if (p.unit) t.appendChild(el('p', 'muted', p.unit));
    top.appendChild(t);
    body.appendChild(top);

    var dl = el('dl', 'vc-dl');
    function row(label, node) { dl.appendChild(el('dt', null, label)); var dd = el('dd'); dd.appendChild(node); dl.appendChild(dd); }
    if (p.email) { var m = el('a', null, p.email); m.href = 'mailto:' + p.email; row('E-mail', m); }
    if (p.phone) { var ph = el('a', null, p.phone); ph.href = 'tel:' + p.phone.replace(/[^\d+]/g, ''); row('Telefon', ph); }
    if (dl.children.length) body.appendChild(dl);
    if (p.bio) { body.appendChild(el('h3', null, 'O mnie')); body.appendChild(el('p', 'vc-bio', p.bio)); }
    if (p.skills && p.skills.length) {
      body.appendChild(el('h3', null, 'Umiejętności'));
      var ul = el('ul', 'vc-skills');
      p.skills.forEach(function (k) { ul.appendChild(el('li', null, k)); });
      body.appendChild(ul);
    }
    if (!p.bio && !(p.skills && p.skills.length) && !p.avatar) {
      body.appendChild(el('p', 'vc-empty', 'Ta osoba nie uzupełniła jeszcze profilu w katalogu współpracowników.'));
    }
    var more = el('a', 'vc-more', 'Pełny profil w katalogu SZO'); more.href = p.profile_url;
    body.appendChild(more);
    dlg.showModal();
    document.getElementById('card-close').focus();
  }
  if (dlg) {
    document.getElementById('card-close').addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
    dlg.addEventListener('close', function () { if (opener && opener.focus) opener.focus(); });
  }

  // ── Wyszukiwarka ──
  var box = document.querySelector('.org-search'), q = document.getElementById('org-q'),
      out = document.getElementById('org-count'), res = document.getElementById('org-results');
  if (!box || !q) return;
  box.hidden = false;
  var unitName = {};
  (data.units || []).forEach(function (u) { unitName[u.id] = u.name; });
  function norm(s) { return (s || '').toLocaleLowerCase('pl'); }
  function run() {
    var v = norm(q.value.trim());
    res.textContent = '';
    if (v.length < 2) { out.textContent = v ? 'Wpisz co najmniej 2 znaki.' : ''; return; }
    var hits = [];
    Object.keys(people).forEach(function (id) {
      var p = people[id];
      if (norm([p.name, p.position, p.unit, p.email].join(' ')).indexOf(v) !== -1) hits.push({ t: p.name, s: [p.position, p.unit].filter(Boolean).join(' · '), person: id });
    });
    (data.units || []).forEach(function (u) {
      if (norm(u.name + ' ' + u.code).indexOf(v) !== -1) hits.push({ t: u.name, s: u.ext ? 'podmiot zewnętrzny' : 'jednostka', unit: u.id });
    });
    (data.teams || []).forEach(function (t) {
      if (norm(t.name).indexOf(v) !== -1) hits.push({ t: t.name, s: 'zespół' + (unitName[t.unit] ? ' · ' + unitName[t.unit] : ''), unit: t.unit });
    });
    hits.slice(0, 20).forEach(function (hit) {
      var li = el('li'), b = el('button', 'res');
      b.type = 'button';
      b.appendChild(el('span', 'p-name', hit.t));
      if (hit.s) b.appendChild(el('span', 'p-sub', hit.s));
      if (hit.person) { b.setAttribute('data-person', hit.person); b.setAttribute('aria-haspopup', 'dialog'); }
      else b.setAttribute('data-unit', hit.unit);
      li.appendChild(b); res.appendChild(li);
    });
    out.textContent = hits.length === 0 ? 'Nic nie znaleziono.' : 'Wyniki: ' + hits.length + (hits.length > 20 ? ', pokazuję 20 pierwszych.' : '.');
  }
  q.addEventListener('input', run);
})();
