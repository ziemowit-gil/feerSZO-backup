<?php
/**
 * includes/edokUiModals.php — potwierdzenia w okienkach (modal) na stronach EODoK.
 *
 * flash_html() na stronach EODoK (edokUiIsPage()) zamiast powiadomienia w rogu pokazuje okienko
 * z komunikatem, a raz na stronę dokłada okienko „Czy na pewno?”, które zastępuje systemowe confirm():
 * wywołanie confirm() z obsługi kliknięcia/wysłania formularza zwraca false, pokazuje okienko,
 * a po „Tak” powtarza to samo kliknięcie/wysłanie (wtedy confirm() zwraca true). confirm() poza
 * obsługą zdarzenia działa jak dotąd (systemowe okno).
 */

/** Czy bieżąca strona należy do EODoK (edok/*.php albo moduły edok_import / edok_bulk). */
function edokUiIsPage(): bool {
    $s = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $u = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    foreach ([$s, $u] as $p) if (preg_match('#/edok/[^/]+\.php$#', $p) || str_contains($p, '/modules/edok_')) return true;
    return false;
}

/** Okienko z komunikatem ($f = ['type','msg'] z flash_get) i — raz na stronę — okienko „Czy na pewno?”. */
function edokUiModalsHtml(?array $f): string {
    static $shim = false;
    $out = '';
    if ($f) {
        [$ico, $col, $ttl] = match ($f['type']) {
            'success' => ['bi-check-circle', '#007a00', 'Gotowe'],
            'danger', 'error' => ['bi-x-octagon', '#a20025', 'Błąd'],
            'warning' => ['bi-exclamation-triangle', '#c25100', 'Uwaga'],
            default => ['bi-info-circle', '#0050ef', 'Informacja'],
        };
        $msg = nl2br(h((string)$f['msg']));
        $out .= <<<HTML
<div class="modal fade" id="edokFlashModal" tabindex="-1" aria-labelledby="edokFlashTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content" style="border:0;border-top:6px solid {$col};border-radius:0">
      <div class="modal-header">
        <h2 class="modal-title h6 mb-0" id="edokFlashTitle"><i class="bi {$ico} me-2" style="color:{$col}" aria-hidden="true"></i>{$ttl}</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">{$msg}</div>
      <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button></div>
    </div>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var m = document.getElementById('edokFlashModal');
  if (!m || !window.bootstrap) return;
  document.body.appendChild(m);
  m.addEventListener('shown.bs.modal', function () { var b = m.querySelector('.modal-footer .btn'); if (b) b.focus(); });
  bootstrap.Modal.getOrCreateInstance(m).show();
});
</script>
HTML;
    }
    if (!$shim) {
        $shim = true;
        // Słownik działań: pola projektu → lista wyboru (modules/edok_dzialania).
        try { require_once dirname(__DIR__) . '/modules/edok_dzialania/logic/edokDzialania.php'; $out .= edokDzialaniaPickerHtml(); } catch (\Throwable $e) {}
        $out .= <<<'HTML'
<div class="modal fade" id="edokConfirmModal" tabindex="-1" aria-labelledby="edokConfirmTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content" style="border:0;border-top:6px solid #0050ef;border-radius:0">
      <div class="modal-header">
        <h2 class="modal-title h6 mb-0" id="edokConfirmTitle"><i class="bi bi-question-circle me-2" style="color:#0050ef" aria-hidden="true"></i>Potwierdź</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Anuluj"></button>
      </div>
      <div class="modal-body" id="edokConfirmMsg" style="white-space:pre-line"></div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="button" class="btn btn-primary" id="edokConfirmOk">Tak</button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var nativeConfirm = window.confirm.bind(window), ev = null, allow = false;
  // Zapamiętujemy zdarzenie, w którego obsłudze może paść confirm() (faza przechwytywania = przed onsubmit/onclick).
  function track(type) {
    document.addEventListener(type, function (e) {
      ev = { type: type, target: e.target, submitter: e.submitter || null };
      setTimeout(function () { ev = null; }, 0);
    }, true);
  }
  track('submit'); track('click');
  window.confirm = function (msg) {
    if (allow) { allow = false; return true; }
    var m = document.getElementById('edokConfirmModal');
    if (!ev || !m || !window.bootstrap) return nativeConfirm(msg);
    var e = ev; ev = null;
    if (m.parentNode !== document.body) document.body.appendChild(m);
    document.getElementById('edokConfirmMsg').textContent = String(msg == null ? '' : msg);
    var danger = /usun|usuń|wycof|nieodwracaln|nie można cofnąć|odepnij|odpiąć/i.test(String(msg));
    var ok = document.getElementById('edokConfirmOk');
    ok.className = 'btn ' + (danger ? 'btn-danger' : 'btn-primary');
    var inst = bootstrap.Modal.getOrCreateInstance(m), confirmed = false;
    // Okienko nad innym okienkiem (np. potwierdzenie w oknie akcji zbiorczej).
    m.style.zIndex = document.querySelector('.modal.show') ? 1065 : '';
    ok.onclick = function () { confirmed = true; inst.hide(); };
    m.addEventListener('shown.bs.modal', function f() { m.removeEventListener('shown.bs.modal', f); ok.focus(); });
    m.addEventListener('hidden.bs.modal', function h() {
      m.removeEventListener('hidden.bs.modal', h);
      var bd = document.querySelectorAll('.modal-backdrop');
      if (document.querySelector('.modal.show')) { document.body.classList.add('modal-open'); if (bd.length > 1) bd[bd.length - 1].remove(); }
      if (!confirmed) return;
      allow = true;
      if (e.type === 'submit') {
        var form = e.target;
        if (form.requestSubmit) form.requestSubmit(e.submitter && e.submitter.form === form ? e.submitter : undefined); else form.submit();
      } else if (e.target && e.target.click) {
        e.target.click();
      }
      setTimeout(function () { allow = false; }, 0);
    });
    inst.show();
    return false;
  };
})();
</script>
HTML;
    }
    return $out;
}
