<?php
/**
 * crm/includes/dash_layout_render.php — pulpit CRM złożony z bloków $DASH_BLK według układu użytkownika.
 *
 * Obszary: top i bottom (wiersz; moduł na całą szerokość albo na połowę), left (szeroka kolumna)
 * i right (wąska kolumna). Pusta kolumna znika, a druga zajmuje całą szerokość.
 * Tryb „Układaj pulpit”: przeciąganie za uchwyt albo przyciski (klawiatura), zmiana obszaru,
 * szerokości, ukrywanie. Zapis: POST _op=dash_layout (layout JSON + hidden[]).
 * Ukryte moduły są w HTML jako [hidden], żeby w trybie układania dało się je od razu przywrócić.
 */
$_dash_layout = crm_dash_layout();
$_dash_by_r = array_fill_keys(array_keys(CRM_DASH_REGIONS), []);
foreach ($_dash_layout as $_it) {
    if (trim((string)($DASH_BLK[$_it['k']] ?? '')) === '') continue;   // moduł bez treści (brak uprawnień, brak danych)
    $_dash_by_r[$_it['r']][] = $_it;
}
$_dash_blk = function (array $it) use ($DASH_BLK): string {
    $k = $it['k']; $hidden = !crm_dash_on($k);
    $col = in_array($it['r'], ['top', 'bottom'], true) && $it['w'] === 'half' ? 'col-12 col-lg-6' : 'col-12';
    $opts = '';
    foreach (CRM_DASH_REGIONS as $rk => $rl) $opts .= '<option value="' . $rk . '"' . ($rk === $it['r'] ? ' selected' : '') . '>' . h($rl) . '</option>';
    $name = h(CRM_DASH_MODULES[$k]);
    return '<div class="dash-blk ' . $col . '" data-k="' . h($k) . '" data-w="' . h($it['w']) . '"' . ($hidden ? ' data-hidden="1" hidden' : '') . '>'
        . '<div class="dash-bar" role="group" aria-label="Moduł: ' . $name . '">'
        . '<span class="dash-grip" aria-hidden="true" title="Przeciągnij"><i class="bi bi-grip-vertical"></i></span>'
        . '<strong class="dash-name me-auto">' . $name . '<span class="dash-hidden-lbl"> — ukryty</span></strong>'
        . '<button type="button" class="btn btn-sm btn-light" data-act="up" aria-label="Przesuń wyżej: ' . $name . '"><i class="bi bi-arrow-up" aria-hidden="true"></i></button>'
        . '<button type="button" class="btn btn-sm btn-light" data-act="down" aria-label="Przesuń niżej: ' . $name . '"><i class="bi bi-arrow-down" aria-hidden="true"></i></button>'
        . '<label class="visually-hidden" for="dr_' . h($k) . '">Obszar modułu ' . $name . '</label>'
        . '<select class="form-select form-select-sm dash-region-sel" id="dr_' . h($k) . '">' . $opts . '</select>'
        . '<button type="button" class="btn btn-sm btn-light dash-w-btn" data-act="width" aria-label="Szerokość modułu ' . $name . '">' . ($it['w'] === 'half' ? 'Połowa' : 'Cała') . '</button>'
        . '<button type="button" class="btn btn-sm btn-light" data-act="hide" aria-pressed="' . ($hidden ? 'true' : 'false') . '">' . ($hidden ? 'Pokaż' : 'Ukryj') . '</button>'
        . '</div><div class="dash-body">' . $DASH_BLK[$k] . '</div></div>';
};
?>
<form method="post" id="dashLayoutForm" class="dash-editbar" hidden>
  <?= csrf_field() ?><input type="hidden" name="_op" value="dash_layout"><input type="hidden" name="layout" id="dashLayoutJson">
  <div id="dashHiddenInputs"></div>
  <p class="mb-0 small me-auto"><i class="bi bi-arrows-move me-1" aria-hidden="true"></i><strong>Układanie pulpitu.</strong>
    Przeciągnij moduł za uchwyt albo użyj strzałek i listy obszarów. Ustawienie dotyczy tylko Twojego konta.</p>
  <button type="submit" class="btn btn-crm-primary btn-sm">Zapisz układ</button>
  <a href="<?= APP_URL ?>/crm/dashboard.php" class="btn btn-crm-outline btn-sm">Anuluj</a>
  <button type="submit" class="btn btn-link btn-sm" form="dashResetForm">Przywróć domyślny</button>
</form>
<form method="post" id="dashResetForm" hidden onsubmit="return confirm('Przywrócić domyślny układ i pokazać wszystkie moduły?')">
  <?= csrf_field() ?><input type="hidden" name="_op" value="dash_reset">
</form>
<p class="visually-hidden" id="dashLive" aria-live="polite"></p>

<div id="dashBoard">
  <div class="row g-3 dash-region dash-row" data-r="top" aria-label="Góra pulpitu"><?php foreach ($_dash_by_r['top'] as $_it) echo $_dash_blk($_it); ?></div>
  <div class="row g-3 dash-cols">
    <div class="col-lg-8 dash-region dash-col" data-r="left" aria-label="Lewa kolumna"><?php foreach ($_dash_by_r['left'] as $_it) echo $_dash_blk($_it); ?></div>
    <div class="col-lg-4 dash-region dash-col" data-r="right" aria-label="Prawa kolumna"><?php foreach ($_dash_by_r['right'] as $_it) echo $_dash_blk($_it); ?></div>
  </div>
  <div class="row g-3 dash-region dash-row" data-r="bottom" aria-label="Dół pulpitu"><?php foreach ($_dash_by_r['bottom'] as $_it) echo $_dash_blk($_it); ?></div>
</div>

<style>
#dashBoard { display:flex; flex-direction:column; gap:1rem; }
#dashBoard > .row { margin-top:0; }
.dash-col { display:flex; flex-direction:column; gap:1rem; }
.dash-blk .cs-wrap { margin-bottom:0; }
.dash-blk .crm-stats-bar { margin-top:0; }
.dash-bar { display:none; }
/* Poza trybem układania: puste obszary znikają, a samotna kolumna zajmuje całą szerokość */
#dashBoard:not(.is-editing) .dash-region:not(:has(> .dash-blk:not([hidden]))) { display:none; }
#dashBoard:not(.is-editing) .dash-cols:has(> .dash-col:not(:has(> .dash-blk:not([hidden])))) > .dash-col { flex:0 0 100%; max-width:100%; }
#dashBoard:not(.is-editing) .dash-cols:not(:has(.dash-blk:not([hidden]))) { display:none; }
/* Tryb układania */
.dash-editbar { position:sticky; top:.5rem; z-index:1030; display:flex; flex-wrap:wrap; align-items:center; gap:.5rem;
  background:#EFF6FF; border:1px solid #BFDBFE; color:#1E3A8A; border-radius:10px; padding:.6rem .9rem; margin-bottom:1rem; }
#dashBoard.is-editing .dash-region { min-height:70px; border:2px dashed #CBD5E1; border-radius:12px; padding:.5rem; margin-left:0; margin-right:0; }
#dashBoard.is-editing .dash-row { --bs-gutter-x:.75rem; }
#dashBoard.is-editing .dash-region.is-over { border-color:#2563EB; background:#F5F9FF; }
#dashBoard.is-editing .dash-blk[hidden] { display:block !important; opacity:.55; }
#dashBoard.is-editing .dash-blk[hidden] .dash-body { display:none; }
#dashBoard.is-editing .dash-blk { cursor:default; }
#dashBoard.is-editing .dash-blk.is-drag { opacity:.4; }
#dashBoard.is-editing .dash-bar { display:flex; flex-wrap:wrap; align-items:center; gap:.3rem; background:#fff; border:1px solid #D1D5DB;
  border-radius:8px 8px 0 0; padding:.3rem .45rem; font-size:.8rem; color:#111827; }
#dashBoard.is-editing .dash-body { border:1px solid #D1D5DB; border-top:0; border-radius:0 0 8px 8px; max-height:220px; overflow:hidden; pointer-events:none; }
#dashBoard.is-editing .dash-bar .btn { padding:.1rem .45rem; font-size:.75rem; border:1px solid #D1D5DB; color:#111827; }
#dashBoard.is-editing .dash-region-sel { width:auto; font-size:.75rem; padding-top:.1rem; padding-bottom:.1rem; }
.dash-grip { cursor:grab; color:#4B5563; font-size:1rem; padding:0 .15rem; }
.dash-hidden-lbl { display:none; font-weight:400; color:#4B5563; }
.dash-blk[hidden] .dash-hidden-lbl { display:inline; }
.dash-blk:not([data-w]) .dash-w-btn, .dash-col .dash-w-btn { display:none; }
</style>

<script>
(function () {
  var board = document.getElementById('dashBoard'), btn = document.getElementById('dashArrangeBtn'),
      form = document.getElementById('dashLayoutForm'), live = document.getElementById('dashLive');
  if (!board || !btn) return;
  var dragged = null;
  function say(t) { live.textContent = ''; setTimeout(function () { live.textContent = t; }, 30); }
  function regionOf(b) { return b.parentNode.getAttribute('data-r'); }
  function nameOf(b) { return b.querySelector('.dash-name').firstChild.textContent; }
  function fixCol(b) {
    var r = regionOf(b), half = b.getAttribute('data-w') === 'half' && (r === 'top' || r === 'bottom');
    b.className = 'dash-blk ' + (half ? 'col-12 col-lg-6' : 'col-12') + (b.classList.contains('is-drag') ? ' is-drag' : '');
    b.querySelector('.dash-region-sel').value = r;
    b.querySelector('.dash-w-btn').textContent = b.getAttribute('data-w') === 'half' ? 'Połowa' : 'Cała';
  }
  function setEditing(on) {
    board.classList.toggle('is-editing', on);
    form.hidden = !on;
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    board.querySelectorAll('.dash-blk').forEach(function (b) { b.draggable = on; });
    if (on) { say('Tryb układania włączony.'); form.scrollIntoView({block: 'nearest'}); }
  }
  btn.addEventListener('click', function () { setEditing(!board.classList.contains('is-editing')); });

  board.addEventListener('click', function (e) {
    var t = e.target.closest('[data-act]'); if (!t) return;
    var b = t.closest('.dash-blk'), act = t.getAttribute('data-act');
    if (act === 'up' || act === 'down') {
      var sib = act === 'up' ? b.previousElementSibling : b.nextElementSibling;
      if (sib) { act === 'up' ? b.parentNode.insertBefore(b, sib) : b.parentNode.insertBefore(sib, b); }
      else {   // na brzegu obszaru — przejdź do sąsiedniego obszaru
        var regs = [].slice.call(board.querySelectorAll('.dash-region')), i = regs.indexOf(b.parentNode) + (act === 'up' ? -1 : 1);
        if (regs[i]) { act === 'up' ? regs[i].appendChild(b) : regs[i].insertBefore(b, regs[i].firstChild); fixCol(b); }
      }
      t.focus(); say(nameOf(b) + ': przeniesiono.');
    } else if (act === 'width') {
      b.setAttribute('data-w', b.getAttribute('data-w') === 'half' ? 'full' : 'half'); fixCol(b);
      say(nameOf(b) + ': szerokość ' + (b.getAttribute('data-w') === 'half' ? 'połowa' : 'cała') + '.');
    } else if (act === 'hide') {
      var h = !b.hidden; b.hidden = h; if (h) b.setAttribute('data-hidden', '1'); else b.removeAttribute('data-hidden');
      t.textContent = h ? 'Pokaż' : 'Ukryj'; t.setAttribute('aria-pressed', h ? 'true' : 'false');
      say(nameOf(b) + (h ? ': ukryty.' : ': widoczny.'));
    }
  });
  board.addEventListener('change', function (e) {
    if (!e.target.classList.contains('dash-region-sel')) return;
    var b = e.target.closest('.dash-blk'), reg = board.querySelector('.dash-region[data-r="' + e.target.value + '"]');
    reg.appendChild(b); fixCol(b); e.target.focus(); say(nameOf(b) + ': przeniesiono na koniec obszaru.');
  });

  // Przeciąganie
  board.addEventListener('dragstart', function (e) {
    var b = e.target.closest && e.target.closest('.dash-blk');
    if (!b || !board.classList.contains('is-editing')) return;
    dragged = b; b.classList.add('is-drag'); e.dataTransfer.effectAllowed = 'move';
    try { e.dataTransfer.setData('text/plain', b.getAttribute('data-k')); } catch (x) {}
  });
  board.addEventListener('dragend', function () {
    if (dragged) { dragged.classList.remove('is-drag'); fixCol(dragged); }
    dragged = null; board.querySelectorAll('.is-over').forEach(function (r) { r.classList.remove('is-over'); });
  });
  board.addEventListener('dragover', function (e) {
    if (!dragged) return;
    var reg = e.target.closest('.dash-region'); if (!reg) return;
    e.preventDefault();
    board.querySelectorAll('.is-over').forEach(function (r) { if (r !== reg) r.classList.remove('is-over'); });
    reg.classList.add('is-over');
    var before = null, kids = [].slice.call(reg.children).filter(function (c) { return c !== dragged && c.classList.contains('dash-blk'); });
    for (var i = 0; i < kids.length; i++) {
      var r = kids[i].getBoundingClientRect();
      if (e.clientY < r.top || (e.clientY < r.bottom && e.clientY < r.top + r.height / 2 && e.clientX < r.right) ||
          (e.clientY >= r.top && e.clientY < r.bottom && e.clientX < r.left + r.width / 2 && r.width < reg.clientWidth * .75)) { before = kids[i]; break; }
    }
    if (before) { if (dragged.nextElementSibling !== before) reg.insertBefore(dragged, before); }
    else if (reg.lastElementChild !== dragged) reg.appendChild(dragged);
  });
  board.addEventListener('drop', function (e) { if (dragged) { e.preventDefault(); say(nameOf(dragged) + ': przeniesiono.'); } });

  form.addEventListener('submit', function (e) {
    if (e.submitter && e.submitter.getAttribute('form') === 'dashResetForm') return;
    var out = [], hid = document.getElementById('dashHiddenInputs'); hid.innerHTML = '';
    board.querySelectorAll('.dash-blk').forEach(function (b) {
      out.push({k: b.getAttribute('data-k'), r: regionOf(b), w: b.getAttribute('data-w')});
      if (b.hidden) { var i = document.createElement('input'); i.type = 'hidden'; i.name = 'hidden[]'; i.value = b.getAttribute('data-k'); hid.appendChild(i); }
    });
    document.getElementById('dashLayoutJson').value = JSON.stringify(out);
  });
})();
</script>
