<?php
/**
 * modules/eSign/view/panel/index.php — lista kopert w układzie serwisów e-podpisu: zakładki stanów z liczbami, wyszukiwarka,
 * wiersz dokumentu z odbiorcami i ich stanem, paskiem postępu podpisów, stanem koperty i terminem. Ustawienia administratora zwinięte.
 * Zmienne: $list, $people (id koperty => osoby), $tabs (stan => liczba, '' = wszystkie), $status, $q, $flash.
 */
$PAGE_TITLE = 'Podpis dokumentów';
include dirname(__DIR__, 4) . '/includes/header.php';
require __DIR__ . '/_ui.php';
$fmt = fn($d) => $d ? date('d.m.Y', (int)strtotime((string)$d)) : '';
$tabDefs = ['' => 'Wszystkie', 'w_toku' => 'W trakcie', 'podpisana' => 'Podpisane', 'odrzucona' => 'Odrzucone', 'wygasla' => 'Wygasłe', 'anulowana' => 'Anulowane'];
?>
<div class="container-fluid py-3 es-ui" style="max-width:1200px">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1 class="h3 mb-0">Podpis dokumentów</h1>
      <p class="text-body-secondary small mb-0">Forma dokumentowa: link e-mailem, podpis kodem z e-maila, na końcu karta podpisów i pieczęć systemowa.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-outline-secondary btn-sm" href="<?= h(APP_URL) ?>/kreator-umow"><i class="bi bi-magic" aria-hidden="true"></i> Umowa z kreatora</a>
      <a class="btn btn-primary" href="<?= h(route('esign.create')) ?>"><i class="bi bi-send" aria-hidden="true"></i> Wyślij do podpisu</a>
    </div>
  </div>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?> small" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

  <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 border-bottom mb-2">
    <nav aria-label="Stan dokumentów"><ul class="nav es-tabs">
      <?php foreach ($tabDefs as $k => $l): if ($k !== '' && empty($tabs[$k])) continue; ?>
        <li class="nav-item"><a class="nav-link<?= $status === $k ? ' active' : '' ?>"<?= $status === $k ? ' aria-current="page"' : '' ?> href="<?= h(route('esign.index', array_filter(['status' => $k, 'q' => $q]))) ?>"><?= h($l) ?> <span class="cnt">(<?= (int)($tabs[$k] ?? 0) ?>)</span></a></li>
      <?php endforeach; ?>
    </ul></nav>
    <form method="get" action="<?= h(route('esign.index')) ?>" class="d-flex gap-2 mb-2" role="search">
      <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= h($status) ?>"><?php endif; ?>
      <label class="visually-hidden" for="f-q">Szukaj dokumentu</label>
      <input class="form-control form-control-sm" id="f-q" name="q" value="<?= h($q) ?>" placeholder="tytuł, numer, osoba" style="min-width:14rem">
      <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Szukaj</span></button>
    </form>
  </div>

  <?php if (!$list): ?>
    <div class="text-center py-5 text-body-secondary">
      <i class="bi bi-file-earmark-text fs-1" aria-hidden="true"></i>
      <p class="mt-2 mb-3"><?= $q !== '' || $status !== '' ? 'Brak dokumentów dla wybranych filtrów.' : 'Nie wysłano jeszcze żadnego dokumentu do podpisu.' ?></p>
      <a class="btn btn-primary btn-sm" href="<?= h(route('esign.create')) ?>">Wyślij pierwszy dokument</a>
    </div>
  <?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <caption class="visually-hidden">Dokumenty wysłane do podpisu</caption>
    <thead class="small"><tr class="es-label"><th scope="col">Dokument</th><th scope="col">Odbiorcy</th><th scope="col">Postęp</th><th scope="col">Stan</th><th scope="col">Wysłano · termin</th></tr></thead>
    <tbody>
    <?php foreach ($list as $e): $pp = $people[(int)$e['id']] ?? []; $ok = count(array_filter($pp, fn($s) => $s['status'] === 'podpisal')); ?>
      <tr class="es-row">
        <td style="min-width:16rem"><a class="fw-semibold text-decoration-none" href="<?= h(route('esign.show', ['id' => (int)$e['id']])) ?>"><?= h($e['title']) ?></a>
          <div class="small text-body-secondary">nr <span class="font-monospace"><?= h($e['public_code']) ?></span><?= $e['created_by_name'] !== '' ? ' · ' . h($e['created_by_name']) : '' ?></div></td>
        <td style="min-width:12rem"><ul class="list-unstyled small mb-0">
          <?php foreach (array_slice($pp, 0, 3) as $s): $icon = ['podpisal' => 'bi-check2 text-success', 'odrzucil' => 'bi-x text-danger', 'zaproszony' => 'bi-envelope text-primary', 'otworzyl' => 'bi-eye text-primary'][$s['status']] ?? 'bi-pause text-body-secondary'; ?>
            <li><i class="bi <?= $icon ?>" aria-hidden="true"></i> <?= h($s['name']) ?> <span class="visually-hidden">(<?= h(ESign::SIGNER_STATUSES[$s['status']] ?? $s['status']) ?>)</span></li>
          <?php endforeach; ?>
          <?php if (count($pp) > 3): ?><li class="text-body-secondary">i <?= count($pp) - 3 ?> więcej</li><?php endif; ?>
        </ul></td>
        <td style="min-width:9rem"><?= esUiProgress($ok, count($pp)) ?></td>
        <td><?= esUiStatus((string)$e['status']) ?></td>
        <td class="small"><?= h($fmt($e['created_at'])) ?><br><?= $e['status'] === 'podpisana' ? '<span class="text-body-secondary">zakończono ' . h($fmt($e['completed_at'])) . '</span>' : esUiDue($e['expires_at'], (string)$e['status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>

  <?php if (is_admin()): $smsOn = ESign::smsEnabled(); require_once dirname(__DIR__, 2) . '/logic/ESignReminders.php'; $rc = ESignReminders::settings(); ?>
  <details class="mt-4">
    <summary class="es-label">Ustawienia podpisu (administrator)</summary>
    <div class="card mt-2"><div class="card-body">
      <form method="post" action="<?= h(route('esign.sms')) ?>" class="d-flex flex-wrap align-items-center gap-2 small mb-3"><?= Router::csrfField() ?>
        <span>Kody do podpisu idą e-mailem. Kody SMS: <b><?= $smsOn ? 'włączone (wybierane przy osobie)' : 'wyłączone' ?></b>.</span>
        <input type="hidden" name="on" value="<?= $smsOn ? '0' : '1' ?>"><button class="btn btn-outline-secondary btn-sm"><?= $smsOn ? 'Wyłącz SMS' : 'Włącz SMS' ?></button>
      </form>
      <form method="post" action="<?= h(route('esign.remind')) ?>" class="d-flex flex-wrap align-items-end gap-2 small"><?= Router::csrfField() ?>
        <div class="form-check me-2 mb-1"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="rm-on"<?= $rc['enabled'] ? ' checked' : '' ?>><label class="form-check-label" for="rm-on">Przypomnienia o niepodpisanych dokumentach</label></div>
        <div><label class="form-label mb-0" for="rm-every">co ile dni</label><input class="form-control form-control-sm" style="width:5rem" type="number" min="1" max="30" id="rm-every" name="every" value="<?= (int)$rc['every'] ?>"></div>
        <div><label class="form-label mb-0" for="rm-max">najwyżej razy</label><input class="form-control form-control-sm" style="width:5rem" type="number" min="0" max="10" id="rm-max" name="max" value="<?= (int)$rc['max'] ?>" aria-describedby="rm-h"></div>
        <button class="btn btn-outline-secondary btn-sm">Zapisz</button>
        <span id="rm-h" class="text-body-secondary w-100">Codziennie ok. 9:00. Każde przypomnienie ma nowy link. Dodatkowo ostatnie <?= ESignReminders::LAST_CALL_DAYS ?> dni przed terminem, a nadawca dostaje wtedy listę osób, które nie podpisały.</span>
      </form>
    </div></div>
  </details>
  <?php endif; ?>
</div>
<?php include_once dirname(__DIR__) . '/_busy.php'; ?>
<?php include dirname(__DIR__, 4) . '/includes/footer.php';
