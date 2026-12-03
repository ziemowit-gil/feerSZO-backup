<?php
/**
 * crm/donations/donors.php — darczyńcy: historia, segmenty (LYBUNT/SYBUNT), podziękowania.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/donors.php';

require_login();
crm_require('donations', 'read');
require_module_enabled('donations_enabled', 'Moduł Darowizny');
crm_migrate();
donors_migrate();

$PAGE_TITLE = 'Darczyńcy';
$can_write  = is_admin() || can_write('crm');
$year       = (int)date('Y');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_write) {
    csrf_check();
    if (($_POST['_op'] ?? '') === 'thank') {
        $all = donors_all($year, ($_POST['hh'] ?? '1') === '1');
        $ids = [];
        foreach ((array)($_POST['keys'] ?? []) as $k) {
            if (isset($all[$k])) $ids = array_merge($ids, $all[$k]['unthanked_ids']);
        }
        $how = array_key_exists($_POST['how'] ?? '', DONOR_THANK_METHODS) ? (string)$_POST['how'] : '';
        $n = donors_mark_thanked($ids, $how);
        flash_set('success', $n ? "Zapisano podziękowanie za {$n} " . ($n === 1 ? 'wpłatę' : 'wpłat') . '.' : 'Nic do oznaczenia.');
    }
    $back = (string)($_POST['back'] ?? '');
    if (preg_match('#^/crm/[A-Za-z0-9_/.\-]+\.php(\?[A-Za-z0-9_=&%\-]*)?(\#[a-z0-9\-]+)?$#', $back)) {
        header('Location: ' . APP_URL . $back);
        exit;
    }
    header('Location: ' . APP_URL . '/crm/donations/donors.php?' . http_build_query(array_filter([
        'seg' => (string)($_POST['seg'] ?? ''), 'q' => (string)($_POST['q'] ?? ''), 'thank' => (string)($_POST['thank'] ?? ''),
    ])));
    exit;
}

$seg   = (string)($_GET['seg'] ?? '');
$q     = mb_strtolower(trim((string)($_GET['q'] ?? '')), 'UTF-8');
$thank = ($_GET['thank'] ?? '') === '1';
$sort  = (string)($_GET['sort'] ?? 'last');
$by_hh = ($_GET['hh'] ?? '1') === '1';

$all = donors_all($year, $by_hh);
$counts = array_fill_keys(array_keys(DONOR_SEGMENTS), 0);
$sums   = array_fill_keys(array_keys(DONOR_SEGMENTS), 0.0);
$recurring = 0; $to_thank = 0;
foreach ($all as $d) {
    if ($d['segment']) { $counts[$d['segment']]++; $sums[$d['segment']] += $d['prev_total'] ?: $d['year_total']; }
    if ($d['recurring']) $recurring++;
    if ($d['unthanked'] > 0) $to_thank++;
}

$rows = array_filter($all, function ($d) use ($seg, $q, $thank) {
    if ($seg === 'cykliczni') { if (!$d['recurring']) return false; }
    elseif ($seg !== '' && $d['segment'] !== $seg) return false;
    if ($thank && $d['unthanked'] === 0) return false;
    if ($q !== '' && !str_contains(mb_strtolower($d['name'], 'UTF-8'), $q)) return false;
    return true;
});
$sorters = [
    'last'  => fn($a, $b) => strcmp((string)$b['last'], (string)$a['last']),
    'total' => fn($a, $b) => $b['total'] <=> $a['total'],
    'count' => fn($a, $b) => $b['count'] <=> $a['count'],
    'name'  => fn($a, $b) => strcoll(mb_strtolower($a['name']), mb_strtolower($b['name'])),
];
uasort($rows, $sorters[$sort] ?? $sorters['last']);

// Eksport CSV bieżącego widoku (np. lista LYBUNT do kampanii przypominającej)
if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="darczyncy-' . ($seg ?: 'wszyscy') . '-' . date('Ymd') . '.csv"');
    $fh = fopen('php://output', 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, ['Darczyńca', 'Kartoteka CRM', 'Segment', 'Cykliczny', 'Suma łączna', 'Wpłat', 'Pierwsza', 'Ostatnia',
                  "Suma {$year}", 'Suma ' . ($year - 1), 'Największa', 'Do podziękowania'], ';');
    foreach ($rows as $d) {
        fputcsv($fh, [$d['name'], $d['contact_id'] ?: '', DONOR_SEGMENTS[$d['segment']]['label'] ?? '', $d['recurring'] ? 'tak' : '',
            number_format($d['total'], 2, ',', ''), $d['count'], $d['first'], $d['last'],
            number_format($d['year_total'], 2, ',', ''), number_format($d['prev_total'], 2, ',', ''),
            number_format($d['largest'], 2, ',', ''), $d['unthanked']], ';');
    }
    exit;
}

$money = fn(float $v) => number_format($v, 2, ',', ' ');
$dmy   = fn(?string $d) => $d ? date('d.m.Y', strtotime($d)) : '—';
$qs    = fn(array $over) => '?' . http_build_query(array_filter(array_merge(['seg' => $seg, 'q' => $_GET['q'] ?? '', 'thank' => $thank ? '1' : '', 'sort' => $sort, 'hh' => $by_hh ? '' : '0'], $over)));

include dirname(__DIR__) . '/includes/header_crm.php';
?>
<div class="container-fluid px-0">
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <h1 class="h5 mb-0 me-auto"><i class="bi bi-people me-2" aria-hidden="true"></i>Darczyńcy
      <span class="badge bg-secondary"><?= count($all) ?></span></h1>
    <a href="<?= APP_URL ?>/crm/donations/index.php" class="btn btn-outline-secondary btn-sm">
      <i class="bi bi-gift me-1" aria-hidden="true"></i>Rejestr darowizn</a>
    <a href="<?= h($qs(['format' => 'csv'])) ?>" class="btn btn-outline-secondary btn-sm">
      <i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>Pobierz CSV</a>
  </div>

  <?= flash_get() ?>

  <nav aria-label="Segmenty darczyńców" class="mb-3">
    <div class="d-flex flex-wrap gap-2">
      <a href="<?= h($qs(['seg' => ''])) ?>" class="btn btn-sm <?= $seg === '' ? 'btn-dark' : 'btn-outline-secondary' ?>"
         <?= $seg === '' ? 'aria-current="page"' : '' ?>>Wszyscy · <?= count($all) ?></a>
      <?php foreach (DONOR_SEGMENTS as $k => $s): ?>
      <a href="<?= h($qs(['seg' => $k])) ?>" title="<?= h($s['hint']) ?>"
         class="btn btn-sm <?= $seg === $k ? 'btn-dark' : 'btn-outline-secondary' ?>" <?= $seg === $k ? 'aria-current="page"' : '' ?>>
        <span aria-hidden="true" style="display:inline-block;width:.6rem;height:.6rem;border-radius:50%;background:<?= $s['color'] ?>"></span>
        <?= h($s['label']) ?> · <?= $counts[$k] ?>
        <span class="visually-hidden">(<?= h($s['hint']) ?>)</span>
      </a>
      <?php endforeach; ?>
      <a href="<?= h($qs(['seg' => 'cykliczni'])) ?>" title="co najmniej 3 wpłaty mniej więcej co miesiąc w ostatnim roku"
         class="btn btn-sm <?= $seg === 'cykliczni' ? 'btn-dark' : 'btn-outline-secondary' ?>">
        <i class="bi bi-arrow-repeat" aria-hidden="true"></i> Cykliczni · <?= $recurring ?></a>
    </div>
  </nav>

  <?php if ($seg === 'lybunt' && $counts['lybunt']): ?>
  <div class="alert alert-warning py-2 px-3 small">
    <strong><?= $counts['lybunt'] ?></strong> darczyńców wpłaciło w <?= $year - 1 ?> r., a w <?= $year ?> r. jeszcze nie
    (łącznie <?= h($money($sums['lybunt'])) ?> zł w <?= $year - 1 ?> r.). To najlepsza lista do przypomnienia — pobierz CSV
    albo dodaj ich do grupy i wyślij wiadomość z CRM.
  </div>
  <?php endif; ?>

  <form method="get" class="card mb-3">
    <div class="card-body py-2 row g-2 align-items-end">
      <input type="hidden" name="seg" value="<?= h($seg) ?>">
      <div class="col">
        <label class="form-label small mb-1" for="dr_q">Szukaj darczyńcy</label>
        <input type="search" name="q" id="dr_q" class="form-control form-control-sm" value="<?= h($_GET['q'] ?? '') ?>">
      </div>
      <div class="col-auto">
        <label class="form-label small mb-1" for="dr_sort">Kolejność</label>
        <select name="sort" id="dr_sort" class="form-select form-select-sm">
          <?php foreach (['last' => 'ostatnia wpłata', 'total' => 'suma łączna', 'count' => 'liczba wpłat', 'name' => 'nazwa'] as $k => $l): ?>
          <option value="<?= $k ?>" <?= $sort === $k ? 'selected' : '' ?>><?= $l ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto form-check mb-1 ms-2">
        <input type="checkbox" class="form-check-input" name="thank" value="1" id="dr_thank" <?= $thank ? 'checked' : '' ?>>
        <label class="form-check-label small" for="dr_thank">Tylko bez podziękowania (<?= $to_thank ?>)</label>
      </div>
      <div class="col-auto form-check mb-1 ms-2">
        <input type="hidden" name="hh" value="0">
        <input type="checkbox" class="form-check-input" name="hh" value="1" id="dr_hh" <?= $by_hh ? 'checked' : '' ?>>
        <label class="form-check-label small" for="dr_hh">Łącz gospodarstwa domowe</label>
      </div>
      <div class="col-auto"><button class="btn btn-outline-secondary btn-sm">Pokaż</button></div>
    </div>
  </form>

  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="_op" value="thank">
    <input type="hidden" name="seg" value="<?= h($seg) ?>">
    <input type="hidden" name="q" value="<?= h($_GET['q'] ?? '') ?>">
    <input type="hidden" name="thank" value="<?= $thank ? '1' : '' ?>">
    <input type="hidden" name="hh" value="<?= $by_hh ? '1' : '0' ?>">
    <div class="card">
      <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
          <caption class="visually-hidden">Darczyńcy — suma wpłat, segment i podziękowania</caption>
          <thead class="table-light">
            <tr>
              <?php if ($can_write): ?><th style="width:2rem"><span class="visually-hidden">Zaznacz</span></th><?php endif; ?>
              <th>Darczyńca</th>
              <th>Segment</th>
              <th class="text-end">Suma łączna</th>
              <th class="text-end">Wpłat</th>
              <th>Pierwsza</th>
              <th>Ostatnia</th>
              <th class="text-end"><?= $year ?></th>
              <th class="text-end"><?= $year - 1 ?></th>
              <th>Podziękowanie</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
            <tr><td colspan="10" class="text-muted small py-4 text-center">Brak darczyńców dla wybranych kryteriów.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $d): $s = DONOR_SEGMENTS[$d['segment']] ?? null; $cid = 'dk_' . md5($d['key']); ?>
            <tr>
              <?php if ($can_write): ?>
              <td><?php if ($d['unthanked']): ?>
                <input type="checkbox" class="form-check-input" name="keys[]" value="<?= h($d['key']) ?>" id="<?= $cid ?>"
                       aria-label="Zaznacz: <?= h($d['name']) ?>">
              <?php endif; ?></td>
              <?php endif; ?>
              <td>
                <?php if (!empty($d['household_id'])): ?>
                <a href="<?= APP_URL ?>/crm/households.php?id=<?= (int)$d['household_id'] ?>"><i class="bi bi-house-heart me-1" aria-hidden="true"></i><?= h($d['name']) ?></a>
                <?php elseif ($d['contact_id']): ?>
                <a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= $d['contact_id'] ?>#crm-section-donations"><?= h($d['name']) ?></a>
                <?php else: ?><?= h($d['name']) ?> <span class="text-body-secondary small">(bez kartoteki)</span><?php endif; ?>
                <?php if ($d['recurring']): ?>
                <span class="small text-body-secondary ms-1"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> cykliczny</span>
                <?php endif; ?>
              </td>
              <td class="small"><?php if ($s): ?>
                <span aria-hidden="true" style="display:inline-block;width:.55rem;height:.55rem;border-radius:50%;background:<?= $s['color'] ?>"></span>
                <span title="<?= h($s['hint']) ?>"><?= h($s['label']) ?></span>
              <?php else: ?>—<?php endif; ?></td>
              <td class="text-end"><?= h($money($d['total'])) ?> zł</td>
              <td class="text-end"><?= $d['count'] ?></td>
              <td class="small"><?= h($dmy($d['first'])) ?></td>
              <td class="small"><?= h($dmy($d['last'])) ?></td>
              <td class="text-end small"><?= $d['year_total'] > 0 ? h($money($d['year_total'])) : '—' ?></td>
              <td class="text-end small"><?= $d['prev_total'] > 0 ? h($money($d['prev_total'])) : '—' ?></td>
              <td class="small"><?= $d['unthanked']
                    ? '<span class="text-danger-emphasis"><i class="bi bi-envelope-exclamation me-1" aria-hidden="true"></i>do podziękowania: ' . $d['unthanked'] . '</span>'
                    : '<span class="text-success-emphasis"><i class="bi bi-check2 me-1" aria-hidden="true"></i>podziękowano</span>' ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($can_write && $to_thank): ?>
      <div class="card-footer d-flex flex-wrap align-items-center gap-2">
        <label for="dr_how" class="small mb-0">Podziękowano zaznaczonym:</label>
        <select name="how" id="dr_how" class="form-select form-select-sm" style="width:auto">
          <?php foreach (DONOR_THANK_METHODS as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-sm btn-crm-primary"><i class="bi bi-check2-all me-1" aria-hidden="true"></i>Zapisz podziękowanie</button>
      </div>
      <?php endif; ?>
    </div>
  </form>

  <p class="text-muted small mt-3 mb-0">
    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
    Darczyńcy bez kartoteki są łączeni po nazwie z darowizny. Segment liczony jest względem roku <?= $year ?>.
    „Cykliczny” to co najmniej 3 wpłaty pieniężne mniej więcej co miesiąc w ostatnich 13 miesiącach.
  </p>
</div>
<?php include dirname(__DIR__) . '/includes/footer_crm.php'; ?>
