<?php
/**
 * modules/ti_bbb/view/public/join.php — strona wejścia na zajęcia BBB.
 * Zmienne: $state (form|wait|off|missing|error), $course, $key, $name, $error, $org, $student (kursant z panelu albo null).
 */
$name  = $name ?? '';
$error = $error ?? '';
$student = $student ?? null;
$title = $course ? 'Zajęcia online: ' . $course['name'] : 'Zajęcia online';
$action = route('bbb.join', ['key' => $key]);
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?> — <?= h($org) ?></title>
<style>
  body { margin: 0; font-family: "Segoe UI", system-ui, sans-serif; background: #f4f4f4; color: #1d1d1d; line-height: 1.5; }
  header { background: #1d1d1d; color: #fff; padding: .8rem 1rem; }
  header .org { font-size: .8rem; text-transform: uppercase; letter-spacing: .08em; opacity: .85; }
  main { max-width: 36rem; margin: 2rem auto; padding: 0 1rem; }
  .box { background: #fff; border: 1px solid #c8c8c8; padding: 1.5rem; }
  h1 { font-weight: 400; font-size: 1.6rem; margin: 0 0 1rem; }
  label { display: block; font-weight: 600; margin-bottom: .3rem; }
  input[type=text] { width: 100%; box-sizing: border-box; font-size: 1.05rem; padding: .6rem .7rem; border: 2px solid #767676; }
  input[aria-invalid=true] { border-color: #a20025; }
  .err { color: #a20025; font-weight: 600; margin: .4rem 0 0; }
  .help { color: #4a5563; font-size: .9rem; margin: .4rem 0 0; }
  button { margin-top: 1.2rem; font-size: 1.05rem; font-weight: 600; padding: .7rem 1.6rem; border: 0; background: #1E6DFF; color: #fff; cursor: pointer; }
  button:hover { background: #0050c8; }
  :focus-visible { outline: 3px solid #f0a30a; outline-offset: 2px; }
  .hp { position: absolute; left: -9999px; }
  .note { border-left: 6px solid #f0a30a; padding: .8rem 1rem; background: #fffaf0; }
</style>
</head>
<body>
<header><div class="org"><?= h($org) ?></div><div>Zajęcia online — BigBlueButton</div></header>
<main id="tresc">
<div class="box">
  <h1><?= h($title) ?></h1>
<?php if ($state === 'missing'): ?>
  <p>Ten link do zajęć jest nieaktualny albo niepełny. Otwórz zajęcia z panelu kursanta albo poproś prowadzącego o nowy link.</p>
<?php elseif ($state === 'off'): ?>
  <p>Zajęcia na platformie BigBlueButton są chwilowo niedostępne. Skontaktuj się z prowadzącym.</p>
<?php elseif ($state === 'error'): ?>
  <div class="note" role="alert"><p>Nie udało się połączyć z serwerem zajęć. Spróbuj ponownie za chwilę.</p></div>
  <form method="post" action="<?= h($action) ?>"><?= Router::csrfField() ?>
    <input type="hidden" name="name" value="<?= h($name) ?>">
    <button type="submit">Spróbuj ponownie</button>
  </form>
<?php elseif ($state === 'wait'): ?>
  <div class="note" role="status"><p><strong>Prowadzący jeszcze nie rozpoczął zajęć.</strong> Poczekaj chwilę i kliknij „Spróbuj ponownie”.</p></div>
  <form method="post" action="<?= h($action) ?>"><?= Router::csrfField() ?>
    <input type="hidden" name="name" value="<?= h($name) ?>">
    <button type="submit">Spróbuj ponownie</button>
  </form>
<?php else: ?>
  <p>Zajęcia otworzą się w przeglądarce, bez instalowania programu. Przeglądarka zapyta o dostęp do mikrofonu i kamery, zezwól na niego.</p>
  <?php if ($student): ?><p class="help">Jesteś zalogowany w panelu kursanta. Obecność na zajęciach zapisze się na Twoim koncie.</p><?php endif; ?>
  <form method="post" action="<?= h($action) ?>" novalidate><?= Router::csrfField() ?>
    <div class="hp" aria-hidden="true"><label>Nie wypełniaj <input type="text" name="www" tabindex="-1" autocomplete="off"></label></div>
    <label for="bbb-name">Imię i nazwisko</label>
    <input type="text" id="bbb-name" name="name" value="<?= h($name) ?>" autocomplete="name" required maxlength="80"
           aria-describedby="bbb-name-help<?= $error !== '' ? ' bbb-name-err' : '' ?>"<?= $error !== '' ? ' aria-invalid="true" autofocus' : '' ?>>
    <p class="help" id="bbb-name-help">Tak zobaczą Cię prowadzący i inni uczestnicy.</p>
    <?php if ($error !== ''): ?><p class="err" id="bbb-name-err"><?= h($error) ?></p><?php endif; ?>
    <button type="submit">Dołącz</button>
  </form>
<?php endif; ?>
</div>
</main>
</body>
</html>
