<?php
/**
 * modules/crmAccessLog/view/gate.php — formularz „Cel wejścia w kartotekę” przed otwarciem karty kontaktu.
 * Wejście: $contact (wiersz kontaktu), $gateError (?string), $gateOld (['reason_id'=>int, 'reason_text'=>string]).
 * Zwykła strona z formularzem (nie okno nakładane): fokus na nagłówku, grupa opcji z legendą,
 * błąd powiązany z polami (aria-describedby, aria-invalid), pole opisu wymagane przy szablonie „Inne”.
 */
$reasons = crmAccessReasons(true);
$ttl = crmAccessTtl();
$selId = (int)($gateOld['reason_id'] ?? 0);
$PAGE_TITLE = 'CRM — Cel wejścia w kartotekę';
include dirname(__DIR__, 3) . '/crm/includes/header_crm.php';
?>
<style>
.cag-wrap { max-width: 40rem; margin: 1.5rem auto; }
.cag-card { background: #fff; border: 1px solid #D1D5DB; border-radius: 10px; padding: 1.25rem 1.5rem; }
.cag-card h1 { font-size: 1.25rem; font-weight: 700; color: #111827; }
.cag-card h1:focus { outline: 3px solid #0B5CAD; outline-offset: 3px; }
.cag-lead { color: #374151; font-size: .92rem; }
.cag-opt { display: flex; gap: .6rem; align-items: flex-start; padding: .55rem .7rem; border: 1px solid #E5E7EB; border-radius: 8px; margin-bottom: .4rem; color: #111827; }
.cag-opt:hover { border-color: #9CA3AF; }
.cag-opt input { margin-top: .25rem; flex-shrink: 0; width: 1.05rem; height: 1.05rem; }
.cag-opt input:focus-visible { outline: 3px solid #0B5CAD; outline-offset: 2px; }
.cag-opt:has(input:checked) { border-color: #0B5CAD; background: #EEF4FF; }
.cag-vis { display: block; font-size: .78rem; color: #4B5563; }
.cag-err { color: #B42318; font-weight: 600; }
.cag-card textarea:focus, .cag-card .btn:focus-visible, .cag-card a:focus-visible { outline: 3px solid #0B5CAD; outline-offset: 2px; }
</style>
<div class="cag-wrap">
  <div class="cag-card">
    <h1 id="cagTitle" tabindex="-1"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Cel wejścia w kartotekę</h1>
    <p class="cag-lead">Kartoteka: <strong><?= h($contact['imie_nazwisko']) ?></strong>.
      Zanim ją otworzysz, wskaż, w jakim celu przeglądasz dane. Wpis trafia do dziennika wejść.
      Uzasadnienie obowiązuje do końca sesji, dopóki zaglądasz do kartoteki częściej niż co <?= $ttl ?> min.</p>
    <?php if ($gateError): ?>
    <p class="cag-err" id="cagErr" role="alert"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><?= h($gateError) ?></p>
    <?php endif; ?>
    <?php if (!$reasons): ?>
    <p class="cag-err" role="alert">Nie ma aktywnych szablonów uzasadnień. Poproś administratora CRM o ich dodanie w Ustawieniach.</p>
    <?php else: ?>
    <form method="post" action="<?= h(APP_URL . '/crm/contact/view.php?id=' . (int)$contact['id']) ?>" novalidate>
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="_action" value="access_reason">
      <fieldset class="mb-3"<?= $gateError ? ' aria-describedby="cagErr"' : '' ?>>
        <legend class="fs-6 fw-semibold mb-2" style="color:#111827">Cel wejścia <span aria-hidden="true">*</span><span class="visually-hidden">(wymagane)</span></legend>
        <?php foreach ($reasons as $i => $r): $rid = (int)$r['id']; ?>
        <label class="cag-opt" for="cagR<?= $rid ?>">
          <input type="radio" name="reason_id" value="<?= $rid ?>" id="cagR<?= $rid ?>" required
                 data-needs-text="<?= (int)$r['needs_text'] ?>"<?= $selId === $rid ? ' checked' : '' ?><?= $gateError && !$selId ? ' aria-invalid="true"' : '' ?>>
          <span><?= h($r['label']) ?>
            <span class="cag-vis"><?= (int)$r['visible'] ? 'Osoba zobaczy to wejście w portalu („Dostęp do moich danych”).' : 'Wejście nie jest pokazywane osobie w portalu.' ?></span></span>
        </label>
        <?php endforeach; ?>
      </fieldset>
      <div class="mb-3">
        <label for="cagText" class="form-label fw-semibold" style="color:#111827">Szczegóły <span id="cagTextReq">(opcjonalnie)</span></label>
        <textarea name="reason_text" id="cagText" class="form-control" rows="2" maxlength="500" aria-describedby="cagTextHint<?= $gateError ? ' cagErr' : '' ?>"><?= h((string)($gateOld['reason_text'] ?? '')) ?></textarea>
        <div id="cagTextHint" class="form-text" style="color:#4B5563">Np. numer sprawy albo zgłoszenia. Przy celu „Inne” opis jest wymagany. Szczegóły są notatką wewnętrzną — osoba ich nie widzi.</div>
      </div>
      <div class="d-flex gap-2 flex-wrap">
        <button type="submit" class="btn btn-primary" style="background:#0B5CAD;border-color:#0B5CAD"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Otwórz kartotekę</button>
        <a href="<?= h(APP_URL . '/crm/index.php') ?>" class="btn btn-outline-secondary" style="color:#374151;border-color:#6B7280">Wróć do listy</a>
      </div>
    </form>
    <?php endif; ?>
  </div>
</div>
<script>
(function () {
  var t = document.getElementById('cagTitle'); if (t) t.focus();
  var txt = document.getElementById('cagText'), req = document.getElementById('cagTextReq');
  function sync() {
    var c = document.querySelector('input[name="reason_id"]:checked');
    var need = !!(c && c.getAttribute('data-needs-text') === '1');
    if (!txt) return;
    txt.required = need;
    if (need) txt.setAttribute('aria-required', 'true'); else txt.removeAttribute('aria-required');
    if (req) req.textContent = need ? '(wymagane)' : '(opcjonalnie)';
  }
  document.querySelectorAll('input[name="reason_id"]').forEach(function (r) { r.addEventListener('change', sync); });
  sync();
})();
</script>
<?php include dirname(__DIR__, 3) . '/crm/includes/footer_crm.php'; ?>
