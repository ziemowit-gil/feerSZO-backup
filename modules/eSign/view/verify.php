<?php
/**
 * modules/eSign/view/verify.php — publiczna weryfikacja po numerze (Bootstrap). Zmienne: $code, $env, $signers, $hashCheck, $chainOk.
 * Pokazujemy tylko to, co jest na karcie podpisów (imiona i nazwiska, daty, skróty) — bez pełnych e-maili i telefonów.
 */
require __DIR__ . '/_layout.php';
esignHead('Weryfikacja dokumentu');
$fmt = fn($d) => $d ? date('d.m.Y H:i:s', (int)strtotime((string)$d)) : '—';
?>
<h1 class="h3">Weryfikacja dokumentu</h1>
<form method="get" action="<?= h(route('esign.verify')) ?>" class="card mb-3"><div class="card-body">
  <label class="form-label fw-semibold" for="kod">Numer weryfikacyjny z karty podpisów</label>
  <div class="d-flex flex-wrap gap-2"><input class="form-control" type="text" id="kod" name="kod" value="<?= h($code) ?>" style="max-width:14rem" autocomplete="off" required>
  <button class="btn btn-primary" type="submit">Sprawdź</button></div>
  <?php if ($env): ?>
    <label class="form-label fw-semibold mt-3" for="sha">Skrót SHA-256 Twojego pliku (opcjonalnie)</label>
    <input class="form-control font-monospace" type="text" id="sha" name="sha256" value="<?= h((string)($_GET['sha256'] ?? '')) ?>" aria-describedby="shaHelp">
    <div id="shaHelp" class="form-text">Np. <code>shasum -a 256 plik.pdf</code> (macOS) albo <code>certutil -hashfile plik.pdf SHA256</code> (Windows).</div>
  <?php endif; ?>
</div></form>

<?php if ($code !== '' && !$env): ?>
  <div class="alert alert-danger" role="alert">Nie znaleziono dokumentu o numerze „<?= h($code) ?>”.</div>
<?php elseif ($env): ?>
  <?php if ($hashCheck !== null): ?>
    <div class="alert <?= $hashCheck ? 'alert-success' : 'alert-danger' ?>" role="<?= $hashCheck ? 'status' : 'alert' ?>">
      <?= $hashCheck ? 'Skrót zgadza się z dokumentem zapisanym w systemie.' : 'Skrót NIE zgadza się z żadną wersją tego dokumentu w systemie — plik mógł zostać zmieniony.' ?></div>
  <?php endif; ?>
  <section class="card" aria-labelledby="hE"><div class="card-body">
    <h2 id="hE" class="h5"><?= h($env['title']) ?></h2>
    <p><b>Stan:</b> <?= h(ESign::STATUSES[$env['status']] ?? $env['status']) ?><?= $env['completed_at'] ? ', zakończono ' . h($fmt($env['completed_at'])) : '' ?></p>
    <p class="small mb-1"><b>SHA-256 oryginału:</b> <span class="font-monospace text-break"><?= h($env['original_sha256']) ?></span></p>
    <?php if ($env['final_sha256']): ?><p class="small mb-1"><b>SHA-256 pliku podpisanego:</b> <span class="font-monospace text-break"><?= h($env['final_sha256']) ?></span></p><?php endif; ?>
    <p class="small"><b>Dziennik zdarzeń:</b> <?= $chainOk ? 'spójny (łańcuch skrótów nienaruszony)' : '<span class="text-danger">niespójny — zgłoś to nadawcy</span>' ?></p>
    <ul class="list-group list-group-flush">
      <?php foreach ($signers as $s): ?>
        <li class="list-group-item px-0 d-flex flex-wrap justify-content-between gap-2"><span><?= h($s['name']) ?><?= $s['role_label'] !== '' ? ' <span class="text-body-secondary small">· ' . h($s['role_label']) . '</span>' : '' ?></span>
          <span><?= esignTag((string)$s['status']) ?> <span class="text-body-secondary small"><?= $s['signed_at'] ? h($fmt($s['signed_at'])) . ' · ' . ($s['auth'] === 'sms' ? 'kod SMS' : 'kod e-mail') : '' ?></span></span></li>
      <?php endforeach; ?>
    </ul>
  </div></section>
<?php endif; ?>
<?php esignFoot();
