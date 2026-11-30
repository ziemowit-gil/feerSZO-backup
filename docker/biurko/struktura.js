// Biurko FEER — wyszukiwarka w przeglądarce struktury (tylko filtruje widok, niczego nie zmienia).
(function () {
  var box = document.querySelector('.org-search'), q = document.getElementById('org-q'), out = document.getElementById('org-count');
  if (!box || !q) return;
  box.hidden = false;
  var items = Array.prototype.slice.call(document.querySelectorAll('.org li.unit, .org li.team'));
  var opened = new Map();
  items.forEach(function (li) { var d = li.querySelector(':scope > details'); if (d) opened.set(d, d.open); });
  function own(li) {
    var s = li.querySelector(':scope > details > summary');
    var p = li.querySelector(':scope > details > .u-body > .people, :scope > details > .people');
    return ((s ? s.textContent : '') + ' ' + (p ? p.textContent : '')).toLocaleLowerCase('pl');
  }
  function run() {
    var v = q.value.trim().toLocaleLowerCase('pl'), units = 0, teams = 0;
    items.forEach(function (li) {
      var d = li.querySelector(':scope > details');
      if (!v) { li.hidden = false; if (d) d.open = opened.get(d); return; }
      var hit = li.textContent.toLocaleLowerCase('pl').indexOf(v) !== -1;
      li.hidden = !hit;
      if (d) d.open = hit;
      if (hit && own(li).indexOf(v) !== -1) { if (li.classList.contains('unit')) units++; else teams++; }
    });
    out.textContent = v ? (units + teams === 0 ? 'Nic nie znaleziono.' : 'Znaleziono: jednostki ' + units + ', zespoły ' + teams + '.') : '';
  }
  q.addEventListener('input', run);
})();
