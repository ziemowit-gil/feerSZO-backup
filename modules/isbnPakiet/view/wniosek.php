<?php
/**
 * modules/isbnPakiet/view/wniosek.php — prywatna strona wnioskodawcy (/isbn/wniosek/{token}): status, numery, historia, wiadomości.
 * Zmienne: $w (wniosek albo null), $history, $messages, $flash.
 */
$pageTitle = $w ? 'Wniosek ' . $w['nr'] : 'Nie znaleziono wniosku';
include __DIR__ . '/_publicHead.php';
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
?>
<?php if (!$w): ?>
  <h1 class="h3">Nie znaleziono wniosku</h1>
  <p>Link jest nieprawidłowy albo niepełny. Otwórz go jeszcze raz z e-maila od Fundacji albo napisz na <?= h(IsbnController::TO) ?>.</p>
<?php else: $st = (string)$w['status']; $rej = $st === 'odrzucony'; ?>
  <h1 class="h3 mb-1">Twój wniosek o ISBN</h1>
  <p class="text-body-secondary mb-3"><?= $w['tytul'] !== '' ? '„' . h($w['tytul']) . '” · ' : '' ?><?= h($w['autor']) ?></p>

  <?php if ($flash): ?><div class="alert alert-<?= h($flash[0]) ?>" role="<?= $flash[0] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash[1]) ?></div><?php endif; ?>

  <section class="card mb-3" id="status" aria-labelledby="st-h"><div class="card-body">
    <h2 class="h5" id="st-h">Status: <?= IsbnCase::badge($st) ?></h2>
    <p class="mb-3"><?= h(IsbnCase::STATUSES[$st][2] ?? '') ?></p>
    <ol class="isbn-steps mb-3" aria-label="Etapy wniosku">
      <?php $path = $rej ? ['nowy', 'weryfikacja', 'odrzucony'] : ['nowy', 'weryfikacja', 'nadano_isbn', 'zakonczone']; $pos = array_search($st, $path, true);
      foreach ($path as $i => $s): $cls = $i === $pos ? ($rej && $s === 'odrzucony' ? 'bad' : 'on') : ($i < $pos ? 'done' : ''); ?>
        <li class="<?= $cls ?>"<?= $i === $pos ? ' aria-current="step"' : '' ?>><?= h(IsbnCase::label($s)) ?></li>
      <?php endforeach; ?>
    </ol>
    <?php if (trim((string)$w['isbn_numery']) !== ''): ?>
      <div class="alert alert-success mb-3"><b>Nadane numery ISBN:</b><br><span class="font-monospace fs-5" style="white-space:pre-wrap"><?= h($w['isbn_numery']) ?></span></div>
    <?php endif; ?>
    <dl class="row small mb-0">
      <dt class="col-sm-4 fw-normal text-body-secondary">Numer sprawy w EZD</dt><dd class="col-sm-8 font-monospace"><?= h($w['ezd_znak'] ?: '—') ?></dd>
      <dt class="col-sm-4 fw-normal text-body-secondary">Numer w Rejestrze wniosków</dt><dd class="col-sm-8 font-monospace"><?= h($w['nr']) ?></dd>
      <dt class="col-sm-4 fw-normal text-body-secondary">Numer KRO</dt><dd class="col-sm-8 font-monospace"><?= h($w['kro']) ?></dd>
      <dt class="col-sm-4 fw-normal text-body-secondary">Złożono</dt><dd class="col-sm-8"><?= h($fmt($w['created_at'])) ?></dd>
    </dl>
    <?php if (IsbnUpz::path($w)): ?><a class="btn btn-outline-primary btn-sm mt-3" href="<?= h(route('isbn.applicant.upz', ['token' => $w['token']])) ?>"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> Pobierz potwierdzenie złożenia (UPZ)</a><?php endif; ?>
  </div></section>

  <?php $me = 'wnioskodawca'; $action = route('isbn.applicant.msg', ['token' => $w['token']]); $closed = $st === 'zakonczone'; include __DIR__ . '/_messages.php'; ?>

  <section class="card mb-3" aria-labelledby="hist-h"><div class="card-body">
    <h2 class="h6" id="hist-h">Historia</h2>
    <ol class="small mb-0">
      <?php foreach ($history as $h): ?>
        <li><time datetime="<?= h((string)$h['created_at']) ?>"><?= h($fmt($h['created_at'])) ?></time> — <b><?= h(IsbnCase::label((string)$h['status'])) ?></b><?= $h['uwaga'] !== '' ? ': ' . h($h['uwaga']) : '' ?></li>
      <?php endforeach; ?>
    </ol>
  </div></section>

  <div class="alert alert-warning small" role="note"><b><i class="bi bi-envelope-paper" aria-hidden="true"></i> Oryginały pocztą:</b> <?= implode(', ', array_map('h', IsbnController::POST_ADDRESS)) ?>.</div>
  <p class="small text-body-secondary">Ten link jest prywatny. Nie przekazuj go innym osobom.</p>
<?php endif; ?>
</main></body></html>
