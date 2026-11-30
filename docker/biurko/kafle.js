// Biurko FEER — przycisk „Mniejsze kafle”: kafle aplikacji niskie i gęsto, żeby zmieściły się na jednym ekranie.
// Wybór pamięta przeglądarka (localStorage; bez niej działa tylko do przeładowania strony).
(function () {
  var b = document.getElementById('tiles-compact');
  if (!b) return;
  var KEY = 'biurko-kafle-male', on = false;
  try { on = localStorage.getItem(KEY) === '1'; } catch (e) {}
  function apply() {
    document.documentElement.classList.toggle('tiles-compact', on);
    b.setAttribute('aria-pressed', on ? 'true' : 'false');
  }
  b.hidden = false;
  apply();
  b.addEventListener('click', function () {
    on = !on;
    try { localStorage.setItem(KEY, on ? '1' : '0'); } catch (e) {}
    apply();
  });
})();
