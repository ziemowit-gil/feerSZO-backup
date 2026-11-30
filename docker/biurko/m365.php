<?php
/**
 * docker/biurko/m365.php — konto Microsoft 365 (Office) z biurka: stan konta oraz ustawienie (aktywacja) albo reset hasła
 * (polecenie 2026-11-30: „to ma działać głównie z pozycji biurka”). Logika i sprawdzenia są w SZO:
 * api/internal/biurko_m365.php → modules/nowe_haslo (NoweHaslo::change 'm365'). Biurko przekazuje token logowania osoby,
 * a SZO sam sprawdza w Logto, kim ona jest. W Microsoft 365 Fundacji są aplikacje Office, poczty tam NIE ma.
 * Zapasowo: SZO /nowehaslo (także bez logowania, z kodem SMS).
 */
require __DIR__ . '/lib.php';
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$me = me();
if (!$me) { header('Location: login.php?wroc=m365', true, 303); exit; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = b64url(random_bytes(24));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['m365_flash'] = ['err', 'Formularz wygasł. Spróbuj jeszcze raz.'];
    } else {
        [$http, $r] = szo_m365('change', ['mode' => (string)($_POST['mode'] ?? ''), 'password' => (string)($_POST['password'] ?? ''),
                                          'password2' => (string)($_POST['password2'] ?? '')]);
        $_SESSION['m365_flash'] = !empty($r['ok']) ? ['ok', (string)$r['msg']]
            : ['err', $http === 401 ? 'Dla bezpieczeństwa zaloguj się jeszcze raz i powtórz zmianę.'
                    : (string)($r['error'] ?? 'Nie udało się zmienić hasła. Spróbuj za kilka minut albo napisz do Helpdesku IT.')];
    }
    header('Location: m365.php', true, 303);
    exit;
}

$flash = $_SESSION['m365_flash'] ?? null;
unset($_SESSION['m365_flash']);
[$http, $st] = szo_m365('status');
$relogin = $http === 401;
$noLink = $http === 403;
$ready = $http === 200 && !empty($st['ok']) && ($st['error'] ?? '') === '';
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Microsoft 365 · Biurko FEER</title>
<link rel="stylesheet" href="style.css?v=4">
</head>
<body>
<a class="skip" href="#tresc">Przejdź do treści</a>
<main>
  <header>
    <div class="topbar">
      <a href="./" class="logo-link"><img src="feer-logo-white.png" alt="Biurko FEER, strona główna" width="171" height="56"></a>
      <div class="top-actions">
        <a class="a11y-btn" href="./">Wróć do biurka</a>
        <a class="a11y-btn" href="logout.php">Wyloguj</a>
        <button type="button" class="a11y-btn" id="a11y-toggle" aria-expanded="false" aria-controls="a11y">Ułatwienia dostępu</button>
      </div>
    </div>
    <?php include __DIR__ . '/a11y.html'; ?>
    <h1>Microsoft 365 (Office)</h1>
    <p class="lead">Ustaw albo zresetuj hasło do konta Microsoft 365 Fundacji. Wyłączone konto włączymy, jeśli Twoja umowa trwa.</p>
  </header>

  <div id="tresc" tabindex="-1">
  <?php if ($flash): ?>
    <p class="<?= $flash[0] === 'ok' ? 'ok-msg' : 'alert' ?>" role="<?= $flash[0] === 'ok' ? 'status' : 'alert' ?>"><?= h($flash[1]) ?></p>
  <?php endif; ?>

  <section class="panel m365" aria-labelledby="h-m365">
    <div class="imp" role="note"><strong>Ważne:</strong> w Microsoft 365 Fundacji są Word, Excel, PowerPoint, Teams i OneDrive. <strong>Poczty tam nie ma.</strong>
      Poczta @feer.org.pl działa na <a href="https://poczta.feer.org.pl/">poczta.feer.org.pl</a> i ma osobne hasło.</div>
    <h2 id="h-m365">Twoje konto</h2>

    <?php if ($relogin): ?>
      <p>Dla bezpieczeństwa przed zmianą hasła zaloguj się jeszcze raz. Zajmie to chwilę.</p>
      <a class="btn" href="login.php?wroc=m365">Zaloguj się ponownie</a>
    <?php elseif ($noLink): ?>
      <p class="alert" role="alert">Biurko nie ma jeszcze połączenia z SZO. Hasło ustawisz na stronie <a href="<?= h(SZO_URL) ?>/nowehaslo">Nowe hasło</a> w SZO.</p>
    <?php elseif (!$ready): ?>
      <p class="alert" role="alert"><?= h((string)($st['error'] ?? '') !== '' ? (string)$st['error'] : 'Nie udało się sprawdzić konta. Spróbuj za kilka minut.') ?></p>
    <?php else: ?>
      <dl>
        <dt>Login</dt><dd><?= h((string)$st['login']) ?></dd>
        <dt>Stan</dt><dd><?= !empty($st['enabled']) ? 'aktywne'
            : (!empty($st['canActivate']) ? 'wyłączone, włączymy je razem z ustawieniem hasła' : 'wyłączone') ?></dd>
        <?php if (isset($st['licensed']) && !$st['licensed']): ?><dt>Licencja</dt><dd>brak, aplikacje Office jeszcze nie zadziałają. Napisz do Helpdesku IT.</dd><?php endif; ?>
      </dl>

      <?php if (!empty($st['enabled']) || !empty($st['canActivate'])): ?>
      <form method="post" action="m365.php" id="m365f" novalidate>
        <input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>">
        <input type="text" name="username" value="<?= h((string)$st['login']) ?>" autocomplete="username" hidden>
        <fieldset>
          <legend>Jakie ma być nowe hasło?</legend>
          <label class="opt"><input type="radio" name="mode" value="own" checked> <span>Ustawię własne</span></label>
          <label class="opt"><input type="radio" name="mode" value="random"<?= empty($st['phone']) ? ' disabled' : '' ?>>
            <span>Wyślij mi losowe SMS-em<?= empty($st['phone']) ? ' (nie mamy Twojego numeru komórkowego)' : '' ?></span></label>
        </fieldset>
        <div id="own">
          <label class="fld" for="pw">Nowe hasło</label>
          <input id="pw" name="password" type="password" autocomplete="new-password" maxlength="64" aria-describedby="pw-help">
          <p class="muted" id="pw-help">Co najmniej 12 znaków, małe i wielkie litery oraz cyfra. Bez imienia, nazwiska i loginu.
            Musi być inne niż hasło do poczty i hasło logowania jednokrotnego.</p>
          <label class="fld" for="pw2">Powtórz nowe hasło</label>
          <input id="pw2" name="password2" type="password" autocomplete="new-password" maxlength="64">
          <label class="opt" style="margin-top:10px"><input type="checkbox" id="show"> <span>Pokaż hasło</span></label>
        </div>
        <button type="submit" class="btn"><?= !empty($st['enabled']) ? 'Ustaw nowe hasło' : 'Włącz konto i ustaw hasło' ?></button>
      </form>
      <p class="muted">Po zmianie dostaniesz SMS i e-mail z potwierdzeniem. Logujesz się na <a href="https://www.office.com/">office.com</a> loginem powyżej.</p>
      <?php endif; ?>
    <?php endif; ?>
    <p class="muted">Nie działa? Hasło ustawisz też na stronie <a href="<?= h(SZO_URL) ?>/nowehaslo">Nowe hasło</a> w SZO albo napisz do <a href="<?= h(SZO_URL) ?>/helpdesk/new.php">Helpdesku IT</a>. Nikt z Fundacji nie poprosi Cię o hasło.</p>
  </section>
  </div>

  <footer>Fundacja FEER · <a href="./">Biurko</a></footer>
</main>
<script src="a11y.js?v=1"></script>
<script>
(function () {
  var f = document.getElementById('m365f'); if (!f) return;
  var own = document.getElementById('own');
  function sync() { var r = f.querySelector('input[name=mode]:checked'); own.hidden = r && r.value === 'random'; }
  f.querySelectorAll('input[name=mode]').forEach(function (r) { r.addEventListener('change', sync); }); sync();
  document.getElementById('show').addEventListener('change', function (e) {
    ['pw', 'pw2'].forEach(function (id) { document.getElementById(id).type = e.target.checked ? 'text' : 'password'; });
  });
  f.addEventListener('submit', function () { var b = f.querySelector('button[type=submit]'); setTimeout(function () { b.disabled = true; b.textContent = 'Chwileczkę…'; }, 0); });
})();
</script>
</body>
</html>
