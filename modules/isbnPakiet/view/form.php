<?php
/**
 * modules/isbnPakiet/view/form.php — publiczny formularz pakietu ISBN (Bootstrap 5.3.3).
 * Zmienne: $v (wartości), $errors (klucz => komunikat), $sent (po wysyłce skanu), $sendErr (błąd wysyłki), $sv (wartości wysyłki).
 */
$sv = $sv ?? [];
$val = fn(string $k) => h((string)($v[$k] ?? ''));
$inv = fn(string $k) => isset($errors[$k]) ? ' is-invalid" aria-invalid="true' : '';
$field = function (string $k, string $type = 'text', array $o = []) use ($val, $inv, $errors): string {
    [$label, $req] = IsbnController::FIELDS[$k];
    $desc = trim((isset($o['hint']) ? 'h-' . $k . ' ' : '') . 'e-' . $k);
    $lab = '<label class="form-label fw-semibold" for="f-' . $k . '">' . h($label)
        . ($req ? ' <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span>' : ' <span class="fw-normal text-body-secondary small">(nieobowiązkowe)</span>') . '</label>';
    $attr = ' id="f-' . $k . '" name="' . $k . '"' . ($req ? ' required' : '') . (isset($o['ac']) ? ' autocomplete="' . $o['ac'] . '"' : '') . ' aria-describedby="' . $desc . '"';
    $input = $type === 'textarea'
        ? '<textarea class="form-control' . $inv($k) . '" rows="3" maxlength="600"' . $attr . '>' . $val($k) . '</textarea>'
        : '<input class="form-control' . $inv($k) . '" type="' . $type . '" value="' . $val($k) . '" maxlength="300"' . $attr . (isset($o['im']) ? ' inputmode="' . $o['im'] . '"' : '') . '>';
    return '<div class="mb-3' . (isset($o['wrap']) ? ' ' . $o['wrap'] : '') . '">' . $lab . $input
        . (isset($o['hint']) ? '<div class="form-text" id="h-' . $k . '">' . h($o['hint']) . '</div>' : '')
        . '<div class="invalid-feedback" id="e-' . $k . '">' . h($errors[$k] ?? '') . '</div></div>';
};
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Wniosek o ISBN — pakiet dokumentów · Fundacja FEER</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
.btn-primary{--bs-btn-bg:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0B3FA8;--bs-btn-hover-border-color:#0B3FA8;--bs-btn-active-bg:#093487}   /* #1E6DFF przyciemniony do kontrastu ≥ 4,5:1 */
.bg-primary{background-color:#0F4FD1!important}
a{color:#0F4FD1}
:focus-visible{outline:3px solid #14181f!important;outline-offset:2px}
.step{width:2rem;height:2rem;border-radius:50%;background:#0F4FD1;color:#fff;display:inline-flex;align-items:center;justify-content:center;font-weight:700;margin-right:.5rem}
</style></head><body class="bg-body-tertiary">
<header class="bg-primary text-white py-2 px-3"><b>Fundacja FEER</b> <span class="opacity-75 small">· wniosek o nadanie ISBN</span></header>
<main id="main" class="container py-4" style="max-width:860px">
  <h1 class="h3 mb-1">Pakiet dokumentów w sprawie nadania ISBN</h1>
  <p class="text-body-secondary">Wpisz dane, pobierz PDF, podpisz Część I i II, a potem wgraj skan podpisanych stron w kroku 2. Część III podpisuje Fundacja.</p>

  <?php if ($errors): ?>
    <div class="alert alert-danger" role="alert" id="formErrors" tabindex="-1"><b>Popraw zaznaczone pola:</b>
      <ul class="mb-0"><?php foreach ($errors as $k => $m): ?><li><a href="#f-<?= h($k) ?>" class="alert-link"><?= h(IsbnController::FIELDS[$k][0] ?? $k) ?></a>: <?= h($m) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <form method="post" action="<?= h(route('isbn.pdf')) ?>" class="card mb-4" novalidate>
    <?= Router::csrfField() ?>
    <div class="card-body">
      <h2 class="h5 mb-3"><span class="step" aria-hidden="true">1</span>Dane do dokumentów</h2>

      <fieldset class="mb-2"><legend class="h6 text-body-secondary">Autor/autorka</legend>
        <?= $field('imie_nazwisko', 'text', ['ac' => 'name']) ?>
        <?= $field('adres', 'text', ['ac' => 'street-address', 'hint' => 'Ulica, numer, kod pocztowy, miejscowość.']) ?>
        <div class="row">
          <?= $field('email', 'email', ['ac' => 'email', 'wrap' => 'col-md-6']) ?>
          <?= $field('telefon', 'tel', ['ac' => 'tel', 'wrap' => 'col-md-6']) ?>
        </div>
        <?= $field('miejscowosc', 'text', ['wrap' => 'col-md-6', 'hint' => 'Trafi do nagłówka „…, dnia”. Data to dzień pobrania PDF.']) ?>
      </fieldset>

      <fieldset class="mb-2"><legend class="h6 text-body-secondary">Publikacja</legend>
        <?= $field('tytul') ?>
        <?= $field('podtytul') ?>
        <?= $field('autorzy', 'text', ['hint' => 'Wszyscy autorzy, po przecinku. Puste = tylko Ty.']) ?>
        <div class="row">
          <?= $field('wydanie', 'text', ['wrap' => 'col-md-6']) ?>
          <?= $field('jezyk', 'text', ['wrap' => 'col-md-6']) ?>
          <?= $field('rok', 'text', ['wrap' => 'col-md-6', 'im' => 'numeric']) ?>
          <?= $field('miejsce', 'text', ['wrap' => 'col-md-6']) ?>
        </div>
        <?= $field('postacie', 'textarea', ['hint' => 'Każda w osobnym wierszu, np. „książka drukowana, oprawa miękka”, „e-book PDF”, „e-book EPUB”. Każda dostaje własny ISBN.']) ?>
        <?= $field('dystrybucja', 'text', ['hint' => 'Np. sprzedaż w księgarniach, bezpłatne udostępnianie online.']) ?>
      </fieldset>

      <fieldset class="mb-2"><legend class="h6 text-body-secondary">Prawa do publikacji</legend>
        <?= $field('podstawa') ?>
        <?= $field('zakres') ?>
        <?= $field('wyjatki', 'text', ['hint' => 'Wpisz „brak”, jeśli nie ma takich okoliczności.']) ?>
        <?= $field('cudze', 'text', ['hint' => 'Np. licencja CC BY na zdjęcia, zgoda autora ilustracji. „Nie dotyczy”, jeśli nie korzystasz z cudzych materiałów.']) ?>
        <?= $field('zastrzezenie') ?>
        <?= $field('zalacznik', 'text', ['hint' => 'Dodatkowe dokumenty dołączane do prośby (Część II), np. umowa wydawnicza.']) ?>
      </fieldset>

      <button type="submit" class="btn btn-primary btn-lg"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Pobierz PDF do podpisu</button>
      <p class="small text-body-secondary mt-2 mb-0">Danych z tego formularza nie zapisujemy. PDF powstaje od razu i trafia tylko do Ciebie.</p>
    </div>
  </form>

  <form method="post" action="<?= h(route('isbn.send')) ?>" enctype="multipart/form-data" class="card mb-4" id="wyslij" aria-labelledby="wyslij-h">
    <?= Router::csrfField() ?>
    <div class="card-body">
      <h2 class="h5 mb-3" id="wyslij-h"><span class="step" aria-hidden="true">2</span>Wyślij skan podpisanych dokumentów</h2>
      <?php if ($sent): ?>
        <div class="alert alert-success" role="status" tabindex="-1" id="sentOk"><b>Wysłano.</b> Skan trafił do Fundacji. Odezwiemy się na podany adres e-mail.</div>
      <?php endif; ?>
      <?php if ($sendErr !== ''): ?>
        <div class="alert alert-danger" role="alert" tabindex="-1" id="sendErr"><?= h($sendErr) ?></div>
      <?php endif; ?>
      <div class="row">
        <div class="mb-3 col-md-6"><label class="form-label fw-semibold" for="s-imie">Imię i nazwisko <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span></label>
          <input class="form-control" id="s-imie" name="s_imie" required maxlength="200" autocomplete="name" value="<?= h((string)($sv['s_imie'] ?? '')) ?>"></div>
        <div class="mb-3 col-md-6"><label class="form-label fw-semibold" for="s-email">E-mail <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span></label>
          <input class="form-control" type="email" id="s-email" name="s_email" required maxlength="200" autocomplete="email" value="<?= h((string)($sv['s_email'] ?? '')) ?>"></div>
      </div>
      <div class="mb-3"><label class="form-label fw-semibold" for="s-tytul">Tytuł publikacji <span class="fw-normal text-body-secondary small">(nieobowiązkowe)</span></label>
        <input class="form-control" id="s-tytul" name="s_tytul" maxlength="300" value="<?= h((string)($sv['s_tytul'] ?? '')) ?>"></div>
      <div class="mb-3"><label class="form-label fw-semibold" for="s-skan">Skan lub zdjęcia podpisanych stron <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span></label>
        <input class="form-control" type="file" id="s-skan" name="skan[]" multiple required accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-describedby="h-skan">
        <div class="form-text" id="h-skan">PDF, JPG albo PNG, najwyżej 5 plików i razem do 15 MB.</div></div>
      <div class="mb-3"><label class="form-label fw-semibold" for="s-uwagi">Uwagi <span class="fw-normal text-body-secondary small">(nieobowiązkowe)</span></label>
        <textarea class="form-control" id="s-uwagi" name="s_uwagi" rows="2" maxlength="2000"><?= h((string)($sv['s_uwagi'] ?? '')) ?></textarea></div>
      <div class="d-none" aria-hidden="true"><label for="s-www">Nie wypełniaj</label><input id="s-www" name="s_www" tabindex="-1" autocomplete="off"></div>
      <button type="submit" class="btn btn-primary"><i class="bi bi-send" aria-hidden="true"></i> Wyślij do Fundacji</button>
    </div>
  </form>
</main>
<footer class="container pb-4 small text-body-secondary" style="max-width:860px">Fundacja Edukacji Empatii Rozwoju „FEER” · ul. Zamknięta 10/1.5, 30-554 Kraków</footer>
<script>
(function () {
  var el = document.getElementById('formErrors') || document.getElementById('sendErr') || document.getElementById('sentOk');
  if (el) el.focus();
})();
</script>
</body></html>
