<?php
require __DIR__ . '/lib.php';
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$me = me();
$d = $me ? szo_data($me) : [];
$p = $d['profile'] ?? [];
$first = trim((string)($p['first_name'] ?? '')) ?: trim(explode(' ', (string)($p['name'] ?? $me['name'] ?? ''))[0] ?? '');
$err = (string)($_GET['blad'] ?? '');
$hour = (int)date('G');
$hello = $hour < 5 ? 'Dobry wieczór' : ($hour < 18 ? 'Dzień dobry' : 'Dobry wieczór');
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Biurko FEER</title>
<meta name="description" content="Miejsce startowe Fundacji FEER: aplikacje z logowaniem jednokrotnym, komunikaty i zadania z SZO.">
<link rel="stylesheet" href="style.css?v=6">
</head>
<body>
<a class="skip" href="#tresc">Przejdź do treści</a>
<main>
  <header>
    <div class="topbar">
      <img src="feer-logo-white.png" alt="Fundacja FEER" width="171" height="56">
      <div class="top-actions">
        <?php if ($me && !empty($d['heads'])):
          $gold = (bool)preg_match('/prezes/iu', (string)($p['job_title'] ?? ''))
               || (bool)array_filter($d['heads'], fn($u) => strtoupper((string)$u['code']) === 'ZAR' || preg_match('/zarz[aą]d/iu', (string)$u['name'])); ?>
          <p class="head-badge<?= $gold ? ' gold' : '' ?>">Masz uprawnienia kierownika w:
            <?php foreach (array_values($d['heads']) as $i => $u): ?><?= $i ? ', ' : ' ' ?><a href="struktura.php?jednostka=<?= (int)$u['id'] ?>"><?= h($u['name']) ?></a><?php endforeach; ?>
          </p>
        <?php endif; ?>
        <?php if ($me): ?><a class="a11y-btn" href="logout.php">Wyloguj</a><?php endif; ?>
        <button type="button" class="a11y-btn" id="a11y-toggle" aria-expanded="false" aria-controls="a11y">Ułatwienia dostępu</button>
      </div>
    </div>
    <?php include __DIR__ . '/a11y.html'; ?>
    <?php if ($me): ?>
      <h1><?= h($hello) ?><?= $first !== '' ? ', ' . h($first) : '' ?>!</h1>
      <p class="lead">
        <?php if ($p): ?>
          <?= h($p['name'] ?? '') ?><?= ($p['job_title'] ?? '') !== '' ? ' · ' . h($p['job_title']) : '' ?><?= ($p['unit'] ?? '') !== '' ? ' · ' . h($p['unit']) : '' ?>
        <?php else: ?>
          Zalogowano jako <?= h($me['email']) ?>. Nie znaleźliśmy Twojego konta w SZO, więc komunikaty i zadania się nie pokażą.
        <?php endif; ?>
      </p>
    <?php else: ?>
      <h1>Biurko FEER</h1>
      <p class="lead">Od 1 grudnia 2026 r. tu zaczynasz pracę w Fundacji. Jednym loginem i hasłem wejdziesz do większości aplikacji, a po zalogowaniu zobaczysz swoje komunikaty, zadania i zespoły z SZO.</p>
    <?php endif; ?>
  </header>

  <div id="tresc" tabindex="-1">
  <?php if ($err !== ''): ?><p class="alert" role="alert"><?= h($err) ?></p><?php endif; ?>
  <?php if ($me) { $prof = $p; include __DIR__ . '/profileNotice.php'; } ?>

  <div class="desk">
  <aside class="desk-side" aria-label="<?= $me ? 'Moje sprawy' : 'Logowanie' ?>">
  <?php if (!$me): ?>
    <section class="panel login" aria-labelledby="h-login">
      <h2 id="h-login">Zaloguj się</h2>
      <?php if (sso_ready()): ?>
        <a class="btn" href="login.php">Zaloguj się przez logowanie jednokrotne FEER</a>
      <?php else: ?>
        <p>Logowanie uruchomimy 1 grudnia. Do tego czasu aplikacje poniżej działają jak dotąd.</p>
      <?php endif; ?>
      <p class="muted">Login to Twój adres e-mail w Fundacji. Hasło zmienisz w SZO na stronie <a href="<?= h(SZO_URL) ?>/nowehaslo">Nowe hasło</a>.</p>
    </section>
  <?php else: ?>
      <section class="panel" aria-labelledby="h-kom">
        <h2 id="h-kom">Komunikaty<?= !empty($d['unread']) ? ' <span class="badge">' . (int)$d['unread'] . ' nowe</span>' : '' ?></h2>
        <?php if (empty($d['items'])): ?><p class="muted">Brak komunikatów.</p><?php else: ?>
          <ul class="list"><?php foreach ($d['items'] as $a): ?>
            <li><a href="<?= h($a['url']) ?>"><?= empty($a['read']) ? '<strong>' . h($a['title']) . '</strong>' : h($a['title']) ?></a>
              <span class="muted"><?= h($a['date']) ?> · <?= h($a['kategoria']) ?></span></li>
          <?php endforeach; ?></ul>
        <?php endif; ?>
        <a class="more" href="<?= h($d['all_url'] ?? SZO_URL . '/komunikaty/index.php') ?>">Wszystkie komunikaty</a>
      </section>
      <section class="panel" aria-labelledby="h-zad">
        <h2 id="h-zad">Moje zadania<?= !empty($d['tasks_total']) ? ' <span class="badge">' . (int)$d['tasks_total'] . '</span>' : '' ?></h2>
        <?php if (empty($d['tasks'])): ?><p class="muted">Nie masz otwartych zadań.</p><?php else: ?>
          <ul class="list"><?php foreach ($d['tasks'] as $t): ?>
            <li><a href="<?= h($t['url']) ?>"><?= h($t['title']) ?></a>
              <span class="muted"><?= h($t['ws']) ?><?= $t['due'] !== '' ? ' · termin ' . h($t['due']) : '' ?><?= !empty($t['overdue']) ? ' · <span class="late">po terminie</span>' : '' ?></span></li>
          <?php endforeach; ?></ul>
        <?php endif; ?>
        <a class="more" href="<?= h($d['tasks_url'] ?? SZO_URL . '/tasks/moje.php') ?>">Wszystkie zadania</a>
      </section>
      <section class="panel" aria-labelledby="h-zes">
        <h2 id="h-zes">Moje zespoły</h2>
        <?php if (empty($d['teams'])): ?><p class="muted">Nie należysz do żadnego zespołu.</p><?php else: ?>
          <ul class="list"><?php foreach ($d['teams'] as $t): ?>
            <li><a href="<?= h($t['url']) ?>"><?= h($t['name']) ?></a>
              <span class="muted"><?= h($t['unit']) ?><?= $t['unit'] !== '' ? ' · ' : '' ?><?= (int)$t['members'] ?> os.</span></li>
          <?php endforeach; ?></ul>
        <?php endif; ?>
        <a class="more" href="struktura.php">Struktura i zespoły</a>
      </section>
  <?php endif; ?>
  </aside>

  <div class="desk-main">
    <?php [$szoName, $szoUrl, $szoDesc] = szo_main(); ?>
    <section class="szo" aria-labelledby="h-szo">
      <div>
        <span class="tag">Główny system</span>
        <h2 id="h-szo"><?= h($szoName) ?></h2>
        <p><?= h($szoDesc) ?></p>
      </div>
      <a class="btn btn-szo" href="<?= h($szoUrl) ?>">Przejdź do SZO</a>
    </section>

    <div class="apps-bar">
      <h2 class="apps-title">Aplikacje wspomagające</h2>
      <button type="button" class="a11y-btn" id="tiles-compact" aria-pressed="false" hidden>Mniejsze kafle</button>
    </div>
    <?php foreach (apps() as $group => $list): ?>
      <section class="apps" aria-labelledby="g-<?= md5($group) ?>">
        <h3 id="g-<?= md5($group) ?>"><?= h($group) ?></h3>
        <ul class="grid">
          <?php foreach ($list as $app): [$name, $url, $desc, $color, $sso] = $app; $extra = $app[5] ?? null; ?>
            <li class="app<?= $extra ? ' has-extra' : '' ?>" style="--c: <?= h($color) ?>">
              <a href="<?= h($url) ?>">
                <span class="app-head"><span class="app-ico" aria-hidden="true"><?= app_icon($name) ?></span><span class="app-name"><?= h($name) ?></span></span>
                <span class="app-desc"><?= h($desc) ?></span>
                <span class="tag"><?= $sso === 'biurko' ? 'W biurku' : ($sso === 'microsoft' ? 'Konto Microsoft' : ($sso ? 'Logowanie jednokrotne' : 'Osobne hasło')) ?></span>
              </a>
              <?php if ($extra): ?><a class="app-extra" href="<?= h($extra[1]) ?>"><?= h($extra[0]) ?></a><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endforeach; ?>

  </div>

  <section class="panel desk-info" aria-labelledby="h-sso">
    <h2 id="h-sso">Logowanie do aplikacji</h2>
    <p>Aplikacje z oznaczeniem „Logowanie jednokrotne” otwierasz tym samym loginem i hasłem. Po pierwszym logowaniu kolejne wpuszczą Cię bez pytania o hasło. Poczta i archiwum Sea mają na razie osobne hasła.</p>
    <p>W Microsoft 365 masz Worda, Excela, PowerPointa, Teams i OneDrive, ale bez poczty. Poczta @feer.org.pl działa na poczta.feer.org.pl i ma osobne hasło. Hasło do Microsoft 365 ustawisz albo zresetujesz na biurku, na stronie <a href="m365.php">Microsoft 365</a>.</p>
    <p>Do Canvy logujesz się kontem Microsoft Fundacji: na stronie Canvy wybierz „Kontynuuj z Microsoft” i podaj swój adres @feer.org.pl. Hasło jest wtedy to od Microsoft 365, więc może się różnić od hasła FEER.</p>
    <p>Instrukcje biurka znajdziesz w <a href="<?= h(SZO_URL) ?>/uslugi-it/uslugi/biurko">Portalu Usług IT</a>. Nikt z Fundacji nie poprosi Cię o hasło.</p>
  </section>
  </div>
  </div>

  <footer>Fundacja FEER · <a href="https://nc.feer.org.pl/">Chmura FEER</a> · zdjęcie biurka: Unsplash</footer>
</main>
<script src="a11y.js?v=1"></script>
<script src="kafle.js?v=<?= (int)@filemtime(__DIR__ . '/kafle.js') ?>"></script>
</body>
</html>
