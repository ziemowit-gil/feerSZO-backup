(function () {
  var KEY = 'feer-a11y', root = document.documentElement;
  var st = { size: '100', hc: false, noimg: false, links: false, spacing: false };
  try { var saved = JSON.parse(localStorage.getItem(KEY) || 'null'); if (saved) for (var k in st) if (k in saved) st[k] = saved[k]; } catch (e) {}
  var btn = document.getElementById('a11y-toggle'), box = document.getElementById('a11y'), status = document.getElementById('a11y-status');
  function apply() {
    root.style.fontSize = st.size === '100' ? '' : st.size + '%';
    ['hc', 'noimg', 'links', 'spacing'].forEach(function (k) { root.classList.toggle('a11y-' + k, !!st[k]); });
    document.querySelectorAll('input[name="a11y-size"]').forEach(function (r) { r.checked = r.value === st.size; });
    document.querySelectorAll('input[data-a11y]').forEach(function (c) { c.checked = !!st[c.getAttribute('data-a11y')]; });
    try { localStorage.setItem(KEY, JSON.stringify(st)); } catch (e) {}
  }
  btn.addEventListener('click', function () {
    var open = box.hidden; box.hidden = !open; btn.setAttribute('aria-expanded', String(open));
    if (open) box.querySelector('input').focus();
  });
  box.addEventListener('keydown', function (e) { if (e.key === 'Escape') { box.hidden = true; btn.setAttribute('aria-expanded', 'false'); btn.focus(); } });
  document.querySelectorAll('input[name="a11y-size"]').forEach(function (r) { r.addEventListener('change', function () { st.size = r.value; apply(); status.textContent = 'Wielkość tekstu ' + r.value + '%'; }); });
  document.querySelectorAll('input[data-a11y]').forEach(function (c) { c.addEventListener('change', function () { st[c.getAttribute('data-a11y')] = c.checked; apply(); status.textContent = c.parentNode.textContent.trim() + (c.checked ? ' włączone' : ' wyłączone'); }); });
  document.getElementById('a11y-reset').addEventListener('click', function () { st = { size: '100', hc: false, noimg: false, links: false, spacing: false }; apply(); status.textContent = 'Przywrócono ustawienia domyślne'; });
  apply();
})();
