<?php
/**
 * modules/edok_dzialania/view/index.php — słownik działań: kategorie (rodzaje), subkategorie i zadania publiczne.
 * Zmienne: $all, $spoza, $usage (rodzaj|nazwa => liczba dokumentów), $can.
 */
$self = APP_URL . '/modules/edok_dzialania/router.php?_route=';
$grupy = ['nieodplatna' => 'Działalność nieodpłatna: subkategorie', 'odplatna' => 'Działalność odpłatna: subkategorie',
          'pozostala' => 'Pozostała działalność: subkategorie', 'projekt' => 'Zadania publiczne i projekty'];
$by = [];
foreach ($all as $d) $by[$d['rodzaj']][] = $d;
$uses = fn(array $d) => $usage[$d['rodzaj'] . '|' . mb_strtolower(trim($d['nazwa']))] ?? 0;
?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
  <h1 class="h4 mb-0"><i class="bi bi-diagram-2" aria-hidden="true"></i> Słownik działań</h1>
  <div class="d-flex gap-2">
    <?php if ($can): ?><button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#dzEdit" data-id="0"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nowe działanie</button><?php endif; ?>
    <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> EdEK</a>
  </div>
</div>
<?= flash_html() ?>
<p class="text-muted small">Ten sam podział co w UEPIK NGO. W dekretacji dokumentu wybierasz rodzaj działalności i działanie z tej listy. Kod działania widać w raportach.
<?php if (edokDzDict()): ?>Działania są zapisane w Słowniku Centralnym jako słownik <a href="<?= APP_URL ?>/modules/dictionary/router.php?_route=/d/<?= EDOK_DZ_DICT ?>"><code><?= EDOK_DZ_DICT ?></code></a>, z historią zmian.<?php endif; ?></p>

<?php if ($spoza): ?>
<section class="border border-warning bg-white p-3 mb-4" aria-labelledby="dzSpozaH">
  <h2 class="h6" id="dzSpozaH"><i class="bi bi-exclamation-triangle text-warning" aria-hidden="true"></i> Nazwy z dokumentów spoza słownika (<?= count($spoza) ?>)</h2>
  <p class="small mb-2">Przypnij każdą do działania ze słownika (dokumenty dostaną jego nazwę i rodzaj) albo dopisz ją jako nowe działanie.</p>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <thead><tr><th>Nazwa w dokumentach</th><th>Rodzaj</th><th class="text-end">Dok.</th><?php if ($can): ?><th>Co zrobić</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($spoza as $i => $s): ?>
        <tr>
          <td class="fw-semibold"><?= h($s['nazwa']) ?></td>
          <td><?= h(EDOK_RODZAJ_DZIALALNOSCI[$s['rodzaj']] ?? '—') ?></td>
          <td class="text-end"><?= (int)$s['n'] ?></td>
          <?php if ($can): ?>
          <td>
            <form method="post" action="<?= h($self . '/spoza') ?>" class="d-flex gap-1 flex-wrap" onsubmit="return confirm(this.to.value === '0' ? 'Dopisać „<?= h($s['nazwa']) ?>” do słownika?' : 'Przepiąć <?= (int)$s['n'] ?> dok. z „<?= h($s['nazwa']) ?>” na wybrane działanie? Zmiana trafi do historii dokumentów.');">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="nazwa" value="<?= h($s['nazwa']) ?>">
              <input type="hidden" name="rodzaj" value="<?= h($s['rodzaj']) ?>">
              <label class="visually-hidden" for="dz_sp_<?= $i ?>">Przypnij „<?= h($s['nazwa']) ?>” do</label>
              <select class="form-select form-select-sm" style="width:auto;max-width:22rem" name="to" id="dz_sp_<?= $i ?>">
                <option value="0">dopisz jako nowe działanie</option>
                <?php foreach ($all as $d): ?><option value="<?= (int)$d['id'] ?>">przypnij do: <?= h($d['kod'] . ' ' . $d['nazwa']) ?> (<?= h(EDOK_RODZAJ_DZIALALNOSCI[$d['rodzaj']] ?? $d['rodzaj']) ?>)</option><?php endforeach; ?>
              </select>
              <button type="submit" class="btn btn-sm btn-outline-primary">Zastosuj</button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<?php foreach ($grupy as $rk => $gl): $lista = $by[$rk] ?? []; ?>
<section class="mb-4" aria-labelledby="dzG_<?= $rk ?>">
  <h2 class="h6 border-bottom pb-1" id="dzG_<?= $rk ?>"><?= h($gl) ?> <span class="badge text-bg-light border"><?= count($lista) ?></span></h2>
  <?php if (!$lista): ?><p class="small text-muted">Brak. <?= $rk !== 'projekt' ? 'Dokument może mieć sam rodzaj działalności, bez subkategorii.' : '' ?></p><?php else: ?>
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle">
      <thead><tr><th style="width:9rem">Kod</th><th>Nazwa</th><?php if ($rk === 'projekt'): ?><th>Numer umowy</th><th>Realizacja</th><th>Stan</th><?php endif; ?><th class="text-end">Dok.</th><?php if ($can): ?><th><span class="visually-hidden">Akcje</span></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($lista as $d): ?>
        <tr class="<?= $d['aktywne'] ? '' : 'text-muted' ?>">
          <td class="font-monospace fw-semibold"><?= h($d['kod']) ?></td>
          <td><?= h($d['nazwa']) ?><?= $d['aktywne'] ? '' : ' <span class="badge text-bg-secondary">ukryte</span>' ?></td>
          <?php if ($rk === 'projekt'): ?>
          <td class="font-monospace small"><?= h($d['numer_umowy']) ?></td>
          <td class="small text-nowrap"><?= $d['data_od'] ? h(date('d.m.Y', strtotime($d['data_od']))) : '' ?><?= $d['data_od'] || $d['data_do'] ? ' – ' : '' ?><?= $d['data_do'] ? h(date('d.m.Y', strtotime($d['data_do']))) : '' ?></td>
          <td><?php if ($d['status'] !== ''): ?><span class="badge <?= $d['status'] === 'zakonczony' ? 'text-bg-warning' : 'text-bg-success' ?>"><?= h(EDOK_DZ_STATUS[$d['status']] ?? $d['status']) ?></span><?php endif; ?></td>
          <?php endif; ?>
          <td class="text-end"><?= $uses($d) ?></td>
          <?php if ($can): ?>
          <td class="text-nowrap text-end">
            <button type="button" class="btn btn-sm btn-link p-0 me-2" data-bs-toggle="modal" data-bs-target="#dzEdit" data-row="<?= h(json_encode($d, JSON_UNESCAPED_UNICODE)) ?>">Edytuj</button>
            <button type="button" class="btn btn-sm btn-link p-0" data-bs-toggle="modal" data-bs-target="#dzMerge" data-id="<?= (int)$d['id'] ?>" data-label="<?= h($d['kod'] . ' ' . $d['nazwa']) ?>">Scal z…</button>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php endforeach; ?>

<?php if ($can): ?>
<div class="modal fade" id="dzEdit" tabindex="-1" aria-labelledby="dzEditT" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" action="<?= h($self . '/save') ?>" class="modal-content" style="border:0;border-top:6px solid #1E6DFF;border-radius:0">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="id" id="dz_id" value="0">
      <div class="modal-header"><h2 class="modal-title h6 mb-0" id="dzEditT">Działanie</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Anuluj"></button></div>
      <div class="modal-body">
        <label class="form-label fw-semibold" for="dz_rodzaj">Rodzaj działalności</label>
        <select class="form-select mb-3" id="dz_rodzaj" name="rodzaj" required>
          <?php foreach (EDOK_RODZAJ_DZIALALNOSCI as $rk => $rl): ?><option value="<?= h($rk) ?>"><?= h($rk === 'projekt' ? 'Zadanie publiczne / projekt' : $rl) ?></option><?php endforeach; ?>
        </select>
        <label class="form-label fw-semibold" for="dz_nazwa">Nazwa (jak w UEPIK)</label>
        <input type="text" class="form-control mb-3" id="dz_nazwa" name="nazwa" maxlength="200" required>
        <label class="form-label fw-semibold" for="dz_kod">Kod</label>
        <input type="text" class="form-control mb-1 font-monospace" id="dz_kod" name="kod" maxlength="20" aria-describedby="dz_kod_h">
        <div class="form-text mb-3" id="dz_kod_h">Puste pole: nadam kolejny (O-…, N-…, R-…, P-…). Przy zadaniu publicznym wpisz kod z UEPIK, np. 19A-GMK-ADNGO-1.</div>
        <div id="dz_proj">
          <label class="form-label fw-semibold" for="dz_um">Numer umowy</label>
          <input type="text" class="form-control mb-3" id="dz_um" name="numer_umowy" maxlength="80">
          <div class="row g-2 mb-3">
            <div class="col"><label class="form-label fw-semibold" for="dz_od">Realizacja od</label><input type="date" class="form-control" id="dz_od" name="data_od"></div>
            <div class="col"><label class="form-label fw-semibold" for="dz_do">do</label><input type="date" class="form-control" id="dz_do" name="data_do"></div>
          </div>
          <label class="form-label fw-semibold" for="dz_st">Stan</label>
          <select class="form-select mb-3" id="dz_st" name="status"><option value="">—</option><?php foreach (EDOK_DZ_STATUS as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?></select>
        </div>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="aktywne" value="1" id="dz_akt" checked><label class="form-check-label" for="dz_akt">Widoczne na liście wyboru w dekretacji</label></div>
        <p class="small text-muted mt-2 mb-0">Zmiana nazwy albo rodzaju przepisze je we wszystkich dokumentach tego działania (z wpisem w historii).</p>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button><button type="submit" class="btn btn-primary">Zapisz</button></div>
    </form>
  </div>
</div>
<div class="modal fade" id="dzMerge" tabindex="-1" aria-labelledby="dzMergeT" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" action="<?= h($self . '/merge') ?>" class="modal-content" style="border:0;border-top:6px solid #c25100;border-radius:0" onsubmit="return confirm('Scalić? Działanie „' + document.getElementById('dzMergeFrom').textContent + '” zniknie, a jego dokumenty dostaną wybrane działanie.');">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="from" id="dz_from">
      <div class="modal-header"><h2 class="modal-title h6 mb-0" id="dzMergeT">Scal działania</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Anuluj"></button></div>
      <div class="modal-body">
        <p>Scalasz: <strong id="dzMergeFrom"></strong></p>
        <label class="form-label fw-semibold" for="dz_to">Z działaniem (zostaje)</label>
        <select class="form-select" id="dz_to" name="to" required><?php foreach ($all as $d): ?><option value="<?= (int)$d['id'] ?>"><?= h($d['kod'] . ' ' . $d['nazwa']) ?></option><?php endforeach; ?></select>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button><button type="submit" class="btn btn-warning">Scal</button></div>
    </form>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  ['dzEdit', 'dzMerge'].forEach(function (id) { var m = document.getElementById(id); if (m) document.body.appendChild(m); });
  var rodz = document.getElementById('dz_rodzaj'), proj = document.getElementById('dz_proj');
  function sync() { proj.style.display = rodz.value === 'projekt' ? '' : 'none'; }
  rodz.addEventListener('change', sync);
  document.getElementById('dzEdit').addEventListener('show.bs.modal', function (e) {
    var b = e.relatedTarget, d = b && b.dataset.row ? JSON.parse(b.dataset.row) : {};
    document.getElementById('dz_id').value = d.id || 0;
    rodz.value = d.rodzaj || 'projekt';
    ['nazwa', 'kod'].forEach(function (k) { document.getElementById('dz_' + k).value = d[k] || ''; });
    document.getElementById('dz_um').value = d.numer_umowy || ''; document.getElementById('dz_od').value = d.data_od || '';
    document.getElementById('dz_do').value = d.data_do || ''; document.getElementById('dz_st').value = d.status || '';
    document.getElementById('dz_akt').checked = d.id ? d.aktywne == 1 : true;
    document.getElementById('dzEditT').textContent = d.id ? 'Edytuj działanie ' + d.kod : 'Nowe działanie';
    sync();
  });
  document.getElementById('dzMerge').addEventListener('show.bs.modal', function (e) {
    var b = e.relatedTarget; document.getElementById('dz_from').value = b.dataset.id; document.getElementById('dzMergeFrom').textContent = b.dataset.label;
    Array.prototype.forEach.call(document.getElementById('dz_to').options, function (o) { o.disabled = o.value === b.dataset.id; });
  });
});
</script>
<?php endif; ?>
