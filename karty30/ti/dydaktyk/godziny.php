<?php
/**
 * karty30/ti/dydaktyk/godziny.php — „Moje godziny”: zestawienia godzinowe prowadzącego.
 *
 * Prowadzący widzi własne godziny; kierownik (dyd_is_staff) może wybrać dowolnego prowadzącego.
 * Okres: miesiąc (?m=YYYY-MM) albo zakres (?from&to). Zestawienia: ?r=<klucz> z TiHoursInsights::REPORTS.
 * Widok tabeli + widok listy zdań (czytniki ekranu), eksport CSV/XLSX przez godzinyEksport.php (POST).
 * Logika: modules/ti_hours_insights/logic/hoursInsights.php (tylko odczyt).
 * Karta „Liczba dostępnych godzin” (?y=, domyślnie 2027; ?g=m|q|h|y podział): pula z planisty (k30_sc_month_hours), zaplanowane i wolne + PDF.
 */
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__, 3) . '/modules/ti_hours_insights/logic/hoursInsights.php';
require_once dirname(__DIR__, 3) . '/modules/analytics/logic/analyticsExport.php';
require_once dirname(__DIR__, 3) . '/modules/ti_scheduler/logic/hoursPlanning.php';

$me  = dyd_require();
$uid = (int)$me['user_id'];
$staff = dyd_is_staff();
karty30_migrate();

$key = (string)($_GET['r'] ?? 'podsumowanie');
if (!isset(TiHoursInsights::REPORTS[$key])) $key = 'podsumowanie';
$range = TiHoursInsights::range($_GET);
$view  = ($_GET['v'] ?? '') === 'lista' ? 'lista' : 'tabela';

// Prowadzący: kierownik wybiera, prowadzący tylko siebie
$who = $uid; $instructors = [];
if ($staff) {
    $instructors = k30_ti_instructors();
    $want = (int)($_GET['i'] ?? 0);
    if ($want && in_array($want, array_map(fn($x) => (int)$x['id'], $instructors), true)) $who = $want;
    elseif ($want === 0 && !in_array($uid, array_map(fn($x) => (int)$x['id'], $instructors), true) && $instructors) $who = (int)$instructors[0]['id'];
}
$whoName = $who === $uid ? (string)($me['name'] ?? '') : (string)(db_one("SELECT name FROM users WHERE id=?", [$who])['name'] ?? '');

$qy = (int)($_GET['y'] ?? max(2027, (int)date('Y'))); if ($qy < 2020 || $qy > 2100) $qy = max(2027, (int)date('Y'));
$qrow = null;
$qg = sc_gran((string)($_GET['g'] ?? 'q'));
// Prośba o zmianę puli — tylko własna (osoba sama za siebie)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_op'] ?? '') === 'hreq') {
    dyd_token_check();
    $hh = (float)str_replace(',', '.', (string)($_POST['hours'] ?? ''));
    $rid = $hh > 0 ? sc_hreq_add($uid, $qy, $qg, (int)($_POST['period'] ?? 0), (int)round($hh * 60), (string)($_POST['reason'] ?? '')) : 0;
    flash_set($rid ? 'success' : 'danger', $rid ? 'Wysłano prośbę o zmianę puli. Kierownik zobaczy ją w planowaniu.' : 'Podaj liczbę godzin i okres.');
    header('Location: godziny.php?y=' . $qy . '&g=' . $qg . '#gh-q-h'); exit;
}
try { foreach (sc_report_period_free($qy, $qg) as $_r) if ($_r['instructor_id'] === $who) $qrow = $_r; } catch (\Throwable $e) { error_log('godziny/kwartały: ' . $e->getMessage()); }

$err = '';
try { $ds = TiHoursInsights::dataset($key, $who, $range); }
catch (\Throwable $e) { error_log('godziny: ' . $e->getMessage()); $err = 'Nie udało się przygotować zestawienia.'; $ds = ['title' => TiHoursInsights::REPORTS[$key][0], 'subtitle' => '', 'headers' => [], 'rows' => [], 'num' => [], 'dec' => [], 'notes' => []]; }

$q = function (array $extra = []) use ($key, $range, $who, $staff, $view, &$qy, &$qg): string {
    $p = ['r' => $key] + ($range['m'] !== '' ? ['m' => $range['m']] : ['from' => $range['from'], 'to' => $range['to']]);
    if ($staff) $p['i'] = $who;
    if ($view === 'lista') $p['v'] = 'lista';
    $p['y'] = $qy; $p['g'] = $qg;
    return 'godziny.php?' . http_build_query(array_merge($p, $extra));
};
$prevM = date('Y-m', strtotime(($range['m'] ?: substr($range['from'], 0, 7)) . '-01 -1 month'));
$nextM = date('Y-m', strtotime(($range['m'] ?: substr($range['from'], 0, 7)) . '-01 +1 month'));

$KP_TITLE  = 'Moje godziny — Panel dydaktyka';
$KP_TOPBAR = ['brand' => 'Panel dydaktyka', 'icon' => 'easel2', 'user' => (string)($me['name'] ?? ''), 'logout' => 'logout.php'];
$KP_BODY_CLASS = 'dyd-usos ti-skin';
include dirname(__DIR__) . '/kursant/_layout_head.php';
$_skin_css = __DIR__ . '/../assets/ti_skin.css';
?>
<link rel="stylesheet" href="../assets/ti_skin.css?v=<?= is_file($_skin_css) ? (int)filemtime($_skin_css) : 1 ?>">
<style>
  .gh-nav { display: flex; flex-wrap: wrap; gap: .4rem; margin: 0 0 1rem; padding: 0; list-style: none; }
  a.gh-chip, body.ti-skin a.gh-chip { display: inline-flex; align-items: center; gap: .35rem; padding: .3rem .7rem; border: 1px solid #6c757d; border-radius: 999px; background: #fff; color: #1b2430; text-decoration: none; font-size: .85rem; min-height: 36px; }
  a.gh-chip:hover, body.ti-skin a.gh-chip:hover { background: #f1f4f8; text-decoration: underline; }
  a.gh-chip.is-on, body.ti-skin a.gh-chip.is-on { background: #10335c; border-color: #10335c; color: #fff; font-weight: 700; }
  .gh-table th { white-space: nowrap; } .gh-table td.num, .gh-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
  .gh-table tr.gh-total td { font-weight: 700; border-top: 2px solid #495057; }
  .gh-heat { display: inline-block; min-width: 2.6rem; padding: .1rem .3rem; border-radius: 3px; }
  .gh-kpi { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: .6rem; margin: 0 0 1rem; padding: 0; list-style: none; }
  .gh-kpi li { border: 1px solid #adb5bd; border-left: 6px solid #10335c; border-radius: 4px; background: #fff; padding: .55rem .75rem; }
  .gh-kpi .n { display: block; font-size: 1.5rem; font-weight: 800; line-height: 1.1; } .gh-kpi .l { font-size: .8rem; } .gh-kpi .c { font-size: .75rem; color: #495057; }
  @media print { .gh-nav, .gh-filters, .gh-actions, .dyd-kier-bar, nav, .kp-topbar { display: none !important; } }
</style>

<?php if ($staff): $KIER_CUR = 'godziny.php'; $KIER_LABEL = 'Godziny prowadzących'; include __DIR__ . '/_kierownik_bar.php'; endif; ?>

<main id="main" class="dyd-wrap">
<div class="container-fluid py-3" style="max-width:1280px">

<div class="d-flex align-items-center mb-2 gap-2 flex-wrap">
  <h1 class="h4 mb-0 fw-bold"><i class="bi bi-hourglass-split text-primary me-2" aria-hidden="true"></i><?= $staff && $who !== $uid ? 'Godziny prowadzącego' : 'Moje godziny' ?></h1>
  <span class="text-body-secondary small"><?= h($whoName) ?> · <?= h($range['label']) ?></span>
</div>
<?= flash_html() ?>

<section class="card border-0 shadow-sm mb-3" aria-labelledby="gh-q-h">
  <div class="card-header bg-body-tertiary d-flex flex-wrap align-items-center gap-2">
    <h2 class="h6 mb-0 fw-bold" id="gh-q-h"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Liczba dostępnych godzin — <?= $qy ?></h2>
    <span class="btn-group btn-group-sm gh-actions">
      <a class="btn btn-outline-secondary py-0" href="<?= h($q(['y' => $qy - 1])) ?>" aria-label="Rok <?= $qy - 1 ?>">‹</a>
      <a class="btn btn-outline-secondary py-0" href="<?= h($q(['y' => $qy + 1])) ?>" aria-label="Rok <?= $qy + 1 ?>">›</a>
    </span>
    <span class="gh-actions"><?= sc_gran_switch_html(fn($k) => $q(['g' => $k]), $qg) ?></span>
    <?php if ($staff): ?><a class="btn btn-sm btn-primary ms-auto gh-actions" href="kadraGodziny.php?y=<?= $qy ?>&amp;g=<?= h($qg) ?>#p<?= $who ?>"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Ustaw pulę godzin</a><?php endif; ?>
    <?php if ($qrow): ?><a class="btn btn-sm btn-outline-primary <?= $staff ? '' : 'ms-auto ' ?>gh-actions" href="raportyPlanistyExport.php?<?= h(http_build_query(['r' => 'freesum', 'ym' => $qy . '-01', 'g' => $qg, 'iid' => $who, 'fmt' => 'pdf'])) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>PDF z liczbą godzin</a><?php endif; ?>
  </div>
  <?php if (!$qrow || !$qrow['has_avail']): ?>
  <div class="card-body small text-body-secondary">Kierownik nie ustalił jeszcze puli godzin na <?= $qy ?> r.<?= $qrow ? ' Zaplanowane w tym roku: ' . h(sc_hours_fmt($qrow['planned'])) . ' h.' : '' ?></div>
  <?php else: ?>
  <?= sc_hours_table_html($qrow, $qy) ?>
  <div class="card-footer small text-body-secondary">Zaplanowane = lekcje zaplanowane i odbyte oraz konsultacje. Wolne = dostępne minus zaplanowane.</div>
  <?php endif; ?>
  <div class="card-body border-top">
    <h3 class="h6 fw-bold">Plan i wykonanie w miesiącach</h3>
    <?= sc_month_chart_html(sc_month_series($qy, $who), $qy) ?>
    <?php $types = sc_type_hours($who, $qy); if ($types): ?>
    <h3 class="h6 fw-bold mt-3">Według rodzajów zajęć</h3>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><caption class="visually-hidden">Pula i godziny wg rodzajów zajęć w <?= $qy ?> r.</caption>
      <thead class="table-light"><tr><th scope="col">Rodzaj zajęć</th><th scope="col" class="text-end">Pula</th><th scope="col" class="text-end">Zaplanowane</th><th scope="col" class="text-end">Odbyte</th><th scope="col" class="text-end">Wolne</th></tr></thead><tbody>
      <?php foreach ($types as $t): ?><tr><th scope="row" class="fw-normal"><?= h($t['name']) ?></th><td class="text-end"><?= $t['has'] ? h(sc_hours_fmt($t['avail'])) . ' h' : '—' ?></td><td class="text-end"><?= h(sc_hours_fmt($t['planned'])) ?> h</td><td class="text-end"><?= h(sc_hours_fmt($t['held'])) ?> h</td><td class="text-end <?= $t['has'] && $t['free'] < 0 ? 'text-danger fw-bold' : '' ?>"><?= $t['has'] ? h(sc_hours_fmt($t['free'])) . ' h' : '—' ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </div>
  <?php if ($who === $uid): $myReq = sc_hreq_list('', $uid, 10); $STL = ['pending' => ['oczekuje', 'warning'], 'approved' => ['zaakceptowana', 'success'], 'rejected' => ['odrzucona', 'danger']]; ?>
  <div class="card-body border-top gh-actions">
    <h3 class="h6 fw-bold">Poproś o zmianę puli</h3>
    <form method="post" action="godziny.php?y=<?= $qy ?>&amp;g=<?= h($qg) ?>" class="row g-2 align-items-end">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>"><input type="hidden" name="_op" value="hreq">
      <div class="col-sm-3"><label class="form-label small mb-0" for="hr-p">Okres</label><select class="form-select form-select-sm" id="hr-p" name="period"><?php foreach (sc_gran_periods($qg) as $k => $per): ?><option value="<?= $k ?>"><?= h($per['label']) ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-2"><label class="form-label small mb-0" for="hr-h">Godzin (nowa pula)</label><input class="form-control form-control-sm" id="hr-h" name="hours" inputmode="decimal" required></div>
      <div class="col-sm-5"><label class="form-label small mb-0" for="hr-r">Uzasadnienie</label><input class="form-control form-control-sm" id="hr-r" name="reason" maxlength="1000"></div>
      <div class="col-sm-2"><button class="btn btn-sm btn-outline-primary w-100">Wyślij prośbę</button></div>
    </form>
    <?php if ($myReq): ?><ul class="list-unstyled small mt-2 mb-0"><?php foreach ($myReq as $rq): [$sl, $sv] = $STL[$rq['status']] ?? [$rq['status'], 'secondary']; ?>
      <li><span class="badge text-bg-<?= $sv ?>"><?= h($sl) ?></span> <?= h($rq['period_label']) ?>: <?= h(sc_hours_fmt((int)$rq['hours_min'])) ?> h<?= $rq['decision_note'] !== '' ? ' — ' . h($rq['decision_note']) : '' ?></li>
    <?php endforeach; ?></ul><?php endif; ?>
  </div>
  <?php endif; ?>
</section>

<form method="get" class="gh-filters row g-2 align-items-end mb-3" role="search" aria-label="Okres i prowadzący">
  <input type="hidden" name="r" value="<?= h($key) ?>">
  <?php if ($view === 'lista'): ?><input type="hidden" name="v" value="lista"><?php endif; ?>
  <?php if ($staff): ?>
  <div class="col-sm-4 col-lg-3">
    <label class="form-label small mb-0" for="gh-i">Prowadzący</label>
    <select class="form-select form-select-sm" id="gh-i" name="i" onchange="this.form.submit()">
      <?php foreach ($instructors as $ins): ?><option value="<?= (int)$ins['id'] ?>" <?= (int)$ins['id'] === $who ? 'selected' : '' ?>><?= h($ins['name']) ?></option><?php endforeach; ?>
    </select>
  </div>
  <?php endif; ?>
  <div class="col-sm-3 col-lg-2">
    <label class="form-label small mb-0" for="gh-m">Miesiąc</label>
    <div class="input-group input-group-sm">
      <a class="btn btn-outline-secondary" href="<?= h($q(['m' => $prevM, 'from' => null, 'to' => null])) ?>" aria-label="Poprzedni miesiąc">‹</a>
      <input type="month" class="form-control" id="gh-m" name="m" value="<?= h($range['m']) ?>" onchange="this.form.from.value='';this.form.to.value='';this.form.submit()">
      <a class="btn btn-outline-secondary" href="<?= h($q(['m' => $nextM, 'from' => null, 'to' => null])) ?>" aria-label="Następny miesiąc">›</a>
    </div>
  </div>
  <div class="col-sm-2"><label class="form-label small mb-0" for="gh-from">Albo od</label><input type="date" class="form-control form-control-sm" id="gh-from" name="from" value="<?= h($range['m'] === '' ? $range['from'] : '') ?>"></div>
  <div class="col-sm-2"><label class="form-label small mb-0" for="gh-to">do</label><input type="date" class="form-control form-control-sm" id="gh-to" name="to" value="<?= h($range['m'] === '' ? $range['to'] : '') ?>"></div>
  <div class="col-sm-auto"><button class="btn btn-sm btn-outline-primary">Pokaż</button></div>
</form>

<ul class="gh-nav" aria-label="Zestawienia">
  <?php foreach (TiHoursInsights::REPORTS as $k => [$label, $icon]): ?>
  <li><a class="gh-chip <?= $k === $key ? 'is-on' : '' ?>" href="<?= h($q(['r' => $k])) ?>" <?= $k === $key ? 'aria-current="page"' : '' ?>><i class="bi bi-<?= h($icon) ?>" aria-hidden="true"></i><?= h($label) ?></a></li>
  <?php endforeach; ?>
</ul>

<div class="d-flex align-items-center gap-2 flex-wrap mb-2">
  <h2 class="h5 mb-0 fw-bold"><?= h($ds['title']) ?></h2>
  <span class="small text-body-secondary"><?= h(TiHoursInsights::REPORTS[$key][2]) ?></span>
  <div class="gh-actions ms-auto d-flex gap-1 flex-wrap">
    <a class="btn btn-sm btn-outline-secondary" href="<?= h($q(['v' => $view === 'lista' ? null : 'lista'])) ?>"><i class="bi bi-<?= $view === 'lista' ? 'table' : 'list-ul' ?> me-1" aria-hidden="true"></i><?= $view === 'lista' ? 'Widok tabeli' : 'Widok listy' ?></a>
    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Drukuj</button>
    <form method="post" action="godzinyEksport.php" class="d-inline">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>"><input type="hidden" name="r" value="<?= h($key) ?>"><input type="hidden" name="i" value="<?= $who ?>">
      <input type="hidden" name="m" value="<?= h($range['m']) ?>"><input type="hidden" name="from" value="<?= h($range['m'] === '' ? $range['from'] : '') ?>"><input type="hidden" name="to" value="<?= h($range['m'] === '' ? $range['to'] : '') ?>">
      <button class="btn btn-sm btn-outline-secondary" name="fmt" value="csv"><i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>CSV</button>
      <button class="btn btn-sm btn-outline-secondary" name="fmt" value="xlsx"><i class="bi bi-file-earmark-spreadsheet me-1" aria-hidden="true"></i>Excel</button>
    </form>
  </div>
</div>
<p class="small text-body-secondary mb-2"><?= h($ds['subtitle']) ?></p>

<?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div>
<?php elseif (!$ds['rows']): ?><div class="alert alert-secondary">Brak danych dla wybranego okresu.</div>
<?php elseif ($key === 'podsumowanie'): ?>
<ul class="gh-kpi">
  <?php foreach ($ds['rows'] as $row): ?>
  <li><span class="n"><?= h(AnalyticsExport::display($row[1], is_float($row[1]) ? (str_contains($row[0], '(zł)') ? 2 : 1) : 0)) ?></span><span class="l"><?= h($row[0]) ?></span><?php if ($row[2] !== ''): ?><br><span class="c"><?= h($row[2]) ?></span><?php endif; ?></li>
  <?php endforeach; ?>
</ul>
<?php elseif ($view === 'lista'): ?>
<ol class="small">
  <?php foreach (AnalyticsExport::sentences($ds) as $s): ?><li><?= h($s) ?></li><?php endforeach; ?>
</ol>
<?php else: ?>
<?php $max = 0.0; if ($key === 'siatka') foreach ($ds['rows'] as $i => $row) if ($i < count($ds['rows']) - 1) foreach (array_slice($row, 1, 7) as $v) $max = max($max, (float)$v); ?>
<div class="table-responsive">
<table class="table table-sm table-striped align-middle gh-table">
  <caption class="visually-hidden"><?= h($ds['title']) ?> — <?= h($ds['subtitle']) ?></caption>
  <thead><tr><?php foreach ($ds['headers'] as $c => $hd): ?><th scope="col" class="<?= in_array($c, $ds['num'], true) ? 'num' : '' ?>"><?= h($hd) ?></th><?php endforeach; ?></tr></thead>
  <tbody>
  <?php foreach ($ds['rows'] as $i => $row): $isTotal = ($row[0] ?? '') === 'Razem'; ?>
  <tr class="<?= $isTotal ? 'gh-total' : '' ?>">
    <?php foreach ($row as $c => $v): $num = in_array($c, $ds['num'], true); ?>
    <td class="<?= $num ? 'num' : '' ?>">
      <?php if ($key === 'siatka' && !$isTotal && $c >= 1 && $c <= 7 && $v !== null && $max > 0): $a = 0.15 + 0.65 * ((float)$v / $max); ?>
        <span class="gh-heat" style="background:rgba(16,51,92,<?= number_format($a, 2, '.', '') ?>);color:<?= $a > 0.5 ? '#fff' : '#1b2430' ?>"><?= h(AnalyticsExport::display($v, 1)) ?></span>
      <?php else: ?><?= h(AnalyticsExport::display($v, AnalyticsExport::decimals($ds, (int)$c))) ?><?php endif; ?>
    </td>
    <?php endforeach; ?>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php foreach ($ds['notes'] ?? [] as $n): ?><p class="small text-body-secondary mb-1"><i class="bi bi-info-circle me-1" aria-hidden="true"></i><?= h($n) ?></p><?php endforeach; ?>

</div>
</main>
<?php include dirname(__DIR__) . '/kursant/_layout_foot.php'; ?>
