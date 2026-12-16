<?php
/** modules/ti_room_srs/view/_reveal.php — przycisk „Odkryj PESEL” / „Ukryj PESEL” dla pól [data-trs-reveal]. */
?>
<script>
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-trs-reveal]');
  if (!b) return;
  var f = document.getElementById(b.getAttribute('data-trs-reveal'));
  if (!f) return;
  var show = f.type === 'password';
  f.type = show ? 'text' : 'password';
  b.setAttribute('aria-pressed', show ? 'true' : 'false');
  b.querySelector('span').textContent = show ? 'Ukryj PESEL' : 'Odkryj PESEL';
  b.querySelector('i').className = (show ? 'bi bi-eye-slash' : 'bi bi-eye') + ' me-1';
});
</script>
