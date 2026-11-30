<?php
/**
 * modules/edok_views/view/bar.php — pasek „Widoki” nad listą EODoK i okienko „Zapisz widok”.
 * Wejście (z edok/index.php): $edokViews (lista), $edokView (bieżący albo null), $edokViewHidden (ukryte kolumny).
 */
$evUid = (int)(current_user()['id'] ?? 0);
$evUrl = APP_URL . '/modules/edok_views/router.php?_route=';
$evQuery = edokViewCleanQuery((string)($_SERVER['QUERY_STRING'] ?? ''));
$evOwn = $edokView && (int)$edokView['user_id'] === $evUid;
$evChanged = $edokView && $evQuery !== $edokView['query'];
?>
<style>
.edv-bar{display:flex;flex-wrap:wrap;align-items:center;gap:.35rem;margin:.25rem 0 .75rem}
.edv-bar__lbl{font-size:.8rem;font-weight:600;color:#495057;margin-right:.25rem}
.edv-chip{display:inline-flex;align-items:center;gap:.3rem;padding:.25rem .65rem;font-size:.82rem;border:1px solid #c8c8c8;background:#fff;color:#1d1d1d;text-decoration:none}
.edv-chip:hover,.edv-chip:focus-visible{background:#eef4ff;color:#1d1d1d}
.edv-chip:focus-visible{outline:2px solid #1E6DFF;outline-offset:1px}
.edv-chip[aria-current="true"]{background:#1E6DFF;border-color:#1E6DFF;color:#fff}
.edv-chip .bi-star-fill{color:#c25100}.edv-chip[aria-current="true"] .bi-star-fill{color:#ffd54a}
.edv-chip--add{border-style:dashed;color:#1E6DFF}
.edv-changed{font-size:.75rem;color:#7a3f03}
</style>
<nav class="edv-bar" aria-label="Widoki listy">
  <span class="edv-bar__lbl">Widoki:</span>
  <a class="edv-chip" href="<?= APP_URL ?>/edok/index.php?v=0"<?= !$edokView ? ' aria-current="true"' : '' ?>>Standardowy</a>
  <?php foreach ($edokViews as $v): $mine = (int)$v['user_id'] === $evUid; ?>
  <a class="edv-chip" href="<?= h(edokViewUrl($v)) ?>"<?= $edokView && (int)$edokView['id'] === (int)$v['id'] ? ' aria-current="true"' : '' ?>
     title="<?= h(($mine ? 'Twój widok' : 'Udostępniony') . ($v['shared'] ? ', widoczny dla wszystkich' : '') . ($v['is_default'] && $mine ? ', domyślny' : '')) ?>">
    <?php if ($v['is_default'] && $mine): ?><i class="bi bi-star-fill" aria-hidden="true"></i><span class="visually-hidden">Domyślny: </span><?php endif; ?>
    <?php if (!$mine): ?><i class="bi bi-people" aria-hidden="true"></i><span class="visually-hidden">Udostępniony: </span><?php endif; ?>
    <?= h($v['name']) ?>
  </a>
  <?php endforeach; ?>
  <div class="dropdown d-inline-block">
    <button type="button" class="edv-chip dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><i class="bi bi-layout-three-columns" aria-hidden="true"></i> Kolumny</button>
    <div class="dropdown-menu p-2" style="min-width:14rem" id="edvCols" data-view="<?= $evOwn ? (int)$edokView['id'] : 0 ?>">
      <div class="small text-muted mb-1"><?= $evOwn ? 'Zmiany zapiszą się w widoku „' . h($edokView['name']) . '”.' : ($edokView ? 'To widok udostępniony: zmiana działa do odświeżenia strony.' : 'Twoje kolumny w widoku standardowym.') ?></div>
      <?php foreach (EDOK_VIEW_COLS as $k => [$lbl, $nth]): ?>
      <div class="form-check"><input class="form-check-input edv-col" type="checkbox" value="<?= h($k) ?>" data-nth="<?= (int)$nth ?>" id="edvc_<?= h($k) ?>" <?= in_array($k, $edokViewHidden, true) ? '' : 'checked' ?>><label class="form-check-label" for="edvc_<?= h($k) ?>"><?= h($lbl) ?></label></div>
      <?php endforeach; ?>
      <span class="small text-success" id="edvColsMsg" role="status"></span>
    </div>
  </div>
  <button type="button" class="edv-chip edv-chip--add" data-bs-toggle="modal" data-bs-target="#edvSaveModal"><i class="bi bi-plus-lg" aria-hidden="true"></i> <?= $evOwn ? 'Zapisz widok' : 'Nowy widok' ?></button>
  <?php if ($evChanged): ?><span class="edv-changed"><i class="bi bi-pencil" aria-hidden="true"></i> filtry różnią się od zapisanych w widoku</span><?php endif; ?>
</nav>

<div class="modal fade" id="edvSaveModal" tabindex="-1" aria-labelledby="edvSaveTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" action="<?= h($evUrl . '/save') ?>" class="modal-content" style="border:0;border-top:6px solid #1E6DFF;border-radius:0">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="query" value="<?= h($evQuery) ?>">
      <input type="hidden" name="id" value="<?= $evOwn ? (int)$edokView['id'] : 0 ?>">
      <div class="modal-header">
        <h2 class="modal-title h6 mb-0" id="edvSaveTitle"><i class="bi bi-layout-three-columns me-2" aria-hidden="true"></i>Zapisz widok listy</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Anuluj"></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted">Widok zapamięta bieżące filtry (zakładkę, wyszukiwanie, kierunek, miesiąc i filtry szczegółowe) oraz wybrane kolumny.</p>
        <?php if ($evOwn): ?>
        <fieldset class="mb-3">
          <legend class="form-label fw-semibold mb-1">Zapisz jako</legend>
          <div class="form-check"><input class="form-check-input" type="radio" name="overwrite" id="edv_ow1" value="1" checked><label class="form-check-label" for="edv_ow1">zmiany w widoku „<?= h($edokView['name']) ?>”</label></div>
          <div class="form-check"><input class="form-check-input" type="radio" name="overwrite" id="edv_ow0" value="0"><label class="form-check-label" for="edv_ow0">nowy widok</label></div>
        </fieldset>
        <?php endif; ?>
        <label class="form-label fw-semibold" for="edv_name">Nazwa</label>
        <input type="text" class="form-control mb-3" id="edv_name" name="name" maxlength="60" required value="<?= $evOwn ? h($edokView['name']) : '' ?>" placeholder="Na przykład: Koszty do zapłaty">
        <fieldset class="mb-3">
          <legend class="form-label fw-semibold mb-1">Kolumny</legend>
          <div class="row row-cols-2 g-1">
            <?php foreach (EDOK_VIEW_COLS as $k => [$lbl]): ?>
            <div class="col"><div class="form-check"><input class="form-check-input" type="checkbox" name="cols[]" value="<?= h($k) ?>" id="edv_c_<?= h($k) ?>" <?= in_array($k, $edokViewHidden, true) ? '' : 'checked' ?>><label class="form-check-label" for="edv_c_<?= h($k) ?>"><?= h($lbl) ?></label></div></div>
            <?php endforeach; ?>
          </div>
          <div class="form-text">Numer dokumentu i pole zaznaczenia są zawsze widoczne.</div>
        </fieldset>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="is_default" value="1" id="edv_def" <?= $evOwn && $edokView['is_default'] ? 'checked' : '' ?>><label class="form-check-label" for="edv_def">Otwieraj ten widok domyślnie</label></div>
        <?php if (is_admin()): ?>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="shared" value="1" id="edv_sh" <?= $evOwn && $edokView['shared'] ? 'checked' : '' ?>><label class="form-check-label" for="edv_sh">Udostępnij wszystkim użytkownikom EdEK</label></div>
        <?php endif; ?>
      </div>
      <div class="modal-footer">
        <?php if ($evOwn): ?>
        <button type="submit" class="btn btn-outline-danger me-auto" form="edvDeleteForm">Usuń widok</button>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg" aria-hidden="true"></i> Zapisz</button>
      </div>
    </form>
  </div>
</div>
<?php if ($evOwn): ?>
<form method="post" action="<?= h($evUrl . '/delete') ?>" id="edvDeleteForm" class="d-none" onsubmit="return confirm('Usunąć widok „<?= h($edokView['name']) ?>”? Filtry i dokumenty się nie zmienią.');">
  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
  <input type="hidden" name="id" value="<?= (int)$edokView['id'] ?>">
</form>
<?php endif; ?>
<style id="edvColsCss"></style>
<script>
(function () {
  var box = document.getElementById('edvCols'); if (!box) return;
  var URL_ = <?= json_encode(APP_URL . '/modules/edok_views/router.php?_route=/cols') ?>, CSRF = <?= json_encode(csrf_token()) ?>, shared = <?= $edokView && !$evOwn ? 'true' : 'false' ?>, t = null;
  function apply() {
    var srv = document.getElementById('edvServerCols'); if (srv) srv.remove();
    var sel = [];
    box.querySelectorAll('.edv-col').forEach(function (c) { if (!c.checked) { sel.push('.edl-table tr > th:nth-child(' + c.dataset.nth + ')', '.edl-table tr > td:nth-child(' + c.dataset.nth + '):not([colspan])'); } });
    document.getElementById('edvColsCss').textContent = sel.length ? sel.join(',') + '{display:none !important}' : '';
    document.querySelectorAll('.edl-table tr > *').forEach(function (el) { el.style.removeProperty('display'); });
  }
  function save() {
    if (shared) return;
    var fd = new FormData(); fd.append('_csrf', CSRF); fd.append('view', box.dataset.view);
    box.querySelectorAll('.edv-col:checked').forEach(function (c) { fd.append('cols[]', c.value); });
    fetch(URL_, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
      var m = document.getElementById('edvColsMsg'); m.className = 'small ' + (r.ok ? 'text-success' : 'text-danger'); m.textContent = r.ok ? 'Zapisano.' : (r.msg || 'Nie zapisano.');
      clearTimeout(t); t = setTimeout(function () { m.textContent = ''; }, 1500);
    });
  }
  box.addEventListener('change', function (e) { if (e.target.classList.contains('edv-col')) { apply(); save(); } });
})();
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var m = document.getElementById('edvSaveModal'); if (m) document.body.appendChild(m);
  var o0 = document.getElementById('edv_ow0'), o1 = document.getElementById('edv_ow1'), n = document.getElementById('edv_name');
  if (o0 && n) {
    var orig = n.value;
    o0.addEventListener('change', function () { if (o0.checked) { n.value = ''; n.focus(); } });
    o1.addEventListener('change', function () { if (o1.checked) n.value = orig; });
  }
});
</script>
