<?php
/** modules/eSign/view/correctDone.php — po korekcie, gdy osoba poprawiająca podpisuje dopiero w dalszej kolejności. Zmienne: $env. */
require __DIR__ . '/_layout.php';
esignHead('Dane poprawione');
?>
<h1 class="h3">Dane poprawione</h1>
<div class="alert alert-success" role="status">Powstała nowa wersja dokumentu „<?= h($env['title']) ?>”. Wcześniejsze podpisy straciły ważność, a osoby, które podpisują pierwsze, dostały nowe zaproszenia.</div>
<p>Twoja kolej przyjdzie po nich. Wyślemy Ci wtedy e-mail z nowym linkiem. Dotychczasowy link już nie działa.</p>
<?php esignFoot();
