<?php
/** Pulpit „Praktyki i Staże” (METRO): kafle liczników = filtry, wyszukiwarka, lista praktyk. Zmienne: $stats, $rows, $f, $canWrite. */
require __DIR__ . '/_helpers.php';
$PAGE_TITLE = 'Praktyki i staże';
$crumb = '';
require __DIR__ . '/_head.php';
$u = static fn(array $q): string => route('praktyki.index') . '?' . http_build_query(array_filter($q));
?>
<header class="mt-head">
  <div>
    <p class="mt-kicker">Fundacja FEER · rekrutacja i opieka</p>
    <h1 class="mt-title">Praktyki i staże</h1>
    <p class="mt-lead">Zgłoszenia z praktyki.feer.org.pl, dziennik godzin, zadania i dokumenty praktykantów i stażystów.</p>
  </div>
  <?php if ($canWrite): ?><a class="mt-btn" href="<?= h(route('praktyki.create')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nowa praktyka</a><?php endif; ?>
</header>

<h2 class="visually-hidden">Podsumowanie</h2>
<div class="mt-grid">
  <?php
  $tiles = [
      ['href' => $u(['status' => 'nowe']), 'icon' => 'bi-inbox', 'val' => (string)$stats['nowe'], 'label' => 'Nowe zgłoszenia', 'sub' => 'czekają na decyzję', 'color' => 'blue', 'size' => 'w'],
      ['href' => $u(['status' => 'rozmowa']), 'icon' => 'bi-chat-square-text', 'val' => (string)$stats['rozmowa'], 'label' => 'Rozmowy', 'color' => 'violet'],
      ['href' => $u(['status' => 'w_trakcie']), 'icon' => 'bi-person-workspace', 'val' => (string)$stats['w_trakcie'], 'label' => 'W trakcie', 'sub' => 'aktywne praktyki', 'color' => 'green', 'size' => 'w'],
      ['href' => $u(['status' => 'umowa']), 'icon' => 'bi-file-earmark-text', 'val' => (string)($stats['zaakceptowane'] + $stats['umowa']), 'label' => 'Do umowy', 'sub' => 'zaakceptowane i porozumienia', 'color' => 'indigo'],
      ['href' => $u(['status' => 'w_trakcie']) . '#godziny', 'icon' => 'bi-journal-check', 'val' => (string)$stats['logs_pending'], 'label' => 'Godziny do zatwierdzenia', 'color' => 'orange', 'tag' => $stats['logs_pending'] ? 'do uwagi' : ''],
      ['href' => $u(['status' => 'w_trakcie']), 'icon' => 'bi-hourglass-split', 'val' => (string)$stats['ending_14'], 'label' => 'Kończą się w 14 dni', 'color' => 'teal'],
      ['href' => $u(['status' => 'w_trakcie']), 'icon' => 'bi-shield-exclamation', 'val' => (string)$stats['expiring'], 'label' => 'Badania / NNW wygasają', 'color' => 'red'],
      ['href' => $u(['view' => 'moje']), 'icon' => 'bi-person-check', 'label' => 'Moi praktykanci', 'sub' => 'gdzie jestem opiekunem', 'color' => 'acc'],
  ];
  foreach ($tiles as $t) panelMetroTile($t); ?>
</div>

<form class="prk-filter" method="get" action="<?= h(route('praktyki.index')) ?>" role="search" aria-label="Szukaj praktyk">
  <?= route_field('praktyki.index') ?>
  <div><label for="prk-q">Szukaj</label><input id="prk-q" type="search" name="q" value="<?= h($f['q']) ?>" placeholder="Imię, e-mail, uczelnia"></div>
  <div><label for="prk-status">Status</label>
    <select id="prk-status" name="status"><option value="">Wszystkie</option>
      <?php foreach (INTERNSHIP_STATUSES as $k => $l): ?><option value="<?= h($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select></div>
  <div><label for="prk-type">Rodzaj</label>
    <select id="prk-type" name="type"><option value="">Wszystkie</option>
      <?php foreach (INTERNSHIP_TYPES as $k => $l): ?><option value="<?= h($k) ?>" <?= $f['type'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select></div>
  <button class="mt-btn" type="submit">Filtruj</button>
  <?php if (array_filter([$f['q'], $f['status'], $f['type']])): ?><a class="mt-btn mt-btn--ghost" href="<?= h(route('praktyki.index')) ?>">Wyczyść</a><?php endif; ?>
</form>

<section aria-labelledby="prk-list-h">
  <h2 class="mt-h2" id="prk-list-h">Lista <b><?= count($rows) ?></b></h2>
  <?php if (!$rows): ?>
    <p class="mt-empty">Brak praktyk spełniających kryteria.</p>
  <?php else: ?>
  <div class="table-responsive">
  <table class="prk-table">
    <caption class="visually-hidden">Praktyki i staże — osoba, rodzaj, status, okres, godziny, opiekun</caption>
    <thead><tr><th scope="col">Osoba</th><th scope="col">Rodzaj / instytucja</th><th scope="col">Status</th><th scope="col">Okres</th><th scope="col">Godziny</th><th scope="col">Opiekun</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $pct = $r['required_hours'] > 0 ? min(100, (int)round($r['completed_hours'] / $r['required_hours'] * 100)) : null; ?>
      <tr>
        <td><a href="<?= h(route('praktyki.show', ['id' => $r['id']])) ?>"><strong><?= h($r['person_name']) ?></strong></a><br><span class="mt-no"><?= h(internshipNumber((int)$r['id'])) ?> · <?= h($r['person_email']) ?></span></td>
        <td><?= h(INTERNSHIP_TYPES[$r['type']]) ?><br><span class="mt-no"><?= h($r['organization_name'] ?: '—') ?></span></td>
        <td><?= prkStatus($r['status']) ?><?php if ((int)$r['logs_pending'] > 0): ?> <span class="mt-badge mt-badge--warn"><?= (int)$r['logs_pending'] ?> do zatw.</span><?php endif; ?></td>
        <td><?= h(prkDate($r['start_date'])) ?> – <?= h(prkDate($r['end_date'])) ?></td>
        <td><?= h(prkHours((float)$r['completed_hours'])) ?><?= $r['required_hours'] > 0 ? ' / ' . h(prkHours((float)$r['required_hours'])) : '' ?>
          <?php if ($pct !== null): ?><div class="mt-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $pct ?>" aria-label="Postęp godzin: <?= $pct ?>%" style="margin-top:.35rem"><span style="width:<?= $pct ?>%"></span></div><?php endif; ?></td>
        <td><?= h($r['supervisor_name'] ?: '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/_foot.php';
