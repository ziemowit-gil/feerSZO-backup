<?php
/**
 * docker/biurko/struktura.php — „Struktura organizacyjna”: katalog osób i jednostek z SZO na wzór SkOs AGH
 * (skos.agh.edu.pl). Tylko odczyt, za logowaniem biurka (Logto). Dane: szo_structure() w lib.php.
 *
 * Widoki (zwykłe linki i formularz GET, działa bez JavaScriptu):
 *   ?                      Osoby: wyszukiwarka (nazwisko, imię, e-mail, telefon, jednostka), alfabet, lista wyników
 *   ?litera=K              osoby na literę nazwiska
 *   ?osoba=ID              wizytówka (główne miejsce pracy ze ścieżką, stanowisko, grupa, siedziba, telefon, e-mail) + .vcf
 *   ?widok=jednostki       schemat (organigram) i lista jednostek z wcięciami
 *   ?jednostka=ID          strona jednostki (nadrzędna, kierujący, kontakt, osoby, zespoły, podrzędne)
 *   ?widok=zewnetrzne      podmioty zewnętrzne (partnerzy)
 * Wersja CSS = data modyfikacji pliku (nie trzeba podbijać ?v= ręcznie).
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
$ext = $org['external'] ?? [];

// ── Indeksy ──
$byId = $kids = [];
foreach ($units as $u) { $byId[$u['id']] = $u; $kids[$u['parent_id'] ?? 0][] = $u; }
$extById = [];
foreach ($ext as $e) $extById[$e['id']] = $e;
$work = $teamsOf = [];   // osoba → przypisania do jednostek / zespoły
foreach (array_merge($units, $ext) as $u) {
    foreach ($u['members'] as $m) $work[(int)($m['id'] ?? 0)][] = ['unit' => $u, 'position' => $m['position'], 'head' => $m['head'], 'status' => $m['status']];
    foreach ($u['teams'] as $t) foreach ($t['members'] as $m) $teamsOf[(int)($m['id'] ?? 0)][] = ['team' => $t, 'role' => $m['role'], 'unit' => $u];
}
foreach ($free as $t) foreach ($t['members'] as $m) $teamsOf[(int)($m['id'] ?? 0)][] = ['team' => $t, 'role' => $m['role'], 'unit' => null];

const ORG_STATUS = ['leave' => 'urlop', 'sick' => 'zwolnienie', 'inactive' => 'nieaktywny'];
const ALPHABET = ['A', 'B', 'C', 'Ć', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'Ł', 'M', 'N', 'O', 'P', 'R', 'S', 'Ś', 'T', 'U', 'W', 'Z', 'Ź', 'Ż'];

/** [nazwisko, imię] — z pól SZO, a gdy puste: ostatnie słowo nazwy to nazwisko. */
function split_name(array $p): array
{
    $l = trim((string)($p['last_name'] ?? '')); $f = trim((string)($p['first_name'] ?? ''));
    if ($l !== '') return [$l, $f];
    $w = preg_split('/\s+/u', trim(preg_replace('/\s*[|(].*$/u', '', (string)$p['name']))) ?: [];
    $last = array_pop($w) ?? '';
    return [$last, implode(' ', $w)];
}
function sort_name(array $p): string { [$l, $f] = split_name($p); return trim($l . ' ' . $f); }
function first_letter(array $p): string { return mb_strtoupper(mb_substr(split_name($p)[0], 0, 1)); }
function lc(string $s): string { return mb_strtolower($s); }
function url(array $q): string { $q = array_filter($q, fn($v) => $v !== '' && $v !== null); return 'struktura.php' . ($q ? '?' . http_build_query($q) : ''); }
function initials(string $name): string
{
    $i = '';
    foreach (array_slice(preg_split('/\s+/u', trim($name)) ?: [], 0, 2) as $x) $i .= mb_strtoupper(mb_substr($x, 0, 1));
    return $i !== '' ? $i : '?';
}
/** Ścieżka jednostek od korzenia (lista jednostek). */
function chain(?int $id, array $byId): array
{
    $c = [];
    while ($id !== null && isset($byId[$id]) && count($c) < 20) { array_unshift($c, $byId[$id]); $id = $byId[$id]['parent_id']; }
    return $c;
}
function unit_link(array $u): string { return '<a href="' . h(url(['jednostka' => $u['id']])) . '">' . h($u['name']) . '</a>'; }
function person_link(int $id, array $people, string $fallback): string
{
    return isset($people[(string)$id]) ? '<a href="' . h(url(['osoba' => $id])) . '">' . h(sort_name($people[(string)$id])) . '</a>' : h($fallback);
}
/** Wszystkie id jednostki i jej podrzędnych. */
function descendants(int $id, array $kids): array
{
    $out = [$id];
    foreach ($kids[$id] ?? [] as $k) $out = array_merge($out, descendants((int)$k['id'], $kids));
    return $out;
}
function www(string $u): string
{
    $u = trim($u);
    if ($u === '') return '';
    if (!preg_match('#^https?://#i', $u)) $u = 'https://' . $u;
    return filter_var($u, FILTER_VALIDATE_URL) ? $u : '';
}
function tel(string $t): string { return '<a href="tel:' . h(preg_replace('/[^\d+]/', '', $t)) . '">' . h($t) . '</a>'; }
function mail_link(string $e): string { return '<a href="mailto:' . h($e) . '">' . h($e) . '</a>'; }

/** Organigram (schemat) — węzły prowadzą do stron jednostek. */
function node(array $u, array $kids, array $people): string
{
    $head = array_values(array_filter($u['members'], fn($m) => $m['head']))[0] ?? null;
    $o = '<li><a class="oc-node" href="' . h(url(['jednostka' => $u['id']])) . '">'
       . '<span class="oc-name">' . h($u['name']) . '</span>'
       . ($head ? '<span class="oc-head">' . h($head['name']) . '</span>' : '')
       . '<span class="oc-meta">' . count($u['members']) . ' os.' . ($u['teams'] ? ' · ' . count($u['teams']) . ' zesp.' : '') . '</span></a>';
    if (!empty($kids[$u['id']])) {
        $o .= '<ul>';
        foreach ($kids[$u['id']] as $k) $o .= node($k, $kids, $people);
        $o .= '</ul>';
    }
    return $o . '</li>';
}
/** Lista jednostek z wcięciami (jak drzewo w SkOs). */
function tree_list(int $pid, array $kids): string
{
    if (empty($kids[$pid])) return '';
    $o = '<ul class="kat-tree">';
    foreach ($kids[$pid] as $u) $o .= '<li>' . unit_link($u) . ' <span class="muted">' . h($u['code']) . ' · ' . count($u['members']) . ' os.</span>' . tree_list((int)$u['id'], $kids) . '</li>';
    return $o . '</ul>';
}
/** Numerowana, alfabetyczna lista osób (jak „Osoby zatrudnione bezpośrednio w jednostce”). */
function people_list(array $ids, array $people, array $work, ?array $onlyUnits = null): string
{
    $ids = array_values(array_filter(array_unique($ids), fn($id) => isset($people[(string)$id])));
    static $col = null;
    if ($col === null) $col = class_exists('Collator') ? new Collator('pl_PL') : false;
    usort($ids, function ($a, $b) use ($people, $col) {
        $x = sort_name($people[(string)$a]); $y = sort_name($people[(string)$b]);
        return $col ? $col->compare($x, $y) : strcmp(mb_strtolower($x), mb_strtolower($y));
    });
    $o = '<ol class="kat-list">';
    foreach ($ids as $id) {
        $p = $people[(string)$id];
        $ws = array_filter($work[$id] ?? [], fn($w) => $onlyUnits === null || in_array($w['unit']['id'], $onlyUnits, true));
        $o .= '<li><a href="' . h(url(['osoba' => $id])) . '">' . h(sort_name($p)) . '</a>';
        $bits = [];
        foreach ($ws as $w) {
            $b = $onlyUnits === null ? unit_link($w['unit']) : '';
            $extra = trim(($w['position'] ?? '') . ($w['head'] ? ($w['position'] ? ', ' : '') . 'kieruje' : '') . (isset(ORG_STATUS[$w['status']]) ? ' · ' . ORG_STATUS[$w['status']] : ''), ' ·,');
            $bits[] = trim($b . ($extra !== '' ? ($b !== '' ? ' · ' : '') . h($extra) : ''));
        }
        $bits = array_filter($bits);
        if ($bits) $o .= '<span class="kat-sub">' . implode('; ', $bits) . '</span>';
        $o .= '</li>';
    }
    return $o . '</ol>';
}
function teams_html(array $teams, array $people): string
{
    $o = '<ul class="kat-teams">';
    foreach ($teams as $t) {
        $o .= '<li><strong>' . h($t['name']) . '</strong> <span class="muted">' . h($t['type']) . ($t['code'] !== '' ? ' · ' . h($t['code']) : '') . '</span>';
        if ($t['goal'] !== '') $o .= '<span class="kat-sub">' . h($t['goal']) . '</span>';
        if ($t['members']) {
            $o .= '<span class="kat-sub">' . implode(', ', array_map(fn($m) => person_link((int)($m['id'] ?? 0), $people, $m['name']) . ($m['role'] !== 'Członek' ? ' (' . h(mb_strtolower($m['role'])) . ')' : ''), $t['members'])) . '</span>';
        }
        $o .= '</li>';
    }
    return $o . '</ul>';
}

// ── Który widok ──
$osoba = (int)($_GET['osoba'] ?? 0);
$jedn = (int)($_GET['jednostka'] ?? 0);
$widok = (string)($_GET['widok'] ?? '');
$f = ['nazwisko' => trim((string)($_GET['nazwisko'] ?? '')), 'imie' => trim((string)($_GET['imie'] ?? '')),
      'email' => trim((string)($_GET['email'] ?? '')), 'tel' => trim((string)($_GET['tel'] ?? '')),
      'w' => (int)($_GET['w'] ?? 0), 'litera' => mb_strtoupper(mb_substr(trim((string)($_GET['litera'] ?? '')), 0, 1))];
$tab = $osoba ? 'osoby' : ($jedn ? (isset($extById[$jedn]) ? 'zewnetrzne' : 'jednostki') : (in_array($widok, ['jednostki', 'zewnetrzne'], true) ? $widok : 'osoby'));
$title = 'Struktura organizacyjna';
if ($osoba && isset($people[(string)$osoba])) $title = $people[(string)$osoba]['name'];
elseif ($jedn && isset($byId[$jedn])) $title = $byId[$jedn]['name'];
elseif ($jedn && isset($extById[$jedn])) $title = $extById[$jedn]['name'];
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h($title) ?> · Struktura · Biurko FEER</title>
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
    <p class="lead">Katalog osób i jednostek Fundacji. Dane pochodzą z SZO i tam też się je zmienia.</p>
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
    <nav class="kat-tabs" aria-label="Katalog">
      <ul>
        <li><a href="<?= h(url([])) ?>"<?= $tab === 'osoby' ? ' aria-current="page"' : '' ?>>Osoby <span class="muted-i"><?= count($people) ?></span></a></li>
        <li><a href="<?= h(url(['widok' => 'jednostki'])) ?>"<?= $tab === 'jednostki' ? ' aria-current="page"' : '' ?>>Jednostki <span class="muted-i"><?= count($units) ?></span></a></li>
        <?php if ($ext): ?><li><a href="<?= h(url(['widok' => 'zewnetrzne'])) ?>"<?= $tab === 'zewnetrzne' ? ' aria-current="page"' : '' ?>>Podmioty zewnętrzne <span class="muted-i"><?= count($ext) ?></span></a></li><?php endif; ?>
      </ul>
    </nav>

    <section class="panel kat">
    <?php if ($osoba): /* ═══ Wizytówka ═══ */
      $p = $people[(string)$osoba] ?? null; ?>
      <?php if (!$p): ?>
        <h2>Nie znaleziono osoby</h2>
        <p>Tej osoby nie ma w strukturze. <a href="<?= h(url([])) ?>">Wróć do wyszukiwania</a>.</p>
      <?php else: [$ln, $fn] = split_name($p); $ws = $work[$osoba] ?? []; $tm = $teamsOf[$osoba] ?? []; ?>
        <div class="kat-person">
          <?php if ($p['avatar']): ?><img class="vc-av" src="foto.php?id=<?= $osoba ?>" alt="Zdjęcie: <?= h($p['name']) ?>" width="96" height="96">
          <?php else: ?><span class="vc-av av-i" aria-hidden="true"><?= h(initials($p['name'])) ?></span><?php endif; ?>
          <div>
            <h2><?= h(trim($fn . ' ' . $ln)) ?></h2>
            <?php if ($p['position'] !== ''): ?><p class="vc-pos"><?= h($p['position']) ?></p><?php endif; ?>
            <a class="kat-vcf" href="vcf.php?id=<?= $osoba ?>">Pobierz wizytówkę (.vcf)</a>
          </div>
        </div>
        <?php if ($ws): ?>
          <h3>Główne miejsce pracy</h3>
          <?php foreach ($ws as $w): $c = isset($byId[$w['unit']['id']]) ? chain((int)$w['unit']['id'], $byId) : [$w['unit']]; ?>
            <p class="crumbs"><?= implode(' › ', array_map('unit_link', $c)) ?><?= $w['head'] ? ' <span class="pill">kieruje</span>' : '' ?></p>
          <?php endforeach; ?>
        <?php endif; ?>
        <dl class="kat-dl">
          <?php if ($p['position'] !== ''): ?><dt>Stanowisko</dt><dd><?= h($p['position']) ?></dd><?php endif; ?>
          <?php if (($p['group'] ?? '') !== ''): ?><dt>Grupa</dt><dd><?= h($p['group']) ?></dd><?php endif; ?>
          <?php $loc = array_filter(array_unique(array_map(fn($w) => (string)($w['unit']['location'] ?? ''), $ws))); if ($loc): ?><dt>Siedziba</dt><dd><?= h(implode('; ', $loc)) ?></dd><?php endif; ?>
          <?php if ($p['phone'] !== ''): ?><dt>Telefon</dt><dd><?= tel($p['phone']) ?></dd><?php endif; ?>
          <?php if ($p['email'] !== ''): ?><dt>E-mail</dt><dd><?= mail_link($p['email']) ?></dd><?php endif; ?>
          <?php if ($tm): ?><dt>Zespoły</dt><dd><?= implode(', ', array_map(fn($t) => h($t['team']['name']) . ($t['role'] !== 'Członek' ? ' (' . h(mb_strtolower($t['role'])) . ')' : ''), $tm)) ?></dd><?php endif; ?>
        </dl>
        <?php if ($p['bio'] !== ''): ?><h3>O mnie</h3><p class="vc-bio"><?= h($p['bio']) ?></p><?php endif; ?>
        <?php if ($p['skills']): ?><h3>Umiejętności</h3><ul class="vc-skills"><?php foreach ($p['skills'] as $k): ?><li><?= h($k) ?></li><?php endforeach; ?></ul><?php endif; ?>
        <?php if ($p['bio'] === '' && !$p['skills'] && !$p['avatar']): ?><p class="vc-empty">Ta osoba nie uzupełniła jeszcze profilu w katalogu współpracowników.</p><?php endif; ?>
        <p><a href="<?= h($p['profile_url']) ?>">Pełny profil w katalogu SZO</a></p>
      <?php endif; ?>

    <?php elseif ($jedn): /* ═══ Strona jednostki ═══ */
      $u = $byId[$jedn] ?? $extById[$jedn] ?? null; ?>
      <?php if (!$u): ?>
        <h2>Nie znaleziono jednostki</h2>
        <p>Tej jednostki nie ma w strukturze. <a href="<?= h(url(['widok' => 'jednostki'])) ?>">Wróć do listy jednostek</a>.</p>
      <?php else:
        $isExt = isset($extById[$jedn]);
        $parent = !$isExt && $u['parent_id'] !== null ? ($byId[$u['parent_id']] ?? null) : null;
        $head = array_values(array_filter($u['members'], fn($m) => $m['head']))[0] ?? null;
        $site = www((string)($u['www'] ?? '')); ?>
        <h2><?= h($u['name']) ?> <span class="muted">(<?= h($u['code']) ?>)</span></h2>
        <?php if ($isExt): ?><p class="muted"><?= h(implode(' · ', array_filter([$u['type'], $u['legal_form'], $u['status']]))) ?></p><?php endif; ?>
        <?php if ($u['description'] !== ''): ?><p><?= h($u['description']) ?></p><?php endif; ?>
        <dl class="kat-dl">
          <?php if ($parent): ?><dt>Jednostka nadrzędna</dt><dd><?= unit_link($parent) ?></dd><?php endif; ?>
          <?php if ($head): ?><dt>Kieruje</dt><dd><?= person_link((int)($head['id'] ?? 0), $people, $head['name']) ?><?= $head['position'] !== '' ? ', ' . h($head['position']) : '' ?></dd><?php endif; ?>
          <?php if ($isExt && $u['contact_person'] !== ''): ?><dt>Osoba kontaktowa</dt><dd><?= h($u['contact_person']) ?><?= $u['contact_role'] !== '' ? ', ' . h($u['contact_role']) : '' ?></dd><?php endif; ?>
          <?php $tels = array_filter([$u['phone'], $u['contact_phone'] ?? '']); if ($tels): ?><dt>Telefony kontaktowe</dt><dd><?= implode(', ', array_map('tel', $tels)) ?></dd><?php endif; ?>
          <?php $mails = array_filter([$u['email'], $u['contact_email'] ?? '']); if ($mails): ?><dt>E-maile kontaktowe</dt><dd><?= implode(', ', array_map('mail_link', $mails)) ?></dd><?php endif; ?>
          <?php if ($u['location'] !== ''): ?><dt>Siedziba</dt><dd><?= h($u['location']) ?></dd><?php endif; ?>
          <?php if ($site !== ''): ?><dt>Strona WWW</dt><dd><a href="<?= h($site) ?>" rel="noopener"><?= h(preg_replace('#^https?://#i', '', rtrim($site, '/'))) ?></a></dd><?php endif; ?>
          <?php if ($isExt && ($u['from'] !== '' || $u['to'] !== '')): ?><dt>Współpraca</dt><dd><?= h(trim(($u['from'] !== '' ? 'od ' . substr($u['from'], 0, 10) : '') . ($u['to'] !== '' ? ' do ' . substr($u['to'], 0, 10) : ''))) ?></dd><?php endif; ?>
        </dl>
        <h3>Osoby w jednostce</h3>
        <?php if ($u['members']): ?><?= people_list(array_map(fn($m) => (int)($m['id'] ?? 0), $u['members']), $people, $work, [$jedn]) ?>
        <?php else: ?><p class="muted">Nikt nie jest przypisany bezpośrednio do tej jednostki.</p><?php endif; ?>
        <?php if (!$isExt && !empty($kids[$jedn])): ?>
          <p><a href="<?= h(url(['w' => $jedn])) ?>">Lista osób w tej jednostce i jednostkach podrzędnych</a></p>
        <?php endif; ?>
        <?php if ($u['teams']): ?><h3>Zespoły</h3><?= teams_html($u['teams'], $people) ?><?php endif; ?>
        <?php if (!$isExt && !empty($kids[$jedn])): ?>
          <h3>Jednostki podrzędne</h3>
          <ol class="kat-list"><?php foreach ($kids[$jedn] as $k): ?><li><?= unit_link($k) ?> <span class="muted"><?= count($k['members']) ?> os.</span></li><?php endforeach; ?></ol>
        <?php endif; ?>
      <?php endif; ?>

    <?php elseif ($tab === 'jednostki'): /* ═══ Jednostki ═══ */ ?>
      <h2>Jednostki</h2>
      <?php if (!$units): ?><p class="muted">W SZO nie ma jeszcze aktywnych jednostek.</p><?php else: ?>
        <div class="oc-wrap" role="region" aria-label="Schemat jednostek, można przewijać w bok" tabindex="0">
          <ul class="oc"><?php foreach ($kids[0] ?? [] as $u) echo node($u, $kids, $people); ?></ul>
        </div>
        <h3>Lista jednostek</h3>
        <?= tree_list(0, $kids) ?>
      <?php endif; ?>
      <?php if ($free): ?><h3>Zespoły bez przypisanej jednostki</h3><?= teams_html($free, $people) ?><?php endif; ?>

    <?php elseif ($tab === 'zewnetrzne'): /* ═══ Podmioty zewnętrzne ═══ */ ?>
      <h2>Podmioty zewnętrzne</h2>
      <p class="muted">Organizacje i instytucje, z którymi współpracuje Fundacja.</p>
      <ol class="kat-list">
        <?php foreach ($ext as $e): ?>
          <li><?= unit_link($e) ?><span class="kat-sub"><?= h(implode(' · ', array_filter([$e['type'], $e['location'], $e['status']]))) ?></span></li>
        <?php endforeach; ?>
      </ol>

    <?php else: /* ═══ Osoby: wyszukiwarka ═══ */
      $unitScope = $f['w'] && isset($byId[$f['w']]) ? descendants($f['w'], $kids) : null;
      $searching = $f['nazwisko'] !== '' || $f['imie'] !== '' || $f['email'] !== '' || $f['tel'] !== '' || $f['litera'] !== '' || $unitScope !== null;
      $hits = [];
      foreach ($people as $id => $p) {
          [$ln, $fn] = split_name($p);
          if ($f['nazwisko'] !== '' && mb_stripos($ln, $f['nazwisko']) === false) continue;
          if ($f['imie'] !== '' && mb_stripos($fn, $f['imie']) === false) continue;
          if ($f['email'] !== '' && mb_stripos($p['email'], $f['email']) === false) continue;
          if ($f['tel'] !== '' && ($p['phone'] === '' || strpos(preg_replace('/\D/', '', $p['phone']), preg_replace('/\D/', '', $f['tel'])) === false)) continue;
          if ($f['litera'] !== '' && first_letter($p) !== $f['litera']) continue;
          if ($unitScope !== null && !array_filter($work[(int)$id] ?? [], fn($w) => in_array($w['unit']['id'], $unitScope, true))) continue;
          $hits[] = (int)$id;
      }
      $letters = [];
      foreach ($people as $p) $letters[first_letter($p)] = true; ?>
      <h2>Wyszukiwanie osób</h2>
      <form class="kat-form" method="get" action="struktura.php">
        <div><label for="f-n">Nazwisko</label><input id="f-n" name="nazwisko" value="<?= h($f['nazwisko']) ?>" autocomplete="off"></div>
        <div><label for="f-i">Imię</label><input id="f-i" name="imie" value="<?= h($f['imie']) ?>" autocomplete="off"></div>
        <div><label for="f-e">E-mail</label><input id="f-e" name="email" value="<?= h($f['email']) ?>" autocomplete="off"></div>
        <div><label for="f-t">Telefon</label><input id="f-t" name="tel" value="<?= h($f['tel']) ?>" inputmode="tel" autocomplete="off"></div>
        <div class="kat-form-wide"><label for="f-w">Jednostka (razem z podrzędnymi)</label>
          <select id="f-w" name="w"><option value="">Wszystkie</option>
            <?php $opt = function ($pid, $d) use (&$opt, $kids, $f) { foreach ($kids[$pid] ?? [] as $u) { echo '<option value="' . (int)$u['id'] . '"' . ($f['w'] === (int)$u['id'] ? ' selected' : '') . '>' . str_repeat('— ', $d) . h($u['name']) . '</option>'; $opt((int)$u['id'], $d + 1); } }; $opt(0, 0); ?>
          </select></div>
        <div class="kat-form-btns"><button type="submit" class="btn">Szukaj</button><?php if ($searching): ?> <a href="<?= h(url([])) ?>">Wyczyść</a><?php endif; ?></div>
      </form>
      <nav class="kat-alpha" aria-label="Nazwiska na literę">
        <ul><?php foreach (ALPHABET as $L): ?>
          <li><?php if (isset($letters[$L])): ?><a href="<?= h(url(['litera' => $L])) ?>"<?= $f['litera'] === $L ? ' aria-current="page"' : '' ?>><?= h($L) ?></a><?php else: ?><span aria-hidden="true"><?= h($L) ?></span><?php endif; ?></li>
        <?php endforeach; ?></ul>
      </nav>
      <h3 id="wyniki"><?= $searching ? 'Wyniki' : 'Wszystkie osoby' ?> <span class="muted">(<?= $searching ? count($hits) : count($people) ?>)</span></h3>
      <?php if ($searching && !$hits): ?><p role="status">Nie znaleziono osób. Zmień kryteria albo wybierz inną literę.</p>
      <?php else: ?><?= people_list($searching ? $hits : array_map('intval', array_keys($people)), $people, $work) ?><?php endif; ?>
    <?php endif; ?>
    </section>
  <?php endif; ?>
  </div>

  <footer>Fundacja FEER · dane: <a href="<?= h(SZO_URL) ?>/org/">SZO, Struktura Organizacyjna</a> · układ katalogu wzorowany na SkOs AGH</footer>
</main>
<script src="a11y.js?v=1"></script>
</body>
</html>
