<?php
/** Dziennik dostępu do danych wrażliwych (rodo_audit.sqlite). Zmienne: $rows, $total, $page, $f, $users, $verify. */
$PAGE_TITLE = 'Dziennik dostępu do danych wrażliwych'; $active = 'rodo.audit';
include __DIR__ . '/_head.php';
$akcje = ['reveal' => 'odsłonięcie', 'reveal_denied' => 'odmowa odsłonięcia', 'view' => 'podgląd', 'edit' => 'edycja', 'export' => 'eksport', 'erase' => 'usunięcie / anonimizacja', 'verify' => 'weryfikacja dokumentu'];
?>
<p class="text-muted" style="max-width:56rem">Każde odsłonięcie numeru PESEL i danych szczególnych kategorii (art. 9 RODO) zapisuje się w osobnej bazie <code>rodo_audit.sqlite</code>. Wpisów nie da się zmienić ani usunąć, a łańcuch skrótów pozwala wykryć ręczną ingerencję w plik.</p>
<form method="get" class="row g-2 align-items-end mb-3" style="max-width:56rem">
  <input type="hidden" name="_route" value="/dziennik">
  <div class="col-sm-3"><label class="form-label" for="a-act">Zdarzenie</label>
    <select class="form-select" id="a-act" name="action"><option value="">wszystkie</option>
      <?php foreach ($akcje as $k => $l): ?><option value="<?= h($k) ?>"<?= ($f['action'] ?? '') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <div class="col-sm-3"><label class="form-label" for="a-tab">Tabela</label><input class="form-control" id="a-tab" name="table" value="<?= h($f['table'] ?? '') ?>"></div>
  <div class="col-sm-2"><label class="form-label" for="a-from">Od</label><input type="date" class="form-control" id="a-from" name="from" value="<?= h($f['from'] ?? '') ?>"></div>
  <div class="col-sm-2"><label class="form-label" for="a-to">Do</label><input type="date" class="form-control" id="a-to" name="to" value="<?= h($f['to'] ?? '') ?>"></div>
  <div class="col-sm-2"><button class="btn btn-primary w-100" type="submit">Filtruj</button></div>
</form>
<p><a class="btn btn-sm btn-outline-secondary" href="<?= h(route('rodo.audit') . '&sprawdz=1') ?>"><i class="bi bi-shield-check" aria-hidden="true"></i> Sprawdź spójność dziennika</a></p>
<?php if ($verify): ?>
  <div class="alert <?= $verify['ok'] ? 'alert-success' : 'alert-danger' ?>" role="status">
    <?= $verify['ok'] ? '<i class="bi bi-check-circle" aria-hidden="true"></i> Dziennik spójny: ' . (int)$verify['rows'] . ' wpisów, łańcuch skrótów bez przerw.'
                      : '<i class="bi bi-x-octagon" aria-hidden="true"></i> Łańcuch przerwany przy wpisie nr ' . (int)$verify['broken_at'] . ' — plik dziennika został zmieniony poza aplikacją.' ?>
  </div>
<?php endif; ?>
<div class="table-responsive"><table class="table table-sm align-middle">
  <caption class="visually-hidden">Wpisy dziennika dostępu, od najnowszych</caption>
  <thead><tr><th scope="col">Kiedy</th><th scope="col">Kto</th><th scope="col">Zdarzenie</th><th scope="col">Rekord</th><th scope="col">Pole</th><th scope="col">IP</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td class="text-nowrap"><?= h($r['created_at']) ?></td><td><?= h($users[(int)$r['user_id']] ?? ($r['user_id'] ? '#' . $r['user_id'] : 'system')) ?></td>
      <td><?= h($akcje[$r['action']] ?? $r['action']) ?></td><td><?= h(trim($r['target_table'] . ($r['target_id'] ? ' #' . $r['target_id'] : ''))) ?: '—' ?></td>
      <td><?= h($r['field_name'] ?: '—') ?></td><td class="small"><span title="<?= h($r['user_agent']) ?>"><?= h($r['ip_address']) ?></span></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="text-muted">Brak wpisów.</td></tr><?php endif; ?>
  </tbody></table></div>
<?php if ($total > 100): $q = $_GET; ?>
<nav aria-label="Strony dziennika"><ul class="pagination pagination-sm">
  <?php for ($i = 1, $n = (int)ceil($total / 100); $i <= $n && $i <= 50; $i++): $q['p'] = $i; ?>
  <li class="page-item<?= $i === $page ? ' active' : '' ?>"><a class="page-link" href="?<?= h(http_build_query($q)) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a></li>
  <?php endfor; ?>
</ul></nav>
<?php endif; ?>
<?php include __DIR__ . '/_foot.php'; ?>
