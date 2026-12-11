<?php
/** Podsumowanie paczki audytowej (samodzielny HTML w ZIP). Zmienne: $s, $org, $kto, $kiedy. */
$row = fn(string $l, $v, string $uw = '') => '<tr><th scope="row">' . h($l) . '</th><td>' . h((string)$v) . '</td><td>' . h($uw) . '</td></tr>';
$d = $s['pulpit'];
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Podsumowanie ochrony danych osobowych — <?= h($org) ?></title>
<style>body{font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:#1a1a1a;max-width:60rem;margin:2rem auto;padding:0 1rem}
h1{font-size:1.5rem;margin:0 0 .25rem}h2{font-size:1.1rem;margin:1.75rem 0 .5rem;border-bottom:2px solid #1E6DFF;padding-bottom:.2rem}
table{border-collapse:collapse;width:100%}th,td{border:1px solid #c8c8c8;padding:.35rem .55rem;text-align:left;vertical-align:top}th[scope=row]{width:45%;font-weight:600;background:#f5f7fa}
.meta{color:#555}.ok{color:#146c2e;font-weight:600}.zle{color:#b00020;font-weight:600}@media print{body{margin:0}}</style></head>
<body>
<h1>Podsumowanie stanu ochrony danych osobowych</h1>
<p class="meta"><?= h($org) ?> · stan na <?= h($kiedy) ?> · przygotował(a): <?= h($kto) ?> · okres: od <?= h($s['od']) ?> (12 miesięcy)</p>

<h2>Integralność dziennika dostępu do danych</h2>
<p class="<?= !empty($s['dziennik']['ok']) ? 'ok' : 'zle' ?>"><?= !empty($s['dziennik']['ok']) ? 'Dziennik nienaruszony' : 'UWAGA: łańcuch dziennika przerwany przy wpisie nr ' . (int)($s['dziennik']['broken_at'] ?? 0) ?></p>
<p>Wpisów: <?= (int)($s['dziennik']['rows'] ?? 0) ?>. Każdy wpis jest powiązany skrótem z poprzednim, więc usunięcie albo zmiana wpisu jest wykrywalna.</p>

<h2>Rejestr czynności i ryzyko</h2>
<table><tbody>
<?= $row('Czynności przetwarzania w rejestrze', $s['czynnosci'], $d['czynnosci_szkic'] ? $d['czynnosci_szkic'] . ' w szkicu' : 'wszystkie zatwierdzone') ?>
<?= $row('W tym z danymi szczególnych kategorii', $s['czynnosci_szczegolne']) ?>
<?= $row('Czynności z oceną ryzyka', $s['ryzyko_ocenione'] . ' z ' . $s['czynnosci'], $s['ryzyko_wysokie'] ? 'ryzyko wysokie (P × S ≥ 15): ' . $s['ryzyko_wysokie'] : '') ?>
<?= $row('Wymagana ocena skutków (DPIA)', $d['dpia_wymagane']) ?>
<?= $row('Środki techniczne i organizacyjne (TOMs)', $s['toms']) ?>
<?= $row('Szyfrowanie pól osobnym kluczem', $d['klucz_osobny'] ? 'tak' : 'nie — klucz wspólny z aplikacją') ?>
</tbody></table>

<h2>Naruszenia (12 miesięcy)</h2>
<table><tbody>
<?= $row('Naruszenia ochrony danych', $s['naruszenia']) ?>
<?= $row('Zgłoszone do UODO', $s['naruszenia_uodo']) ?>
<?= $row('Bez zgłoszenia po upływie 72 h', $s['naruszenia_po_terminie'], $s['naruszenia_po_terminie'] ? 'wymaga wyjaśnienia' : '') ?>
<?= $row('Bliskie wpadki (bez naruszenia)', $s['bliskie_wpadki']) ?>
<?= $row('Otwarte obecnie', $d['naruszenia_otwarte']) ?>
</tbody></table>

<h2>Wnioski osób (12 miesięcy)</h2>
<table><tbody>
<?= $row('Wnioski złożone', $s['wnioski']) ?>
<?= $row('Zamknięte', $s['wnioski_zamkniete']) ?>
<?= $row('Otwarte obecnie', $d['wnioski_otwarte'], $d['wnioski_po_terminie'] ? 'po terminie: ' . $d['wnioski_po_terminie'] : '') ?>
</tbody></table>

<h2>Podmioty przetwarzające i dostęp</h2>
<table><tbody>
<?= $row('Podmioty przetwarzające i odbiorcy', $s['podmioty']) ?>
<?= $row('Bez umowy powierzenia', $d['podmioty_bez_umowy']) ?>
<?= $row('Przekazanie poza EOG', $s['podmioty_poza_eog']) ?>
<?= $row('Umowy wygasające lub wygasłe (alerty)', count($d['podmioty_alerty'])) ?>
<?= $row('Aktywne upoważnienia do przetwarzania', $s['upowaznienia']) ?>
<?= $row('Polityka bezpieczeństwa', $s['polityka'] ? 'wersja ' . $s['polityka']['wersja'] . ': zaakceptowało ' . $s['polityka']['ok'] . ' z ' . $s['polityka']['wymagane'] : 'nie opublikowano') ?>
</tbody></table>

<h2>Minimalizacja i retencja (12 miesięcy)</h2>
<table><tbody>
<?= $row('Wykonania retencji', $s['retencja_wykonan'], 'wierszy usuniętych lub zanonimizowanych: ' . $s['retencja_wierszy']) ?>
<?= $row('Automatyczna retencja', $s['retencja_auto'] ? 'włączona' : 'wyłączona') ?>
<?= $row('Aktywne blokady prawne', $s['blokady']) ?>
<?= $row('Zniszczone skany po weryfikacji', $s['skany_zniszczone']) ?>
<?= $row('Skany czekające na weryfikację', $d['skany_do_weryfikacji']) ?>
<?= $row('Zadziałania kontroli adresatów poczty (DLP)', $s['dlp']) ?>
</tbody></table>

<h2>Zawartość paczki</h2>
<p>Raporty w PDF i CSV (pełne, bez filtrów), rejestr czynności w Word, spis plików z sumami SHA-256 (<code>00-spis-plikow.txt</code>). Raport wniosków nie zawiera danych wnioskodawców.</p>
</body></html>
