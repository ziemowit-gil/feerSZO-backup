<?php
/** modules/eSign/view/panel/index.php — lista kopert. Zmienne: $list, $counts, $status, $q, $flash. */
$PAGE_TITLE = 'Podpis dokumentów';
include dirname(__DIR__, 4) . '/includes/header.php';
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
$cls = ['w_toku' => 'primary', 'podpisana' => 'success', 'odrzucona' => 'danger', 'anulowana' => 'secondary', 'wygasla' => 'warning'];
?>
<div class="container-fluid py-3" style="max-width:1200px">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h1 class="h3 mb-0"><i class="bi bi-pen" aria-hidden="true"></i> Podpis dokumentów</h1>
    <div class="d-flex gap-2">
      <a class="btn btn-outline-primary btn-sm" href="<?= h(APP_URL) ?>/kreator-umow"><i class="bi bi-magic" aria-hidden="true"></i> Kreator umów</a>
      <a class="btn btn-primary btn-sm" href="<?= h(route('esign.create')) ?>"><i class="bi bi-upload" aria-hidden="true"></i> Wyślij PDF do podpisu</a>
    </div>
  </div>
  <p class="text-secondary">Podpis w formie dokumentowej: osoby dostają link e-mailem i potwierdzają podpis kodem z e-maila (SMS tylko wyjątkowo). Po ostatnim podpisie system dołącza kartę podpisów i opatruje PDF pieczęcią systemową.</p>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?> small" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>
  <?php if (is_admin()): $smsOn = ESign::smsEnabled(); ?>
  <form method="post" action="<?= h(route('esign.sms')) ?>" class="d-flex flex-wrap align-items-center gap-2 small mb-3 p-2 border rounded bg-light"><?= Router::csrfField() ?>
    <span>Kody do podpisu idą e-mailem. Kody SMS: <b><?= $smsOn ? 'włączone (wybierane przy osobie)' : 'wyłączone' ?></b>.</span>
    <input type="hidden" name="on" value="<?= $smsOn ? '0' : '1' ?>"><button class="btn btn-outline-secondary btn-sm"><?= $smsOn ? 'Wyłącz SMS' : 'Włącz SMS' ?></button>
  </form>
  <?php require_once dirname(__DIR__, 2) . '/logic/ESignReminders.php'; $rc = ESignReminders::settings(); ?>
  <form method="post" action="<?= h(route('esign.remind')) ?>" class="d-flex flex-wrap align-items-end gap-2 small mb-3 p-2 border rounded bg-light"><?= Router::csrfField() ?>
    <div class="form-check me-2 mb-1"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="rm-on"<?= $rc['enabled'] ? ' checked' : '' ?>><label class="form-check-label" for="rm-on">Przypomnienia o niepodpisanych dokumentach</label></div>
    <div><label class="form-label mb-0" for="rm-every">co ile dni</label><input class="form-control form-control-sm" style="width:5rem" type="number" min="1" max="30" id="rm-every" name="every" value="<?= (int)$rc['every'] ?>"></div>
    <div><label class="form-label mb-0" for="rm-max">najwyżej razy</label><input class="form-control form-control-sm" style="width:5rem" type="number" min="0" max="10" id="rm-max" name="max" value="<?= (int)$rc['max'] ?>" aria-describedby="rm-h"></div>
    <button class="btn btn-outline-secondary btn-sm">Zapisz</button>
    <span id="rm-h" class="text-body-secondary w-100">Codziennie ok. 9:00. Każde przypomnienie ma nowy link. Dodatkowo ostatnie <?= ESignReminders::LAST_CALL_DAYS ?> dni przed terminem, a nadawca dostaje wtedy listę osób, które nie podpisały.</span>
  </form>
  <?php endif; ?>
  <form method="get" action="<?= h(route('esign.index')) ?>" class="d-flex flex-wrap gap-2 align-items-end mb-3">
    <div><label class="form-label small mb-0" for="f-q">Szukaj</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= h($q) ?>" placeholder="tytuł, numer, osoba"></div>
    <div><label class="form-label small mb-0" for="f-st">Stan</label><select class="form-select form-select-sm" id="f-st" name="status"><option value="">wszystkie</option>
      <?php foreach (ESign::STATUSES as $k => $l): ?><option value="<?= h($k) ?>" <?= $status === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
    <button class="btn btn-outline-secondary btn-sm">Filtruj</button>
  </form>
  <?php if (!$list): ?>
    <p class="text-secondary">Nic tu jeszcze nie ma.</p>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-sm align-middle">
    <caption class="visually-hidden">Dokumenty wysłane do podpisu</caption>
    <thead><tr><th scope="col">Dokument</th><th scope="col">Numer</th><th scope="col">Stan</th><th scope="col">Podpisy</th><th scope="col">Wysłano</th><th scope="col">Termin</th></tr></thead>
    <tbody>
    <?php foreach ($list as $e): $c = $counts[(int)$e['id']] ?? ['n' => 0, 'ok' => 0]; ?>
      <tr>
        <td><a href="<?= h(route('esign.show', ['id' => (int)$e['id']])) ?>"><?= h($e['title']) ?></a><div class="small text-secondary"><?= h($e['created_by_name']) ?></div></td>
        <td class="font-monospace small"><?= h($e['public_code']) ?></td>
        <td><span class="badge text-bg-<?= $cls[$e['status']] ?? 'secondary' ?>"><?= h(ESign::STATUSES[$e['status']] ?? $e['status']) ?></span></td>
        <td><?= (int)$c['ok'] ?> z <?= (int)$c['n'] ?></td>
        <td class="small"><?= h($fmt($e['created_at'])) ?></td>
        <td class="small"><?= h($e['status'] === 'podpisana' ? $fmt($e['completed_at']) : $fmt($e['expires_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>
</div>
<?php include dirname(__DIR__, 4) . '/includes/footer.php';
