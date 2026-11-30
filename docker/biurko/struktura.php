<?php
/**
 * docker/biurko/struktura.php — aplikacja towarzysząca „Struktura organizacyjna”: przeglądarka struktury z SZO
 * (jednostki, osoby, zespoły). Tylko odczyt, za logowaniem biurka (Logto). Dane: szo_structure() w lib.php.
 * Zmiany w strukturze robi się w SZO (org/).
 */
require __DIR__ . '/lib.php';
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$me = me();
[$org, $err] = $me ? szo_structure($me) : [[], ''];
$units = $org['units'] ?? [];
$free = $org['teams_free'] ?? [];

$kids = [];
foreach ($units as $u) $kids[$u['parent_id'] ?? 0][] = $u;

$statusLabel = ['leave' => 'urlop', 'sick' => 'zwolnienie', 'inactive' => 'nieaktywny'];
$nPeople = 0;
$nTeams = count($free);
foreach ($units as $u) { $nPeople += count($u['members']); $nTeams += count($u['teams']); }

function team_html(array $t): string
{
    $o = '<li class="team"><details><summary><span class="t-name">' . h($t['name']) . '</span>'
       . '<span class="muted"> · ' . h($t['type']) . ($t['code'] !== '' ? ' · ' . h($t['code']) : '') . ' · ' . count($t['members']) . ' os.</span></summary>';
    if ($t['goal'] !== '') $o .= '<p class="goal">' . h($t['goal']) . '</p>';
    if ($t['members']) {
        $o .= '<ul class="people">';
        foreach ($t['members'] as $m) $o .= '<li>' . h($m['name']) . ' <span class="muted">' . h($m['role']) . '</span></li>';
        $o .= '</ul>';
    } else {
        $o .= '<p class="muted">Zespół nie ma jeszcze członków.</p>';
    }
    return $o . '</details></li>';
}

function unit_html(array $u, array $kids, array $statusLabel, int $level): string
{
    $id = 'j' . (int)$u['id'];
    $head = array_values(array_filter($u['members'], fn($m) => $m['head']))[0]['name'] ?? '';
    $o = '<li class="unit" data-unit><details' . ($level === 0 ? ' open' : '') . ' id="' . $id . '">'
       . '<summary><span class="u-name">' . h($u['name']) . '</span>'
       . '<span class="muted"> · ' . h($u['code']) . ' · ' . count($u['members']) . ' os.'
       . ($u['teams'] ? ' · ' . count($u['teams']) . ' zesp.' : '') . '</span>'
       . ($head !== '' ? '<span class="u-head">Kieruje: ' . h($head) . '</span>' : '') . '</summary><div class="u-body">';
    if ($u['description'] !== '') $o .= '<p>' . h($u['description']) . '</p>';
    $contact = [];
    if ($u['email'] !== '') $contact[] = '<a href="mailto:' . h($u['email']) . '">' . h($u['email']) . '</a>';
    if ($u['phone'] !== '') $contact[] = 'tel. ' . h($u['phone']);
    if ($u['location'] !== '') $contact[] = h($u['location']);
    if ($contact) $o .= '<p class="muted">' . implode(' · ', $contact) . '</p>';
    if ($u['members']) {
        $o .= '<h3>Osoby</h3><ul class="people">';
        foreach ($u['members'] as $m) {
            $extra = trim(($m['position'] ?? '') . (isset($statusLabel[$m['status']]) ? ' · ' . $statusLabel[$m['status']] : ''), ' ·');
            $o .= '<li>' . ($m['head'] ? '<strong>' . h($m['name']) . '</strong> <span class="pill">kierownik</span>' : h($m['name']))
                . ($extra !== '' ? ' <span class="muted">' . h($extra) . '</span>' : '') . '</li>';
        }
        $o .= '</ul>';
    }
    if ($u['teams']) {
        $o .= '<h3>Zespoły</h3><ul class="teams">';
        foreach ($u['teams'] as $t) $o .= team_html($t);
        $o .= '</ul>';
    }
    if (!empty($kids[$u['id']])) {
        $o .= '<h3>Jednostki podległe</h3><ul class="tree">';
        foreach ($kids[$u['id']] as $k) $o .= unit_html($k, $kids, $statusLabel, $level + 1);
        $o .= '</ul>';
    }
    return $o . '</div></details></li>';
}
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Struktura organizacyjna · Biurko FEER</title>
<link rel="stylesheet" href="style.css?v=2">
</head>
<body>
<a class="skip" href="#tresc">Przejdź do treści</a>
<main>
  <header>
    <div class="topbar">
      <a href="./" class="logo-link"><img src="feer-logo-white.png" alt="Biurko FEER, strona główna" width="171" height="56"></a>
      <div class="top-actions">
        <a class="a11y-btn" href="./">Wróć do biurka</a>
        <?php if ($me): ?><a class="a11y-btn" href="logout.php">Wyloguj</a><?php endif; ?>
        <button type="button" class="a11y-btn" id="a11y-toggle" aria-expanded="false" aria-controls="a11y">Ułatwienia dostępu</button>
      </div>
    </div>
    <?php include __DIR__ . '/a11y.html'; ?>
    <h1>Struktura organizacyjna</h1>
    <p class="lead">Jednostki, osoby i zespoły Fundacji z SZO. To widok tylko do przeglądania; zmiany w strukturze wprowadza się w SZO.</p>
  </header>

  <div id="tresc" tabindex="-1">
  <?php if (!$me): ?>
    <section class="panel login" aria-labelledby="h-login">
      <h2 id="h-login">Zaloguj się</h2>
      <p>Strukturę zobaczysz po zalogowaniu do biurka.</p>
      <?php if (sso_ready()): ?><a class="btn" href="login.php">Zaloguj się przez logowanie jednokrotne FEER</a><?php endif; ?>
    </section>
  <?php elseif ($err !== ''): ?>
    <p class="alert" role="alert"><?= h($err) ?></p>
  <?php else: ?>
    <section class="panel org" aria-labelledby="h-org">
      <h2 id="h-org">Schemat</h2>
      <p class="muted">Jednostki: <?= count($units) ?> · osoby w jednostkach: <?= $nPeople ?> · zespoły: <?= $nTeams ?></p>
      <div class="org-search" hidden>
        <label for="org-q">Szukaj jednostki, osoby albo zespołu</label>
        <input type="search" id="org-q" autocomplete="off" aria-describedby="org-count">
        <p id="org-count" class="muted" aria-live="polite"></p>
      </div>
      <?php if (!$units && !$free): ?>
        <p class="muted">W SZO nie ma jeszcze aktywnych jednostek ani zespołów.</p>
      <?php else: ?>
        <ul class="tree root">
          <?php foreach ($kids[0] ?? [] as $u) echo unit_html($u, $kids, $statusLabel, 0); ?>
        </ul>
        <?php if ($free): ?>
          <h3 class="free-title">Zespoły bez przypisanej jednostki</h3>
          <ul class="teams"><?php foreach ($free as $t) echo team_html($t); ?></ul>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  <?php endif; ?>
  </div>

  <footer>Fundacja FEER · dane: <a href="<?= h(SZO_URL) ?>/org/">SZO, Struktura Organizacyjna</a></footer>
</main>
<script src="a11y.js?v=1"></script>
<script src="struktura.js?v=1"></script>
</body>
</html>
