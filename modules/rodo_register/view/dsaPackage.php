<?php
/** Paczka RODO do wydruku — samodzielna strona A4. Zmienne: $p (DsaExportService::build), $r (wniosek), $cel, $kto, $codes. */
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Informacja o przetwarzanych danych — wniosek <?= (int)$p['wniosek'] ?></title>
<style>
  @page { size: A4 portrait; margin: 14mm; }
  body { font: 10pt/1.4 Arial, Helvetica, sans-serif; color: #111; margin: 0; padding: 16px; background: #fff; max-width: 190mm; }
  h1 { font-size: 14pt; margin: 0 0 4px; } h2 { font-size: 12pt; margin: 18px 0 4px; border-bottom: 1px solid #999; padding-bottom: 2px; }
  h3 { font-size: 10pt; margin: 10px 0 3px; } .meta { color: #444; font-size: 9pt; margin-bottom: 10px; }
  dl { display: grid; grid-template-columns: 34% 66%; gap: 2px 8px; margin: 4px 0 8px; } dt { font-weight: bold; } dd { margin: 0; white-space: pre-wrap; }
  table { width: 100%; border-collapse: collapse; margin-bottom: 6px; } th, td { border: 1px solid #777; padding: 2px 5px; text-align: left; vertical-align: top; font-size: 8.5pt; word-break: break-word; }
  th { background: #eee; width: 32%; font-weight: normal; } .note { font-size: 9pt; background: #f4f4f4; padding: 4px 6px; }
  section { page-break-inside: auto; } table { page-break-inside: avoid; }
  .bar { margin-bottom: 12px; } .bar button { font-size: 11pt; padding: 6px 14px; cursor: pointer; }
  @media print { .bar { display: none; } body { padding: 0; } }
</style></head><body>
<div class="bar"><button type="button" onclick="window.print()">Drukuj</button>
  <a href="<?= h(route('rodo.request.export', ['id' => (int)$p['wniosek']])) ?>" style="margin-left:8px;font-size:11pt">Pobierz JSON (przeniesienie danych)</a>
  <a href="<?= h(route('rodo.request', ['id' => (int)$p['wniosek']])) ?>" style="margin-left:8px;font-size:11pt">Wróć do wniosku</a>
  <p style="font-size:9pt;color:#444;margin:6px 0 0">Sprawdź treść przed wysłaniem: usuń dane innych osób, jeśli pojawiły się w rekordach (art. 15 ust. 4).</p></div>

<h1>Informacja o przetwarzaniu danych osobowych i kopia danych</h1>
<div class="meta"><?= h($p['administrator']) ?> · odpowiedź na wniosek nr <?= (int)$p['wniosek'] ?> (<?= h(RODO_REQUEST_TYPES[$p['typ']] ?? $p['typ']) ?>) z dnia <?= h($r['data_wplywu']) ?> · stan na <?= h($p['wygenerowano']) ?><?= $cel === 'wew' ? ' · do użytku wewnętrznego' : '' ?></div>
<p>Dotyczy: <strong><?= h($p['osoba']['wnioskodawca']) ?></strong><?= $p['osoba']['email'] ? ' (' . h($p['osoba']['email']) . ')' : '' ?></p>
<p>Zgodnie z art. 15 RODO przekazujemy informacje o tym, jakie dane przetwarzamy, w jakim celu, na jakiej podstawie, komu je udostępniamy i jak długo przechowujemy, oraz kopię tych danych.</p>

<?php if (!$p['zbiory']): ?><p class="note">Nie przetwarzamy danych osobowych powiązanych z podanym adresem e-mail ani numerem PESEL.</p><?php endif; ?>
<?php foreach ($p['zbiory'] as $i => $z): ?>
<section>
  <h2><?= ($i + 1) ?>. <?= h($z['zbior']) ?> <span style="font-weight:normal;font-size:9pt">(rekordów: <?= (int)$z['liczba'] ?>)</span></h2>
  <?php if ($c = $z['czynnosc']): ?><dl>
    <dt>Cel przetwarzania</dt><dd><?= h($c['cel']) ?></dd>
    <dt>Podstawa prawna</dt><dd><?= h($c['podstawa'] ?: '—') ?></dd>
    <dt>Kategorie danych</dt><dd><?= h($c['kategorie_danych'] ?: '—') ?></dd>
    <dt>Odbiorcy</dt><dd><?= h($c['odbiorcy'] ?: '—') ?></dd>
    <dt>Okres przechowywania</dt><dd><?= h($c['okres'] ?: '—') ?></dd>
    <dt>Przekazanie poza EOG</dt><dd><?= h($c['transfer']) ?></dd>
  </dl><?php else: ?><p class="note">Brak powiązanej czynności w rejestrze — uzupełnij „Moduły / tabele w SZO” w rejestrze czynności.</p><?php endif; ?>
  <?php if ($z['zatrzymane'] !== ''): ?><p class="note">Dane przechowujemy z mocy prawa: <?= h($z['zatrzymane']) ?>.</p><?php endif; ?>
  <?php foreach ($z['rekordy'] as $j => $rec): ?>
    <h3>Rekord <?= ($j + 1) ?></h3>
    <table><caption style="position:absolute;left:-9999px"><?= h($z['zbior']) ?>, rekord <?= ($j + 1) ?></caption>
    <?php foreach ($rec as $k => $v): ?><tr><th scope="row"><?= h($k) ?></th><td><?= nl2br(h($v)) ?></td></tr><?php endforeach; ?></table>
  <?php endforeach; ?>
</section>
<?php endforeach; ?>

<h2>Pani/Pana prawa</h2>
<ul><?php foreach ($p['prawa'] as $t): ?><li><?= h($t) ?></li><?php endforeach; ?></ul>
<p class="meta">Przygotował(a): <?= h($kto) ?></p>
<?= $codes ?>
</body></html>
