<?php
/** Raporty do wydruku. Zmienne: $reports (typ => tytuł), $wzory (zapisane wzory raportów). */
$PAGE_TITLE = 'Raporty RODO'; $active = 'rodo.reports';
include __DIR__ . '/_head.php';
require_once dirname(__DIR__) . '/logic/rodoDocx.php';
require_once dirname(__DIR__) . '/logic/rodoColumns.php';
$wzory = $wzory ?? [];
?>
<p class="text-muted">Przed każdym wydrukiem i pobraniem system pyta, czy to dokument do EZD (z kodem QR i kreskowym) czy do użytku wewnętrznego (bez kodów). Każdy raport można otworzyć jako stronę do wydruku (A4) albo pobrać jako <strong>plik PDF</strong>; rejestr czynności, wykaz zbiorów, wykaz podmiotów i rejestr lokalizacji także jako <strong>plik Word</strong> do edycji. Raport wniosków nie zawiera danych wnioskodawców — tylko numer, rodzaj, terminy i status.</p>
<form method="post" action="<?= h(route('rodo.audit.package')) ?>" class="card card-body mb-3" style="max-width:52rem" aria-labelledby="pk-h"><?= csrf_field() ?>
  <h2 class="h6 mb-1" id="pk-h"><i class="bi bi-file-earmark-zip" aria-hidden="true"></i> Paczka audytowa dla zarządu</h2>
  <p class="small text-muted mb-2" id="pk-d">Jeden plik ZIP: podsumowanie stanu ochrony danych (wskaźniki, naruszenia i wnioski z 12 miesięcy, akceptacje polityki, integralność dziennika), wszystkie raporty w PDF i CSV, rejestr czynności w Word oraz spis plików z sumami SHA-256. Generowanie trwa do minuty; wydanie paczki jest zapisywane w dzienniku RODO.</p>
  <div><button class="btn btn-sm btn-primary" type="submit" aria-describedby="pk-d">Pobierz paczkę ZIP</button></div>
</form>
<div class="list-group" style="max-width:52rem">
<?php foreach ($reports as $k => $t): ?>
  <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-file-earmark-text me-2" aria-hidden="true"></i><?= h($t) ?></span>
    <span class="d-flex gap-2">
      <a class="btn btn-sm btn-primary" href="<?= h(route('rodo.report.pdf', ['typ' => $k])) ?>"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Pobierz PDF<span class="visually-hidden">: <?= h($t) ?></span></a>
      <?php if (in_array($k, RODO_DOCX_TYPES, true)): ?><a class="btn btn-sm btn-outline-primary" href="<?= h(route('rodo.report.docx', ['typ' => $k])) ?>"><i class="bi bi-file-earmark-word" aria-hidden="true"></i> Pobierz Word<span class="visually-hidden">: <?= h($t) ?></span></a><?php endif; ?>
      <a class="btn btn-sm btn-outline-secondary" href="<?= h(route('rodo.report', ['typ' => $k])) ?>" target="_blank" rel="noopener"><i class="bi bi-printer" aria-hidden="true"></i> Wydruk<span class="visually-hidden">: <?= h($t) ?> (nowa karta)</span></a>
      <?php if (isset(RODO_REPORT_COLS[$k])): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(route('rodo.report.csv', ['typ' => $k])) ?>"><i class="bi bi-filetype-csv" aria-hidden="true"></i> CSV<span class="visually-hidden">: <?= h($t) ?></span></a><?php endif; ?>
    </span>
  </div>
<?php endforeach; ?>
</div>

<h2 class="h5 mt-4 mb-2" id="wzory-h">Wzory raportów</h2>
<p class="text-muted" style="max-width:52rem">Wzór zapamiętuje rodzaj raportu, kolumny i zakres (filtry). Nowy wzór zbudujesz w kreatorze.</p>
<p><a class="btn btn-sm btn-primary" href="<?= h(route('rodo.template.form')) ?>"><i class="bi bi-magic" aria-hidden="true"></i> Nowy wzór (kreator)</a></p>
<?php if ($wzory): ?>
<div class="list-group" style="max-width:52rem" aria-labelledby="wzory-h">
<?php foreach ($wzory as $w): $p = ['typ' => $w['typ'], 'wzor' => (int)$w['id']]; $nm = (string)$w['nazwa']; ?>
  <div class="list-group-item">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span><i class="bi bi-bookmark me-2" aria-hidden="true"></i><strong><?= h($nm) ?></strong>
        <span class="text-muted small"> · <?= h($reports[$w['typ']] ?? $w['typ']) ?></span>
        <?php if ($w['opis'] !== ''): ?><br><span class="small text-muted"><?= h($w['opis']) ?></span><?php endif; ?></span>
      <span class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm btn-primary" href="<?= h(route('rodo.report.pdf', $p)) ?>"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> PDF<span class="visually-hidden">: <?= h($nm) ?></span></a>
        <?php if (in_array($w['typ'], RODO_DOCX_TYPES, true)): ?><a class="btn btn-sm btn-outline-primary" href="<?= h(route('rodo.report.docx', $p)) ?>"><i class="bi bi-file-earmark-word" aria-hidden="true"></i> Word<span class="visually-hidden">: <?= h($nm) ?></span></a><?php endif; ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(route('rodo.report', $p)) ?>" target="_blank" rel="noopener"><i class="bi bi-printer" aria-hidden="true"></i> Wydruk<span class="visually-hidden">: <?= h($nm) ?> (nowa karta)</span></a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(route('rodo.template.form', ['id' => (int)$w['id']])) ?>"><i class="bi bi-pencil" aria-hidden="true"></i> Edytuj<span class="visually-hidden">: <?= h($nm) ?></span></a>
        <form method="post" action="<?= h(route('rodo.template.delete', ['id' => (int)$w['id']])) ?>" onsubmit="return confirm('Usunąć wzór „' + this.dataset.n + '”?')" data-n="<?= h($nm) ?>"><?= csrf_field() ?>
          <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash" aria-hidden="true"></i> Usuń<span class="visually-hidden">: <?= h($nm) ?></span></button></form>
      </span>
    </div>
  </div>
<?php endforeach; ?>
</div>
<?php else: ?><p class="text-muted">Brak zapisanych wzorów.</p><?php endif; ?>
<?php include __DIR__ . '/_foot.php'; ?>
