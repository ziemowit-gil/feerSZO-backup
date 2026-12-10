<?php
/**
 * karty30/ti/godzinyLink.php — publiczny podgląd liczby godzin konsultanta / szkoleniowca bez logowania.
 * Tajny link z planisty (Limity i kwalifikacje kadry › Liczba dostępnych godzin › Link). GET: t=<token>, y=rok, g=m|q|h|y (podział), pdf=1.
 * Pokazuje tylko godziny tej jednej osoby: pula na kwartały, zaplanowane, konsultacje, wolne.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/karty30.php';
require_once dirname(__DIR__, 2) . '/modules/ti_scheduler/logic/schedulerExport.php';
require_once dirname(__DIR__, 2) . '/modules/ti_scheduler/ui/hoursTable.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-cache, private');

$token = (string)($_GET['t'] ?? '');
$iid = sc_hours_link_resolve($token);
if (!$iid) { http_response_code(404); }
$y = (int)($_GET['y'] ?? max(2027, (int)date('Y'))); if ($y < 2020 || $y > 2100) $y = max(2027, (int)date('Y'));
$g = sc_gran((string)($_GET['g'] ?? 'q'));

if ($iid && !empty($_GET['pdf'])) {
    $ds = sc_report_dataset('freesum', $y . '-01', 8, $iid, $g);
    $pdf = sc_export_pdf($ds, 'link');
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="godziny_' . $y . '.pdf"'); header('Content-Length: ' . strlen($pdf));
    echo $pdf; exit;
}

$row = null; $name = '';
if ($iid) {
    foreach (sc_report_period_free($y, $g) as $r) if ($r['instructor_id'] === $iid) $row = $r;
    $name = (string)(db_one("SELECT name FROM users WHERE id=?", [$iid])['name'] ?? '');
}
$fh = 'sc_hours_fmt';
$u = fn(int $yy, string $gg = '') => 'godzinyLink.php?t=' . urlencode($token) . '&y=' . $yy . '&g=' . ($gg ?: $g);
?><!DOCTYPE html>
<html lang="pl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Liczba godzin<?= $name !== '' ? ' — ' . h($name) : '' ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" onerror="this.onerror=null;this.href='assets/vendor/bootstrap-5.3.3.min.css'">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
</head>
<body class="bg-body-tertiary">
<main id="main" class="container py-4" style="max-width:820px">
<?php if (!$iid): ?>
  <h1 class="h4">Link jest nieaktywny</h1>
  <p>Ten link wygasł albo został wyłączony. Poproś kierownika o nowy.</p>
<?php else: ?>
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <h1 class="h4 mb-0"><i class="bi bi-hourglass-split text-primary me-2" aria-hidden="true"></i>Liczba godzin — <?= $y ?></h1>
    <span class="text-body-secondary"><?= h($name) ?></span>
    <nav class="btn-group btn-group-sm ms-auto" aria-label="Rok">
      <a class="btn btn-outline-secondary" href="<?= h($u($y - 1)) ?>" aria-label="Rok <?= $y - 1 ?>">‹</a>
      <a class="btn btn-outline-secondary" href="<?= h($u($y + 1)) ?>" aria-label="Rok <?= $y + 1 ?>">›</a>
    </nav>
    <?= sc_gran_switch_html(fn($k) => $u($y, $k), $g) ?>
    <a class="btn btn-primary btn-sm" href="<?= h($u($y) . '&pdf=1') ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>PDF</a>
  </div>
  <?php if (!$row || !$row['has_avail']): ?>
  <div class="alert alert-secondary">Pula godzin na <?= $y ?> r. nie jest jeszcze ustalona.<?= $row ? ' Zaplanowane w tym roku: ' . h($fh($row['planned'])) . ' h.' : '' ?></div>
  <?php else: ?>
  <div class="bg-white border rounded"><?= sc_hours_table_html($row, $y) ?></div>
  <p class="small text-body-secondary mt-2">Zaplanowane = lekcje zaplanowane i odbyte oraz konsultacje. Wolne = dostępne minus zaplanowane. Stan na <?= date('d.m.Y H:i') ?>.</p>
  <?php endif; ?>
<?php endif; ?>
</main>
</body>
</html>
