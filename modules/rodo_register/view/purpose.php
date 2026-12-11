<?php
/** Pytanie o przeznaczenie dokumentu przed wydrukiem / pobraniem. Zmienne: $tytul, $format, $urls ['ezd' => url, 'wew' => url]. */
$PAGE_TITLE = 'Przeznaczenie dokumentu'; $active = 'rodo.reports';
include __DIR__ . '/_head.php';
?>
<div style="max-width:44rem">
  <h2 class="h5 mb-1">Do czego jest ten dokument?</h2>
  <p class="text-muted mb-3"><?= h($tytul) ?> · <?= h($format) ?></p>
  <div class="d-grid gap-2">
    <a class="btn btn-primary text-start p-3" href="<?= h($urls['ezd']) ?>">
      <i class="bi bi-qr-code me-2" aria-hidden="true"></i><strong>Dokument do EZD</strong><br>
      <span class="small">Z kodem QR i kodem kreskowym, z numerem w rejestrze dokumentów</span>
    </a>
    <a class="btn btn-outline-secondary text-start p-3" href="<?= h($urls['wew']) ?>">
      <i class="bi bi-file-earmark me-2" aria-hidden="true"></i><strong>Do użytku wewnętrznego</strong><br>
      <span class="small">Bez kodów i bez wpisu w rejestrze dokumentów</span>
    </a>
  </div>
  <p class="mt-3"><a href="<?= h(route('rodo.reports')) ?>">Wróć do raportów</a></p>
</div>
<?php include __DIR__ . '/_foot.php'; ?>
