<?php
/**
 * modules/eSign/view/correct.php — formularz „Koryguj” (Bootstrap). $mode 'public' (podpisujący, oprawa _layout) albo 'panel' (SZO).
 * Zmienne: $env, $c (dostawca: class, title, row), $fields, $v, $errors (klucz => komunikat), $error, $action, $back, $signed.
 */
if ($mode === 'public') { require __DIR__ . '/_layout.php'; esignHead('Korekta danych'); }
else { $PAGE_TITLE = 'Korekta danych'; include dirname(__DIR__, 3) . '/includes/header.php'; echo '<div class="container-fluid py-3" style="max-width:860px">'; }
$val = fn(string $k) => h((string)($v[$k] ?? ''));
?>
<p class="mb-2"><a href="<?= h($back) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wróć do dokumentu</a></p>
<h1 class="h4 mb-1">Koryguj: <?= h(mb_strtolower($c['title'])) ?></h1>
<p class="text-body-secondary small mb-3"><?= h($env['title']) ?> · nr <?= h($env['public_code']) ?></p>

<div class="alert alert-warning" role="note">
  Po zapisaniu powstanie nowa wersja dokumentu. <?= $signed ? '<b>Złożone już podpisy stracą ważność</b> i ' : '' ?>wszystkie osoby podpiszą dokument od nowa, a zaproszenia wyślemy ponownie. Korekta trafi do historii dokumentu z Twoim imieniem i datą.
</div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif; ?>
<?php if ($errors): ?>
  <div class="alert alert-danger" role="alert" id="cErr" tabindex="-1"><b>Popraw zaznaczone pola:</b>
    <ul class="mb-0"><?php foreach ($errors as $k => $m): ?><li><a class="alert-link" href="#c-<?= h($k) ?>"><?= h($fields[$k]['label'] ?? $k) ?></a>: <?= h($m) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" action="<?= h($action) ?>" class="card" novalidate><div class="card-body">
  <?= Router::csrfField() ?>
  <?php foreach ($fields as $k => $f): $id = 'c-' . $k; $bad = isset($errors[$k]); $desc = trim(($f['hint'] !== '' ? $id . '-h ' : '') . $id . '-e'); ?>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="<?= h($id) ?>"><?= h($f['label']) ?></label>
      <?php if ($f['type'] === 'textarea'): ?>
        <textarea class="form-control<?= $bad ? ' is-invalid' : '' ?>" id="<?= h($id) ?>" name="v[<?= h($k) ?>]" rows="2" aria-describedby="<?= h($desc) ?>"<?= $bad ? ' aria-invalid="true"' : '' ?>><?= $val($k) ?></textarea>
      <?php else: ?>
        <input class="form-control<?= $bad ? ' is-invalid' : '' ?>" id="<?= h($id) ?>" name="v[<?= h($k) ?>]" type="<?= $f['type'] === 'date' ? 'date' : 'text' ?>" value="<?= $val($k) ?>"
               maxlength="500" aria-describedby="<?= h($desc) ?>"<?= $bad ? ' aria-invalid="true"' : '' ?><?= $k === 'strona_pesel' ? ' inputmode="numeric"' : '' ?>>
      <?php endif; ?>
      <?php if ($f['hint'] !== ''): ?><div class="form-text" id="<?= h($id) ?>-h"><?= h($f['hint']) ?></div><?php endif; ?>
      <div class="invalid-feedback" id="<?= h($id) ?>-e"><?= h($errors[$k] ?? '') ?></div>
    </div>
  <?php endforeach; ?>
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Zapisz korektę</button>
    <a class="btn btn-outline-secondary" href="<?= h($back) ?>">Anuluj</a>
  </div>
</div></form>
<script>(function () { var e = document.getElementById('cErr'); if (e) e.focus(); })();</script>
<?php
if ($mode === 'public') esignFoot();
else { echo '</div>'; include_once __DIR__ . '/_busy.php'; include dirname(__DIR__, 3) . '/includes/footer.php'; }
