<?php
/**
 * modules/eSign/view/_busy.php — okienko „Łączę się z serwerem…” z kręcącym się kółkiem na czas wysyłania formularza
 * (podpis, panel kopert, kreator umów, umowy WU, kreator SZK). Dołączane raz na stronę (include_once).
 *
 * Pokazuje się po każdym wysłaniu formularza POST, którego nikt nie zatrzymał (walidacja, okienko formy dokumentowej).
 * Wysyłkę z kodu (form.submit()) poprzedza window.esignBusy(). Formularz z data-busy-download (odpowiedź to plik do pobrania,
 * strona zostaje) — okienko znika samo po chwili. Zawsze znika po 25 s albo po powrocie na stronę z historii przeglądarki.
 * Natywny <dialog>: blokuje podwójne kliknięcia, czytnik ekranu odczyta komunikat (role="status").
 */
?>
<dialog id="esBusy" class="border-0 shadow p-0" aria-labelledby="esBusyT" style="width:min(22rem,calc(100% - 2rem))">
  <div class="p-4 text-center" role="status" aria-live="polite">
    <div class="spinner-border text-primary mb-3" style="width:3rem;height:3rem" aria-hidden="true"></div>
    <div id="esBusyT" class="fw-semibold">Łączę się z serwerem…</div>
    <div class="small text-body-secondary mt-1" id="esBusyD">Nie zamykaj strony i nie klikaj ponownie.</div>
  </div>
</dialog>
<style>#esBusy::backdrop{background:rgba(20,24,31,.45)}#esBusy{border-radius:4px}</style>
<script>
(function () {
  var dlg = document.getElementById('esBusy'), t = null;
  if (!dlg || window.esignBusy) return;
  function hide() { clearTimeout(t); if (dlg.open) dlg.close(); }
  window.esignBusy = function (text, ms) {
    document.getElementById('esBusyT').textContent = text || 'Łączę się z serwerem…';
    if (!dlg.open) { if (typeof dlg.showModal === 'function') dlg.showModal(); else dlg.setAttribute('open', ''); }
    clearTimeout(t); t = setTimeout(hide, ms || 25000);
  };
  window.esignBusyHide = hide;
  dlg.addEventListener('cancel', function (e) { e.preventDefault(); });   // Esc nie przerywa wysyłki
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f || (f.method || '').toLowerCase() !== 'post' || f.hasAttribute('data-no-busy')) return;
    setTimeout(function () {              // po innych obsługach: zatrzymana wysyłka (walidacja, okienko) nie pokazuje kółka
      if (ev.defaultPrevented) return;
      if (f.hasAttribute('data-busy-download')) window.esignBusy('Przygotowuję plik…', 4000);
      else window.esignBusy();
    }, 0);
  });
  window.addEventListener('pageshow', hide);
})();
</script>
