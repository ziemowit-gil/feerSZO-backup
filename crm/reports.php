<?php
/**
 * crm/reports.php — konstruktor raportów: wybór źródła, grupowania, miary i filtrów,
 * wynik jako wykres i tabela, eksport CSV, zapis, udostępnienie i przypięcie do Pulpitu.
 *   ?id=N       — otwórz zapisany raport
 *   ?csv=1      — pobierz wynik jako CSV (z bieżącymi parametrami)
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm_perms.php';
require_once dirname(__DIR__) . '/includes/crm_reports.php';

require_login();
crm_require('contacts', 'read');
crm_reports_migrate();

$PAGE_TITLE = 'Raporty';
$self    = APP_URL . '/crm/reports.php';
$sources = crm_report_sources();
$uid     = (int)(current_user()['id'] ?? 0);

/* ── Zapis / usuwanie / przypinanie ─────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op  = (string)($_POST['_op'] ?? '');
    $rid = (int)($_POST['id'] ?? 0);
    $own = $rid ? crm_report_get($rid) : null;
    if ($op === 'save') {
        $cfg  = crm_report_normalize($_POST);
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150) ?: 'Raport: ' . $sources[$cfg['source']]['label'];
        $data = ['name' => $name, 'config' => json_encode($cfg, JSON_UNESCAPED_UNICODE),
                 'shared' => !empty($_POST['shared']) ? 1 : 0, 'pinned' => !empty($_POST['pinned']) ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')];
        if ($own && $own['mine'] && empty($_POST['as_new'])) {
            crm_update('crm_reports', $data, $rid);
        } else {
            $rid = crm_insert('crm_reports', $data + ['owner_id' => $uid, 'created_at' => date('Y-m-d H:i:s')]);
        }
        flash_set('success', 'Zapisano raport „' . $name . '”.');
        header('Location: ' . $self . '?id=' . $rid);
        exit;
    }
    if ($op === 'delete' && $own && $own['mine']) {
        crm_db()->prepare("DELETE FROM crm_reports WHERE id=?")->execute([$rid]);
        flash_set('success', 'Usunięto raport.');
    }
    if ($op === 'pin' && $own && $own['mine']) {
        crm_update('crm_reports', ['pinned' => (int)$own['pinned'] ? 0 : 1], $rid);
        flash_set('success', (int)$own['pinned'] ? 'Odpięto z Pulpitu.' : 'Przypięto do Pulpitu.');
    }
    header('Location: ' . $self . ($op !== 'delete' && $rid ? '?id=' . $rid : ''));
    exit;
}

/* ── Bieżąca konfiguracja ───────────────────────────────────────────────── */
$report = !empty($_GET['id']) ? crm_report_get((int)$_GET['id']) : null;
$has_q  = isset($_GET['source']);
$cfg    = $has_q ? crm_report_normalize($_GET) : ($report['cfg'] ?? crm_report_normalize(['source' => 'donations', 'period' => 'month', 'metric' => 'sum', 'last_days' => 365]));
$res    = crm_report_run($cfg);
$src    = $sources[$cfg['source']];

if (!empty($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="raport-' . $cfg['source'] . '-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $res['cols'], ';');
    foreach ($res['rows'] as $r) {
        $line = [$r['label']];
        if (count($res['cols']) === 3) $line[] = $r['label2'];
        $line[] = str_replace('.', ',', (string)round($r['value'], 2));
        fputcsv($out, $line, ';');
    }
    exit;
}

$mine = crm_reports_visible();
$qs   = fn(array $extra = []) => http_build_query(array_merge(['id' => $report['id'] ?? null], $cfg, $extra));

include __DIR__ . '/includes/header_crm.php';
?>
<div class="container-fluid px-0">
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <h1 class="h5 mb-0 me-auto"><i class="bi bi-bar-chart-line me-2" aria-hidden="true"></i><?= $report ? h((string)$report['name']) : 'Nowy raport' ?></h1>
    <a href="<?= $self ?>?source=contacts" class="btn btn-outline-secondary btn-sm">Nowy raport</a>
  </div>
  <?= flash_get() ?>

  <div class="row g-3">
    <!-- Zapisane raporty -->
    <nav class="col-lg-3" aria-labelledby="r_saved">
      <div class="card"><div class="card-body">
        <h2 id="r_saved" class="h6">Zapisane raporty</h2>
        <?php if (!$mine): ?><p class="small text-body-secondary mb-0">Brak. Ustaw raport i kliknij „Zapisz”.</p><?php else: ?>
        <ul class="list-unstyled small mb-0">
          <?php foreach ($mine as $m): ?>
          <li class="py-1 border-bottom d-flex gap-1 align-items-center">
            <a href="<?= $self ?>?id=<?= (int)$m['id'] ?>" class="me-auto<?= ($report['id'] ?? 0) == $m['id'] ? ' fw-semibold' : '' ?>"<?= ($report['id'] ?? 0) == $m['id'] ? ' aria-current="page"' : '' ?>><?= h((string)$m['name']) ?></a>
            <?php if ((int)$m['pinned']): ?><i class="bi bi-pin-angle-fill" title="Na Pulpicie" aria-label="Na Pulpicie"></i><?php endif; ?>
            <?php if ((int)$m['shared']): ?><i class="bi bi-people" title="Udostępniony zespołowi" aria-label="Udostępniony zespołowi"></i><?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul><?php endif; ?>
      </div></div>
    </nav>

    <div class="col-lg-9">
      <!-- Konstruktor -->
      <form method="get" class="card mb-3" id="r_form" aria-labelledby="r_build"><div class="card-body">
        <h2 id="r_build" class="h6">Ustawienia raportu</h2>
        <?php if ($report): ?><input type="hidden" name="id" value="<?= (int)$report['id'] ?>"><?php endif; ?>
        <div class="row g-2">
          <div class="col-md-4">
            <label for="r_source" class="form-label small mb-1">Źródło danych</label>
            <select id="r_source" name="source" class="form-select form-select-sm" onchange="this.form.querySelectorAll('[data-src-dep]').forEach(e=>e.value='');this.form.submit()">
              <?php foreach ($sources as $k => $s): ?><option value="<?= $k ?>"<?= $cfg['source'] === $k ? ' selected' : '' ?>><?= h($s['label']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label for="r_metric" class="form-label small mb-1">Miara</label>
            <select id="r_metric" name="metric" class="form-select form-select-sm" data-src-dep>
              <?php foreach ($src['metrics'] as $k => $m): ?><option value="<?= $k ?>"<?= $cfg['metric'] === $k ? ' selected' : '' ?>><?= h($m[0]) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label for="r_period" class="form-label small mb-1">Podział w czasie (<?= h(mb_strtolower($src['date_label'])) ?>)</label>
            <select id="r_period" name="period" class="form-select form-select-sm">
              <?php foreach (CRM_REPORT_PERIODS as $k => $l): ?><option value="<?= $k ?>"<?= $cfg['period'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label for="r_dim" class="form-label small mb-1">Grupuj według</label>
            <select id="r_dim" name="dim" class="form-select form-select-sm" data-src-dep>
              <option value="">— bez grupowania —</option>
              <?php foreach ($src['dims'] as $k => $dd): ?><option value="<?= $k ?>"<?= $cfg['dim'] === $k ? ' selected' : '' ?>><?= h($dd[0]) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label for="r_dim2" class="form-label small mb-1">…i dodatkowo według</label>
            <select id="r_dim2" name="dim2" class="form-select form-select-sm" data-src-dep>
              <option value="">—</option>
              <?php foreach ($src['dims'] as $k => $dd): ?><option value="<?= $k ?>"<?= $cfg['dim2'] === $k ? ' selected' : '' ?>><?= h($dd[0]) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label for="r_last" class="form-label small mb-1">Okres</label>
            <select id="r_last" name="last_days" class="form-select form-select-sm">
              <?php foreach ([0 => 'wg dat poniżej / cały czas', 30 => 'ostatnie 30 dni', 90 => 'ostatnie 90 dni', 365 => 'ostatnie 12 miesięcy', 730 => 'ostatnie 2 lata'] as $k => $l): ?>
              <option value="<?= $k ?>"<?= $cfg['last_days'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-6 col-md-3"><label for="r_from" class="form-label small mb-1">Od</label>
            <input type="date" id="r_from" name="from" class="form-control form-control-sm" value="<?= h($cfg['from']) ?>"></div>
          <div class="col-6 col-md-3"><label for="r_to" class="form-label small mb-1">Do</label>
            <input type="date" id="r_to" name="to" class="form-control form-control-sm" value="<?= h($cfg['to']) ?>"></div>
          <div class="col-6 col-md-3"><label for="r_chart" class="form-label small mb-1">Widok</label>
            <select id="r_chart" name="chart" class="form-select form-select-sm">
              <?php foreach (CRM_REPORT_CHARTS as $k => $l): ?><option value="<?= $k ?>"<?= $cfg['chart'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
            </select></div>
          <div class="col-6 col-md-3"><label for="r_sort" class="form-label small mb-1">Sortuj</label>
            <select id="r_sort" name="sort" class="form-select form-select-sm">
              <option value="value"<?= $cfg['sort'] === 'value' ? ' selected' : '' ?>>od największej wartości</option>
              <option value="label"<?= $cfg['sort'] === 'label' ? ' selected' : '' ?>>alfabetycznie</option>
            </select></div>
        </div>

        <fieldset class="mt-3">
          <legend class="small fw-semibold mb-1">Filtry</legend>
          <?php $fl = $cfg['filters']; $fl[] = ['dim' => '', 'op' => 'eq', 'value' => '']; foreach ($fl as $i => $f): ?>
          <div class="d-flex gap-2 mb-1 flex-wrap">
            <select name="filters[<?= $i ?>][dim]" class="form-select form-select-sm w-auto" aria-label="Filtr <?= $i + 1 ?>: pole" data-src-dep>
              <option value="">— pole —</option>
              <?php foreach ($src['dims'] as $k => $dd): ?><option value="<?= $k ?>"<?= $f['dim'] === $k ? ' selected' : '' ?>><?= h($dd[0]) ?></option><?php endforeach; ?>
            </select>
            <select name="filters[<?= $i ?>][op]" class="form-select form-select-sm w-auto" aria-label="Filtr <?= $i + 1 ?>: warunek">
              <option value="eq"<?= $f['op'] === 'eq' ? ' selected' : '' ?>>równa się</option>
              <option value="ne"<?= $f['op'] === 'ne' ? ' selected' : '' ?>>różne od</option>
            </select>
            <input name="filters[<?= $i ?>][value]" class="form-control form-control-sm w-auto" value="<?= h($f['value']) ?>" aria-label="Filtr <?= $i + 1 ?>: wartość" placeholder="wartość, np. (brak)">
          </div>
          <?php endforeach; ?>
          <p class="small text-body-secondary mb-0">Wartość wpisz tak, jak jest zapisana w bazie (np. status <code>open</code>, kanał <code>przelew</code>). Puste pola: <code>(brak)</code>.</p>
        </fieldset>
        <div class="mt-3 d-flex gap-2 flex-wrap">
          <button class="btn btn-primary btn-sm">Pokaż wynik</button>
          <a class="btn btn-outline-secondary btn-sm" href="<?= $self ?>?<?= h($qs(['csv' => 1])) ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>CSV</a>
        </div>
      </div></form>

      <!-- Wynik -->
      <section class="card mb-3" aria-labelledby="r_res"><div class="card-body">
        <h2 id="r_res" class="h6"><?= h($res['metric_label']) ?> — <?= h($src['label']) ?>
          <?php if ($res['total'] && !$res['error']): ?><span class="text-body-secondary fw-normal">· razem <?= h(crm_report_fmt($res['total'], $res['metric_label'])) ?></span><?php endif; ?></h2>
        <?php if ($res['error']): ?>
        <div class="alert alert-danger small"><?= h($res['error']) ?></div>
        <?php elseif (!$res['rows']): ?>
        <p class="small text-body-secondary mb-0">Brak danych dla tych ustawień.</p>
        <?php else: ?>
          <?php if ($cfg['chart'] === 'bar') echo crm_report_bars_html($res, 20); ?>
          <details class="mt-2"<?= $cfg['chart'] === 'table' ? ' open' : '' ?>><summary class="small">Tabela (<?= count($res['rows']) ?> wierszy)</summary>
          <div class="table-responsive mt-2"><table class="table table-sm small mb-0">
            <thead><tr><?php foreach ($res['cols'] as $i => $c): ?><th scope="col"<?= $i === count($res['cols']) - 1 ? ' class="text-end"' : '' ?>><?= h($c) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($res['rows'] as $r): ?>
              <tr><td><?= h($r['label']) ?></td><?php if (count($res['cols']) === 3): ?><td><?= h($r['label2']) ?></td><?php endif; ?>
                <td class="text-end"><?= h(crm_report_fmt($r['value'], $res['metric_label'])) ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div></details>
        <?php endif; ?>
      </div></section>

      <!-- Zapis -->
      <section class="card" aria-labelledby="r_save"><div class="card-body">
        <h2 id="r_save" class="h6">Zapisz raport</h2>
        <form method="post" class="row g-2 align-items-end"><?= csrf_field() ?>
          <input type="hidden" name="_op" value="save">
          <?php if ($report): ?><input type="hidden" name="id" value="<?= (int)$report['id'] ?>"><?php endif; ?>
          <?php foreach ($cfg as $k => $v): if ($k === 'filters') continue; ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$v) ?>"><?php endforeach; ?>
          <?php foreach ($cfg['filters'] as $i => $f): foreach ($f as $fk => $fv): ?><input type="hidden" name="filters[<?= $i ?>][<?= h($fk) ?>]" value="<?= h($fv) ?>"><?php endforeach; endforeach; ?>
          <div class="col-md-5"><label for="r_name" class="form-label small mb-1">Nazwa</label>
            <input id="r_name" name="name" class="form-control form-control-sm" value="<?= h((string)($report['name'] ?? '')) ?>" placeholder="np. Darowizny miesięcznie"></div>
          <div class="col-md-7 d-flex gap-3 flex-wrap align-items-center">
            <div class="form-check"><input class="form-check-input" type="checkbox" name="pinned" value="1" id="r_pin"<?= !empty($report['pinned']) ? ' checked' : '' ?>><label class="form-check-label small" for="r_pin">Na Pulpicie</label></div>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="shared" value="1" id="r_sh"<?= !empty($report['shared']) ? ' checked' : '' ?>><label class="form-check-label small" for="r_sh">Udostępnij zespołowi</label></div>
            <?php if ($report && $report['mine']): ?>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="as_new" value="1" id="r_new"><label class="form-check-label small" for="r_new">Zapisz jako nowy</label></div>
            <?php endif; ?>
            <button class="btn btn-outline-primary btn-sm"><?= $report && $report['mine'] ? 'Zapisz zmiany' : 'Zapisz' ?></button>
          </div>
        </form>
        <?php if ($report && $report['mine']): ?>
        <form method="post" class="mt-2" onsubmit="return confirm('Usunąć raport „<?= h(addslashes((string)$report['name'])) ?>”?')"><?= csrf_field() ?>
          <input type="hidden" name="_op" value="delete"><input type="hidden" name="id" value="<?= (int)$report['id'] ?>">
          <button class="btn btn-link btn-sm text-danger p-0">Usuń raport</button>
        </form>
        <?php endif; ?>
      </div></section>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer_crm.php'; ?>
