<?php
/**
 * docker/biurko/struktura.php — aplikacja towarzysząca „Struktura organizacyjna”: przeglądarka struktury z SZO.
 * Schemat drzewa jednostek (linie jak w organigramie), karta wybranej jednostki (osoby, zespoły, podległe),
 * wizytówka osoby w oknie (dane jak w katalogu SZO). Tylko odczyt, za logowaniem biurka (Logto).
 * Dane: szo_structure() w lib.php; zdjęcia przez foto.php. Bez JS: kotwice do kart i linki do profilu w SZO.
 * Wersja CSS/JS = data modyfikacji pliku (nie trzeba podbijać ?v= ręcznie).
 */
require __DIR__ . '/lib.php';
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$me = me();
[$org, $err] = $me ? szo_structure($me) : [[], ''];
$prof = $me ? (szo_data($me)['profile'] ?? []) : [];
$units = $org['units'] ?? [];
$free = $org['teams_free'] ?? [];
$people = $org['people'] ?? [];

$byId = $kids = $teamIdx = [];
foreach ($units as $u) {
    $byId[$u['id']] = $u;
    $kids[$u['parent_id'] ?? 0][] = $u;
    foreach ($u['teams'] as $t) $teamIdx[] = ['name' => $t['name'], 'unit' => $u['id']];
}
foreach ($free as $t) $teamIdx[] = ['name' => $t['name'], 'unit' => 0];
$ext = $org['external'] ?? [];
foreach ($ext as $e) foreach ($e['teams'] as $t) $teamIdx[] = ['name' => $t['name'], 'unit' => $e['id']];

/** Adres strony partnera: tylko http(s), bez schematu dopisujemy https://. */
function www(string $u): string
{
    $u = trim($u);
    if ($u === '') return '';
    if (!preg_match('#^https?://#i', $u)) $u = 'https://' . $u;
    return filter_var($u, FILTER_VALIDATE_URL) ? $u : '';
}

const ORG_STATUS = ['leave' => 'urlop', 'sick' => 'zwolnienie', 'inactive' => 'nieaktywny'];

function initials(string $name): string
{
    $i = '';
    foreach (array_slice(preg_split('/\s+/u', trim($name)) ?: [], 0, 2) as $x) $i .= mb_strtoupper(mb_substr($x, 0, 1));
    return $i !== '' ? $i : '?';
}

function avatar(int $id, string $name, array $people, string $cls = ''): string
{
    if (!empty($people[(string)$id]['avatar'])) {
        return '<img class="av ' . $cls . '" src="foto.php?id=' . $id . '" alt="" loading="lazy" width="44" height="44">';
    }
    return '<span class="av av-i ' . $cls . '" aria-hidden="true">' . h(initials($name)) . '</span>';
}

/** Osoba: link do profilu w SZO, JS otwiera wizytówkę w oknie. */
function person(int $id, string $name, string $sub, array $people, bool $head = false): string
{
    $inner = avatar($id, $name, $people) . '<span class="p-txt"><span class="p-name">' . h($name)
           . ($head ? ' <span class="pill">kieruje</span>' : '') . '</span>'
           . ($sub !== '' ? '<span class="p-sub">' . h($sub) . '</span>' : '') . '</span>';
    $p = $people[(string)$id] ?? null;
    if (!$p) return '<span class="person">' . $inner . '</span>';
    return '<a class="person" href="' . h($p['profile_url']) . '" data-person="' . $id . '" aria-haspopup="dialog">' . $inner
         . '<span class="sr-only">, pokaż wizytówkę</span></a>';
}

function node(array $u, array $kids, array $people): string
{
    $head = array_values(array_filter($u['members'], fn($m) => $m['head']))[0] ?? null;
    $o = '<li><a class="oc-node" href="#j' . $u['id'] . '" data-unit="' . $u['id'] . '">'
       . '<span class="oc-name">' . h($u['name']) . '</span>'
       . ($head ? '<span class="oc-head">' . avatar((int)($head['id'] ?? 0), $head['name'], $people, 'av-s') . h($head['name']) . '</span>' : '')
       . '<span class="oc-meta">' . count($u['members']) . ' os.' . ($u['teams'] ? ' · ' . count($u['teams']) . ' zesp.' : '') . '</span></a>';
    if (!empty($kids[$u['id']])) {
        $o .= '<ul>';
        foreach ($kids[$u['id']] as $k) $o .= node($k, $kids, $people);
        $o .= '</ul>';
    }
    return $o . '</li>';
}

function team(array $t, array $people): string
{
    $o = '<li class="team"><details><summary><span class="t-name">' . h($t['name']) . '</span>'
       . '<span class="muted"> · ' . h($t['type']) . ($t['code'] !== '' ? ' · ' . h($t['code']) : '') . ' · ' . count($t['members']) . ' os.</span></summary>';
    if ($t['goal'] !== '') $o .= '<p class="goal">' . h($t['goal']) . '</p>';
    if ($t['members']) {
        $o .= '<ul class="people-grid">';
        foreach ($t['members'] as $m) $o .= '<li>' . person((int)($m['id'] ?? 0), $m['name'], $m['role'], $people) . '</li>';
        $o .= '</ul>';
    } else {
        $o .= '<p class="muted goal">Zespół nie ma jeszcze członków.</p>';
    }
    return $o . '</details></li>';
}

function crumbs(array $u, array $byId): string
{
    $chain = [];
    $p = $u['parent_id'];
    while ($p !== null && isset($byId[$p]) && count($chain) < 20) { array_unshift($chain, $byId[$p]); $p = $byId[$p]['parent_id']; }
    if (!$chain) return '';
    return '<p class="crumbs">' . implode(' › ', array_map(fn($x) => '<a href="#j' . $x['id'] . '" data-unit="' . $x['id'] . '">' . h($x['name']) . '</a>', $chain)) . '</p>';
}
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Struktura organizacyjna · Biurko FEER</title>
<link rel="stylesheet" href="style.css?v=<?= (int)@filemtime(__DIR__ . '/style.css') ?>">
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
    <p class="lead">Kto pracuje w której jednostce i zespole Fundacji. Kliknij osobę, żeby zobaczyć jej wizytówkę. Dane pochodzą z SZO i tam też się je zmienia.</p>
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
    <?php include __DIR__ . '/profileNotice.php'; ?>
    <section class="panel org" aria-labelledby="h-org">
      <h2 id="h-org">Schemat</h2>
      <p class="muted">Jednostki: <?= count($units) ?> · osoby: <?= count($people) ?> · zespoły: <?= count($teamIdx) ?><?= $ext ? ' · podmioty zewnętrzne: ' . count($ext) : '' ?></p>
      <div class="org-search" hidden>
        <label for="org-q">Szukaj osoby, jednostki, zespołu albo partnera</label>
        <input type="search" id="org-q" autocomplete="off" aria-describedby="org-count" aria-controls="org-results">
        <p id="org-count" class="muted" aria-live="polite"></p>
        <ul id="org-results" class="results"></ul>
      </div>
      <?php if (!$units && !$free): ?>
        <p class="muted">W SZO nie ma jeszcze aktywnych jednostek ani zespołów.</p>
      <?php else: ?>
        <?php if ($units): ?>
        <div class="oc-wrap" role="region" aria-label="Schemat jednostek, można przewijać w bok" tabindex="0">
          <ul class="oc"><?php foreach ($kids[0] ?? [] as $u) echo node($u, $kids, $people); ?></ul>
        </div>
        <?php endif; ?>

        <?php foreach ($units as $u): ?>
          <section class="unit-card" id="j<?= $u['id'] ?>" aria-labelledby="hj<?= $u['id'] ?>">
            <?= crumbs($u, $byId) ?>
            <h3 id="hj<?= $u['id'] ?>" tabindex="-1"><?= h($u['name']) ?> <span class="muted"><?= h($u['code']) ?></span></h3>
            <?php if ($u['description'] !== ''): ?><p><?= h($u['description']) ?></p><?php endif; ?>
            <?php
              $c = [];
              if ($u['email'] !== '') $c[] = '<a href="mailto:' . h($u['email']) . '">' . h($u['email']) . '</a>';
              if ($u['phone'] !== '') $c[] = 'tel. ' . h($u['phone']);
              if ($u['location'] !== '') $c[] = h($u['location']);
              if ($c) echo '<p class="muted">' . implode(' · ', $c) . '</p>';
            ?>
            <h4>Osoby</h4>
            <?php if ($u['members']): ?>
              <ul class="people-grid">
                <?php foreach ($u['members'] as $m):
                  $sub = trim($m['position'] . (isset(ORG_STATUS[$m['status']]) ? ' · ' . ORG_STATUS[$m['status']] : ''), ' ·'); ?>
                  <li><?= person((int)($m['id'] ?? 0), $m['name'], $sub, $people, $m['head']) ?></li>
                <?php endforeach; ?>
              </ul>
            <?php else: ?><p class="muted">Nikt nie jest przypisany do tej jednostki.</p><?php endif; ?>
            <?php if ($u['teams']): ?>
              <h4>Zespoły</h4>
              <ul class="teams"><?php foreach ($u['teams'] as $t) echo team($t, $people); ?></ul>
            <?php endif; ?>
            <?php if (!empty($kids[$u['id']])): ?>
              <h4>Jednostki podległe</h4>
              <ul class="sub-units"><?php foreach ($kids[$u['id']] as $k): ?>
                <li><a href="#j<?= $k['id'] ?>" data-unit="<?= $k['id'] ?>"><?= h($k['name']) ?></a> <span class="muted"><?= count($k['members']) ?> os.</span></li>
              <?php endforeach; ?></ul>
            <?php endif; ?>
          </section>
        <?php endforeach; ?>

        <?php if ($free): ?>
          <section class="unit-card free" id="j0" aria-labelledby="h-free">
            <h3 id="h-free">Zespoły bez przypisanej jednostki</h3>
            <ul class="teams"><?php foreach ($free as $t) echo team($t, $people); ?></ul>
          </section>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <?php if ($ext): ?>
    <section class="panel org ext-panel" aria-labelledby="h-ext">
      <h2 id="h-ext">Podmioty zewnętrzne</h2>
      <p class="muted">Organizacje i instytucje, z którymi współpracuje Fundacja.</p>
      <ul class="ext-grid">
        <?php foreach ($ext as $e):
          $site = www($e['www']);
          $meta = array_filter([$e['type'], $e['legal_form'], $e['location']]);
          $period = trim(($e['from'] !== '' ? 'od ' . substr($e['from'], 0, 10) : '') . ($e['to'] !== '' ? ' do ' . substr($e['to'], 0, 10) : '')); ?>
          <li class="ext-card" id="j<?= $e['id'] ?>">
            <h3 id="hj<?= $e['id'] ?>" tabindex="-1"><?= h($e['name']) ?></h3>
            <?php if ($meta): ?><p class="muted"><?= h(implode(' · ', $meta)) ?></p><?php endif; ?>
            <?php if ($e['status'] !== ''): ?><p class="ext-status"><?= h(ucfirst($e['status'])) ?></p><?php endif; ?>
            <?php if ($e['description'] !== ''): ?><p><?= h($e['description']) ?></p><?php endif; ?>
            <dl class="vc-dl">
              <?php if ($period !== ''): ?><dt>Współpraca</dt><dd><?= h($period) ?></dd><?php endif; ?>
              <?php if ($site !== ''): ?><dt>Strona</dt><dd><a href="<?= h($site) ?>" rel="noopener"><?= h(preg_replace('#^https?://#i', '', rtrim($site, '/'))) ?></a></dd><?php endif; ?>
              <?php if ($e['email'] !== ''): ?><dt>E-mail</dt><dd><a href="mailto:<?= h($e['email']) ?>"><?= h($e['email']) ?></a></dd><?php endif; ?>
              <?php if ($e['phone'] !== ''): ?><dt>Telefon</dt><dd><a href="tel:<?= h(preg_replace('/[^\d+]/', '', $e['phone'])) ?>"><?= h($e['phone']) ?></a></dd><?php endif; ?>
              <?php if ($e['contact_person'] !== ''): ?><dt>Kontakt</dt><dd><?= h($e['contact_person']) ?><?= $e['contact_role'] !== '' ? ', ' . h($e['contact_role']) : '' ?>
                <?php if ($e['contact_email'] !== ''): ?><br><a href="mailto:<?= h($e['contact_email']) ?>"><?= h($e['contact_email']) ?></a><?php endif; ?>
                <?php if ($e['contact_phone'] !== ''): ?><br><a href="tel:<?= h(preg_replace('/[^\d+]/', '', $e['contact_phone'])) ?>"><?= h($e['contact_phone']) ?></a><?php endif; ?></dd><?php endif; ?>
            </dl>
            <?php if ($e['members']): ?>
              <h4>Osoby z Fundacji</h4>
              <ul class="people-grid">
                <?php foreach ($e['members'] as $m): ?><li><?= person((int)($m['id'] ?? 0), $m['name'], $m['position'], $people, $m['head']) ?></li><?php endforeach; ?>
              </ul>
            <?php endif; ?>
            <?php if ($e['teams']): ?>
              <h4>Zespoły</h4>
              <ul class="teams"><?php foreach ($e['teams'] as $t) echo team($t, $people); ?></ul>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <dialog id="card" class="vcard" aria-labelledby="card-name">
      <button type="button" class="vc-close" id="card-close">Zamknij</button>
      <div id="card-body"></div>
    </dialog>
    <script type="application/json" id="org-data"><?= json_encode([
        'people' => (object)$people,
        'units'  => array_merge(array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'code' => $u['code']], $units),
                                array_map(fn($e) => ['id' => $e['id'], 'name' => $e['name'], 'code' => $e['code'], 'ext' => true], $ext)),
        'teams'  => $teamIdx,
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <?php endif; ?>
  </div>

  <footer>Fundacja FEER · dane: <a href="<?= h(SZO_URL) ?>/org/">SZO, Struktura Organizacyjna</a></footer>
</main>
<script src="a11y.js?v=1"></script>
<script src="struktura.js?v=<?= (int)@filemtime(__DIR__ . '/struktura.js') ?>"></script>
</body>
</html>
