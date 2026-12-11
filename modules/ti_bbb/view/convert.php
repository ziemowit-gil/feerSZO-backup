<?php
/**
 * modules/ti_bbb/view/convert.php — podgląd konwersji Zoom ↔ BBB (lekcja albo grupa) z potwierdzeniem.
 * Zmienne: $plan, $rcpts, $samples, $back, $formAction, $actor.
 */
$c = $plan['course'];
$to = $plan['target'];
$isGroup = $plan['scope'] === 'group';
$title = ($isGroup ? 'Platforma zajęć grupy' : 'Platforma lekcji') . ': ' . TiBbb::platformLabel($to);
$fmt = fn(array $s) => ($s['lesson_date'] ? date('d.m.Y', strtotime((string)$s['lesson_date'])) : '—') . ', ' . substr((string)$s['time_from'], 0, 5) . '–' . substr((string)$s['time_to'], 0, 5);
$roleLabel = ['kursant' => 'kursant', 'opiekun' => 'opiekun', 'prowadzacy' => 'prowadzący'];
$other = $to === 'bbb' ? 'zoom' : 'bbb';
include __DIR__ . '/_head.php';
?>
<p class="mb-1"><a href="<?= h($back) ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Wróć</a></p>
<h1 class="h3 mb-1"><?= h($title) ?></h1>
<p class="text-body-secondary mb-3">Grupa: <strong><?= h($c['name']) ?></strong>
  <?php if ($isGroup): ?> · obecna platforma grupy: <strong><?= h(TiBbb::platformLabel((string)($c['online_platform'] ?: 'zoom'))) ?></strong><?php endif; ?></p>

<?php if ($plan['error'] !== ''): ?>
  <div class="alert alert-danger" role="alert"><?= h($plan['error']) ?></div>
  <?php include __DIR__ . '/_foot.php'; return; ?>
<?php endif; ?>

<?php if ($isGroup): ?>
<p><a class="btn btn-sm btn-outline-secondary" href="<?= h(route('bbb.group', ['id' => (int)$c['id']]) . '&na=' . $other) ?>">Pokaż przejście na <?= h(TiBbb::platformLabel($other)) ?></a></p>
<?php endif; ?>

<section class="card mb-3" aria-labelledby="h-zm">
  <div class="card-body">
    <h2 class="h5" id="h-zm">Co się zmieni</h2>
    <ul class="mb-2">
      <?php if ($isGroup): ?><li>Platforma grupy: <?= h(TiBbb::platformLabel((string)($c['online_platform'] ?: 'zoom'))) ?> → <strong><?= h(TiBbb::platformLabel($to)) ?></strong>; stały link grupy zmieni się na nowy.</li><?php endif; ?>
      <li>Nowy link: <?php if ($plan['newLink'] !== ''): ?><span class="font-monospace text-break"><?= h($plan['newLink']) ?></span>
        <?php elseif ($plan['zoomGenerate']): ?>zostanie wygenerowany w Zoomie po potwierdzeniu
        <?php else: ?>stały pokój BBB grupy zostanie utworzony po potwierdzeniu<?php endif; ?></li>
      <?php if ($to === 'bbb'): ?><li>Prowadzący otwiera pokój z panelu dydaktyka jako moderator, kursanci wchodzą z linku przy lekcji.</li><?php endif; ?>
    </ul>
    <?php if ($plan['changes']): ?>
    <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <caption class="visually-hidden">Zajęcia, które zmienią platformę</caption>
      <thead><tr><th scope="col">Termin</th><th scope="col">Temat</th><th scope="col">Było</th><th scope="col">Będzie</th></tr></thead>
      <tbody>
      <?php foreach ($plan['changes'] as $ch): ?>
        <tr><td><?= h($fmt($ch['s'])) ?></td><td><?= h((string)($ch['s']['topic'] ?? '')) ?></td>
            <td><?= h(TiBbb::platformLabel($ch['from'])) ?></td>
            <td><strong><?= h(TiBbb::platformLabel($to)) ?></strong><?= !empty($ch['restored']) ? ' <span class="small text-body-secondary">(wraca poprzedni link Zoom tej lekcji)</span>' : '' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php else: ?>
    <p class="mb-0"><?= $isGroup ? 'Grupa nie ma przyszłych zajęć online do przeniesienia — zmieni się tylko platforma i link grupy.' : 'Tej lekcji nie da się przenieść.' ?></p>
    <?php endif; ?>
  </div>
</section>

<?php if ($plan['skipped']): ?>
<section class="card mb-3 border-warning" aria-labelledby="h-pom">
  <div class="card-body">
    <h2 class="h5" id="h-pom"><i class="bi bi-exclamation-triangle me-1 text-warning" aria-hidden="true"></i>Pominięte (<?= count($plan['skipped']) ?>)</h2>
    <ul class="mb-0"><?php foreach ($plan['skipped'] as $sk): ?><li><?= h($fmt($sk['s'])) ?>: <?= h($sk['reason']) ?></li><?php endforeach; ?></ul>
  </div>
</section>
<?php endif; ?>

<?php if ($plan['changes'] || $isGroup): ?>
<section class="card mb-3" aria-labelledby="h-adr">
  <div class="card-body">
    <h2 class="h5" id="h-adr">Powiadomienia e-mail (<?= count($rcpts) ?>)</h2>
    <?php if ($rcpts): ?>
    <p class="small text-body-secondary">Każda osoba dostaje osobny e-mail.</p>
    <ul class="small"><?php foreach ($rcpts as $r): ?><li><?= h($r['name'] ?: $r['email']) ?> &lt;<?= h($r['email']) ?>&gt; — <?= h($roleLabel[$r['role']] ?? $r['role']) ?><?= $r['student'] !== '' ? ' (' . h($r['student']) . ')' : '' ?></li><?php endforeach; ?></ul>
    <?php else: ?><p class="mb-0">Brak adresatów z poprawnym e-mailem.</p><?php endif; ?>
    <?php foreach ($samples as $role => $m): ?>
      <details class="mt-2"><summary>Podgląd e-maila: <?= h($roleLabel[$role] ?? $role) ?></summary>
        <div class="border p-3 mt-2 bg-white"><p class="fw-semibold mb-2">Temat: <?= h($m['subject']) ?></p><?= $m['html'] ?></div>
      </details>
    <?php endforeach; ?>
  </div>
</section>

<form method="post" action="<?= h($formAction) ?>" class="card mb-3" novalidate>
  <div class="card-body">
    <?= Router::csrfField() ?>
    <input type="hidden" name="na" value="<?= h($to) ?>">
    <fieldset>
      <legend class="h5">Potwierdzenie</legend>
      <div class="form-check mb-2">
        <input class="form-check-input" type="checkbox" id="cv-notify" name="notify" value="1"<?= ($plan['changes'] && $rcpts) ? ' checked' : '' ?>>
        <label class="form-check-label" for="cv-notify">Wyślij powiadomienia e-mail do osób z listy</label>
      </div>
      <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" id="cv-confirm" name="confirm" value="1" required aria-required="true">
        <label class="form-check-label" for="cv-confirm">Potwierdzam przeniesienie <?= $isGroup ? 'grupy i ' . count($plan['changes']) . ' przyszłych zajęć' : 'tej lekcji' ?> na <?= h(TiBbb::platformLabel($to)) ?></label>
      </div>
    </fieldset>
    <button type="submit" class="btn btn-primary">Zmień platformę</button>
    <a class="btn btn-link" href="<?= h($back) ?>">Anuluj</a>
  </div>
</form>
<?php endif; ?>
<?php include __DIR__ . '/_foot.php'; ?>
