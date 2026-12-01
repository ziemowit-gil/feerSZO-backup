<?php
/** modules/eSign/view/gone.php — nieważny albo zastąpiony link (Bootstrap). */
require __DIR__ . '/_layout.php';
esignHead('Link nieważny');
?>
<h1 class="h3">Ten link jest nieważny</h1>
<div class="card"><div class="card-body">
  <p>Link mógł zostać zastąpiony nowym (nadawca wysłał zaproszenie ponownie), dokument mógł zostać anulowany albo adres jest niepełny.</p>
  <p class="mb-0">Sprawdź najnowszą wiadomość z prośbą o podpis albo skontaktuj się z osobą, która wysłała dokument.</p>
</div></div>
<?php esignFoot();
