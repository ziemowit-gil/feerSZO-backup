<?php
/**
 * crm/pipeline/index.php — lejek szans: tablica etapów i prognoza wpływów.
 *
 * Karty przeciąga się myszą między kolumnami; bez myszy każda karta ma pole
 * „Etap” (zmiana zapisuje się od razu), więc tablica działa z klawiatury
 * i czytnikiem ekranu.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_pipeline.php';

require_login();
crm_require('offers', 'read');
crm_pipeline_migrate();

$PAGE_TITLE = 'Lejek szans';
$can_write  = crm_can('offers', 'write');
$stages     = crm_pipeline_stages();
$f = [
    'type'     => array_key_exists($_GET['type'] ?? '', CRM_PIPELINE_TYPES) ? (string)$_GET['type'] : '',
    'owner_id' => (int)($_GET['owner'] ?? 0),
    'q'        => trim((string)($_GET['q'] ?? '')),
];
$rows     = crm_opportunities($f);
$forecast = crm_pipeline_forecast($rows);
$by_stage = array_fill_keys(array_keys($stages), []);
foreach ($rows as $r) if (isset($by_stage[$r['stage']])) $by_stage[$r['stage']][] = $r;

$users = [];
try { $users = db_all("SELECT id, name FROM users WHERE is_active=1 ORDER BY name"); }
catch (\Throwable $e) { try { $users = db_all("SELECT id, name FROM users ORDER BY name"); } catch (\Throwable $e2) {} }

$zl  = fn(float $v) => number_format($v, 0, ',', ' ') . ' zł';
$mon = ['01'=>'sty','02'=>'lut','03'=>'mar','04'=>'kwi','05'=>'maj','06'=>'cze','07'=>'lip','08'=>'sie','09'=>'wrz','10'=>'paź','11'=>'lis','12'=>'gru'];
$max_month = max(1.0, ...array_values(array_map(fn($m) => (float)$m["amount"], $forecast["months"])));   // klucze to miesiące: bez array_values PHP bierze je za argumenty nazwane
$today = date('Y-m-d');

include dirname(__DIR__) . '/includes/header_crm.php';
?>
<style>
.pl-board{display:grid;grid-auto-flow:column;grid-auto-columns:minmax(15rem,1fr);gap:.75rem;overflow-x:auto;padding-bottom:.5rem}
.pl-col{background:var(--crm-bg-soft,#F3F4F6);border-radius:.5rem;display:flex;flex-direction:column;min-height:12rem}
.pl-col__hd{padding:.6rem .75rem;border-top:4px solid var(--pl-c);border-radius:.5rem .5rem 0 0}
.pl-col__hd h2{font-size:.9rem;margin:0;font-weight:600}
.pl-col__sum{font-size:.78rem;color:#374151}
.pl-list{list-style:none;margin:0;padding:.5rem;display:flex;flex-direction:column;gap:.5rem;flex:1}
.pl-list.is-over{outline:2px dashed var(--pl-c);outline-offset:-4px}
.pl-card{background:#fff;border-radius:.4rem;padding:.55rem .65rem;box-shadow:0 1px 2px rgba(0,0,0,.08);cursor:grab}
.pl-card:focus-within{outline:2px solid #0176D3;outline-offset:1px}
.pl-card.is-dragging{opacity:.5}
.pl-card__t{font-weight:600;font-size:.86rem;color:#111827;text-decoration:none}
.pl-card__t:hover{text-decoration:underline}
.pl-card__m{font-size:.76rem;color:#374151}
.pl-card__late{color:#B91C1C;font-weight:600}
.pl-card select{font-size:.72rem;padding:.1rem 1.6rem .1rem .4rem}
.pl-fc{display:flex;align-items:flex-end;gap:.5rem;height:7rem}
.pl-fc__bar{flex:1;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;font-size:.72rem;color:#374151}
.pl-fc__bar span.b{width:100%;background:#BFDBFE;border-radius:.25rem .25rem 0 0;position:relative}
.pl-fc__bar span.w{position:absolute;bottom:0;left:0;right:0;background:#0176D3;border-radius:.25rem .25rem 0 0}
@media (prefers-color-scheme: dark){.pl-card{background:#1F2937}.pl-card__t{color:#F9FAFB}.pl-card__m,.pl-col__sum,.pl-fc__bar{color:#D1D5DB}}
</style>
<div class="container-fluid px-0">
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <h1 class="h5 mb-0 me-auto"><i class="bi bi-funnel me-2" aria-hidden="true"></i>Lejek szans</h1>
    <?php if ($can_write): ?>
    <a href="<?= APP_URL ?>/crm/pipeline/form.php<?= $f['type'] ? '?type=' . h($f['type']) : '' ?>" class="btn btn-crm-primary btn-sm">
      <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Nowa szansa</a>
    <?php endif; ?>
  </div>
  <?= flash_get() ?>

  <div class="row g-2 mb-3">
    <?php foreach ([
      ['W lejku (otwarte)', $zl($forecast['open_amount']), 'bi-funnel'],
      ['Prognoza ważona', $zl($forecast['open_weighted']), 'bi-graph-up', 'suma kwot × prawdopodobieństwo'],
      ['Pozyskane w ' . date('Y'), $zl($forecast['won_year']), 'bi-trophy'],
      ['Termin minął', $zl($forecast['overdue']['amount']), 'bi-alarm', 'otwarte szanse z datą w przeszłości'],
    ] as $k): ?>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body py-2 px-3">
      <div class="text-body-secondary" style="font-size:.75rem"><i class="bi <?= $k[2] ?> me-1" aria-hidden="true"></i><?= h($k[0]) ?></div>
      <div class="fw-bold"><?= h($k[1]) ?></div>
      <?php if (!empty($k[3])): ?><div class="text-body-secondary" style="font-size:.7rem"><?= h($k[3]) ?></div><?php endif; ?>
    </div></div></div>
    <?php endforeach; ?>
  </div>

  <form method="get" class="d-flex flex-wrap gap-2 align-items-end mb-3" aria-label="Filtry lejka">
    <div><label for="pl_type" class="form-label small mb-1">Rodzaj</label>
      <select id="pl_type" name="type" class="form-select form-select-sm"><option value="">wszystkie</option>
        <?php foreach (CRM_PIPELINE_TYPES as $k => $t): ?><option value="<?= $k ?>" <?= $f['type'] === $k ? 'selected' : '' ?>><?= h($t['label']) ?></option><?php endforeach; ?>
      </select></div>
    <div><label for="pl_owner" class="form-label small mb-1">Opiekun</label>
      <select id="pl_owner" name="owner" class="form-select form-select-sm"><option value="">wszyscy</option>
        <?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>" <?= $f['owner_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= h((string)$u['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div><label for="pl_q" class="form-label small mb-1">Szukaj</label>
      <input type="search" id="pl_q" name="q" class="form-control form-control-sm" value="<?= h($f['q']) ?>"></div>
    <button class="btn btn-outline-secondary btn-sm">Pokaż</button>
  </form>

  <div id="pl_live" class="visually-hidden" role="status" aria-live="polite"></div>

  <div class="pl-board" id="plBoard">
    <?php foreach ($stages as $sk => $s): $items = $by_stage[$sk];
      $sum = array_sum(array_map(fn($r) => (float)$r['amount'], $items));
      $wsum = array_sum(array_map(fn($r) => (float)$r['amount'] * (int)$r['probability'] / 100, $items)); ?>
    <section class="pl-col" style="--pl-c:<?= $s['color'] ?>" aria-labelledby="plh_<?= $sk ?>">
      <div class="pl-col__hd">
        <h2 id="plh_<?= $sk ?>"><?= h($s['label']) ?> <span class="fw-normal">(<span data-count><?= count($items) ?></span>)</span></h2>
        <div class="pl-col__sum"><span data-sum><?= h($zl($sum)) ?></span><?php if (!$s['closed']): ?> · ważona <span data-wsum><?= h($zl($wsum)) ?></span><?php endif; ?></div>
      </div>
      <ul class="pl-list" data-stage="<?= $sk ?>" aria-labelledby="plh_<?= $sk ?>">
        <?php foreach ($items as $r): $late = !$s['closed'] && $r['close_date'] && $r['close_date'] < $today; ?>
        <li class="pl-card" id="opp-<?= (int)$r['id'] ?>" data-id="<?= (int)$r['id'] ?>" data-amount="<?= (float)$r['amount'] ?>"
            data-prob="<?= (int)$r['probability'] ?>" <?= $can_write ? 'draggable="true"' : '' ?>>
          <a class="pl-card__t" href="<?= APP_URL ?>/crm/pipeline/form.php?id=<?= (int)$r['id'] ?>"><?= h((string)$r['title']) ?></a>
          <div class="pl-card__m">
            <i class="bi <?= CRM_PIPELINE_TYPES[$r['type']]['icon'] ?? 'bi-dot' ?>" aria-hidden="true"></i>
            <?= h(CRM_PIPELINE_TYPES[$r['type']]['label'] ?? $r['type']) ?>
            <?php if ($r['contact_name']): ?> · <a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$r['contact_id'] ?>"><?= h((string)$r['contact_name']) ?></a><?php endif; ?>
          </div>
          <div class="pl-card__m"><strong><?= h($zl((float)$r['amount'])) ?></strong> · <span data-probtxt><?= (int)$r['probability'] ?></span>%
            <?php if ($r['close_date']): ?> · <span class="<?= $late ? 'pl-card__late' : '' ?>"><?= $late ? 'po terminie: ' : '' ?><?= h(date('d.m.Y', strtotime((string)$r['close_date']))) ?></span><?php endif; ?>
          </div>
          <?php if ($r['next_step']): ?><div class="pl-card__m"><i class="bi bi-arrow-right-short" aria-hidden="true"></i><?= h((string)$r['next_step']) ?></div><?php endif; ?>
          <?php if ($r['owner_name']): ?><div class="pl-card__m text-body-secondary"><?= h((string)$r['owner_name']) ?></div><?php endif; ?>
          <?php if ($can_write): ?>
          <label class="visually-hidden" for="pls_<?= (int)$r['id'] ?>">Etap szansy <?= h((string)$r['title']) ?></label>
          <select class="form-select form-select-sm mt-1 w-auto" id="pls_<?= (int)$r['id'] ?>" data-move>
            <?php foreach ($stages as $k2 => $s2): ?><option value="<?= $k2 ?>" <?= $k2 === $sk ? 'selected' : '' ?>><?= h($s2['label']) ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endforeach; ?>
  </div>

  <section class="card mt-3" aria-labelledby="pl_fc_h">
    <div class="card-body">
      <h2 id="pl_fc_h" class="h6">Prognoza wpływów na najbliższe miesiące</h2>
      <p class="small text-body-secondary mb-2">Jasny słupek: pełne kwoty otwartych szans według spodziewanej daty. Ciemny: prognoza ważona prawdopodobieństwem.</p>
      <div class="pl-fc" aria-hidden="true">
        <?php foreach ($forecast['months'] as $m => $v): ?>
        <div class="pl-fc__bar">
          <span class="b" style="height:<?= max(2, round($v['amount'] / $max_month * 100)) ?>%"><span class="w" style="height:<?= $v['amount'] > 0 ? round($v['weighted'] / $v['amount'] * 100) : 0 ?>%"></span></span>
          <span><?= $mon[substr($m, 5, 2)] ?> <?= substr($m, 2, 2) ?></span>
        </div>
        <?php endforeach; ?>
      </div>
      <table class="table table-sm small mt-2 mb-0">
        <caption class="visually-hidden">Prognoza wpływów według miesięcy</caption>
        <thead><tr><th scope="col">Miesiąc</th><th scope="col" class="text-end">Pełna kwota</th><th scope="col" class="text-end">Ważona</th></tr></thead>
        <tbody>
          <?php foreach ($forecast['months'] as $m => $v): ?>
          <tr><th scope="row" class="fw-normal"><?= $mon[substr($m, 5, 2)] ?> <?= substr($m, 0, 4) ?></th><td class="text-end"><?= h($zl($v['amount'])) ?></td><td class="text-end"><?= h($zl($v['weighted'])) ?></td></tr>
          <?php endforeach; ?>
          <tr><th scope="row" class="fw-normal">Bez terminu</th><td class="text-end"><?= h($zl($forecast['no_date']['amount'])) ?></td><td class="text-end"><?= h($zl($forecast['no_date']['weighted'])) ?></td></tr>
          <tr><th scope="row" class="fw-normal">Po terminie</th><td class="text-end"><?= h($zl($forecast['overdue']['amount'])) ?></td><td class="text-end"><?= h($zl($forecast['overdue']['weighted'])) ?></td></tr>
        </tbody>
      </table>
    </div>
  </section>
</div>
<?php if ($can_write): ?>
<script>
(function () {
  var API = '<?= APP_URL ?>/crm/pipeline/move.php', CSRF = '<?= h(csrf_token()) ?>';
  var live = document.getElementById('pl_live'), board = document.getElementById('plBoard'), dragged = null;
  var fmt = function (v) { return Math.round(v).toLocaleString('pl-PL') + ' zł'; };

  function recount() {
    board.querySelectorAll('.pl-col').forEach(function (col) {
      var cards = col.querySelectorAll('.pl-card'), s = 0, w = 0;
      cards.forEach(function (c) { var a = +c.dataset.amount; s += a; w += a * (+c.dataset.prob) / 100; });
      col.querySelector('[data-count]').textContent = cards.length;
      col.querySelector('[data-sum]').textContent = fmt(s);
      var ws = col.querySelector('[data-wsum]'); if (ws) ws.textContent = fmt(w);
    });
  }
  function save(card, stage, focus) {
    var list = board.querySelector('.pl-list[data-stage="' + stage + '"]');
    if (card.parentNode !== list) list.appendChild(card);
    var fd = new FormData();
    fd.append('_csrf', CSRF); fd.append('id', card.dataset.id); fd.append('stage', stage);
    fd.append('position', Array.prototype.indexOf.call(list.children, card));
    fetch(API, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) throw new Error();
        card.dataset.prob = d.probability;
        card.querySelector('[data-probtxt]').textContent = d.probability;
        card.querySelector('[data-move]').value = stage;
        recount();
        live.textContent = 'Przeniesiono „' + card.querySelector('.pl-card__t').textContent + '” do etapu ' +
          list.closest('.pl-col').querySelector('h2').firstChild.textContent.trim() + '.';
        if (focus) card.querySelector('[data-move]').focus();
      })
      .catch(function () { live.textContent = 'Nie udało się zapisać zmiany etapu. Odśwież stronę.'; });
  }
  board.addEventListener('change', function (e) {
    if (e.target.matches('[data-move]')) save(e.target.closest('.pl-card'), e.target.value, true);
  });
  board.addEventListener('dragstart', function (e) {
    dragged = e.target.closest('.pl-card'); if (!dragged) return;
    dragged.classList.add('is-dragging'); e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', dragged.dataset.id);
  });
  board.addEventListener('dragend', function () {
    if (dragged) dragged.classList.remove('is-dragging');
    board.querySelectorAll('.is-over').forEach(function (l) { l.classList.remove('is-over'); });
  });
  board.addEventListener('dragover', function (e) {
    var list = e.target.closest('.pl-list'); if (!list || !dragged) return;
    e.preventDefault();
    board.querySelectorAll('.is-over').forEach(function (l) { if (l !== list) l.classList.remove('is-over'); });
    list.classList.add('is-over');
    var after = Array.prototype.find.call(list.querySelectorAll('.pl-card:not(.is-dragging)'), function (c) {
      var r = c.getBoundingClientRect(); return e.clientY < r.top + r.height / 2;
    });
    if (after) list.insertBefore(dragged, after); else list.appendChild(dragged);
  });
  board.addEventListener('drop', function (e) {
    var list = e.target.closest('.pl-list'); if (!list || !dragged) return;
    e.preventDefault(); list.classList.remove('is-over');
    save(dragged, list.dataset.stage, false);
  });
})();
</script>
<?php endif; ?>
<?php include dirname(__DIR__) . '/includes/footer_crm.php'; ?>
