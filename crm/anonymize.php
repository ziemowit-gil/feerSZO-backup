<?php
/**
 * crm/anonymize.php — „Usuwanie i anonimizacja danych” (CRM → Porządek → Ochrona danych, 2026-12-04).
 *
 * Trzy kroki: WYBÓR kartotek (ręcznie, z karty kontaktu ?contact=ID albo według kryterium)
 * → PODGLĄD (co w których tabelach zostanie zanonimizowane / usunięte, co zostaje i dlaczego,
 * które kartoteki są zablokowane) → WYKONANIE po wpisaniu słowa potwierdzenia, z wpisem
 * w dzienniku operacji (bez danych osobowych). Logika: includes/crm_privacy.php.
 *   GET  ?crit=manual&q=…  |  ?crit=inactive&years=N  |  ?crit=consent|optout|flagged  |  ?contact=ID
 *   GET  ?view=preview&ids[]=…&mode=anonymize|delete
 *   POST op=request (ids[], mode)       — mail z linkiem do osoby; dane znikają dopiero po jej potwierdzeniu
 *   POST op=cancel_request (request_id)
 *   POST op=run (ids[], mode, confirm=ANONIMIZUJ) — bez potwierdzenia, tylko administrator
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/includes/crm_perms.php';
require_once dirname(__DIR__) . '/includes/crm_privacy.php';
require_once dirname(__DIR__) . '/modules/audit_logs/logic/audit_logs.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
if (!crm_privacy_can_view()) crm_require('privacy', 'read');
crm_migrate();
crm_privacy_migrate();

$self   = APP_URL . '/crm/anonymize.php';
$canRun = crm_privacy_can_run();
// Prośbę o potwierdzenie może wysłać także rola z zapisem w obszarze „privacy”: niczego nie usuwa, decyduje osoba
$canAsk = $canRun || crm_can('privacy', 'write');
$crits  = crm_privacy_criteria();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['op'] ?? 'run');
    if ($op === 'cancel_request') {
        if ($canAsk && crm_privacy_request_cancel((int)($_POST['request_id'] ?? 0))) flash_set('success', 'Wniosek anulowany, link przestał działać.');
        header('Location: ' . $self . '#wnioski'); exit;
    }
    $ids  = array_map('intval', (array)($_POST['ids'] ?? []));
    $mode = ($_POST['mode'] ?? '') === 'delete' ? 'delete' : 'anonymize';
    $back = $self . '?view=preview&mode=' . $mode . '&' . http_build_query(['ids' => $ids]);
    if ($op === 'request') {
        if (!$canAsk) { flash_set('danger', 'Brak uprawnień do wysyłania wniosków o usunięcie danych.'); header('Location: ' . $back); exit; }
        $sent = 0; $blocked = 0; $errs = [];
        foreach (array_unique($ids) as $cid) {
            $r = crm_privacy_request_create($cid, 'crm', $mode);
            if (!$r['ok']) { $errs[] = '#' . $cid . ': ' . $r['error']; continue; }
            $r['status'] === 'blocked' ? $blocked++ : $sent++;
        }
        flash_set($errs ? 'warning' : 'success', "Wysłano prośby o potwierdzenie: {$sent}"
            . ($blocked ? ", zablokowane (wniosek czeka na decyzję zespołu): {$blocked}" : '')
            . ($errs ? '. Nie wysłano: ' . implode('; ', array_slice($errs, 0, 5)) : '') . '. Dane znikną dopiero po kliknięciu linku przez osobę.');
        header('Location: ' . $self . '#wnioski'); exit;
    }
    // Wykonanie bez potwierdzenia osoby (retencja, brak e-maila) — wyłącznie administrator
    if ($op !== 'run' || !is_admin()) {
        flash_set('danger', 'Bez potwierdzenia osoby dane może usunąć wyłącznie administrator. Wyślij osobie prośbę o potwierdzenie.');
        header('Location: ' . $back); exit;
    }
    if (mb_strtoupper(trim((string)($_POST['confirm'] ?? ''))) !== 'ANONIMIZUJ') {
        flash_set('danger', 'Aby wykonać operację, wpisz słowo ANONIMIZUJ.');
        header('Location: ' . $back); exit;
    }
    $crit  = (string)($_POST['crit'] ?? 'manual');
    $label = ($crits[$crit] ?? 'wybór ręczny') . ($crit === 'inactive' ? ' — ' . (int)($_POST['years'] ?? 0) . ' lat' : '');
    $r = crm_privacy_execute($ids, $mode, $label);
    if (!$r['ok']) { flash_set('danger', $r['error']); header('Location: ' . $back); exit; }
    flash_set('success', "Zanonimizowano kartotek: {$r['anonymized']}, usunięto: {$r['deleted']}, pominięto (zablokowane): {$r['blocked']}. Zmienionych rekordów: {$r['records']}.");
    header('Location: ' . $self . '#dziennik'); exit;
}

// ── Stan widoku ──
$contactId = (int)($_GET['contact'] ?? 0);
$crit  = (string)($_GET['crit'] ?? ($contactId ? 'manual' : 'manual'));
if (!isset($crits[$crit])) $crit = 'manual';
$q     = trim((string)($_GET['q'] ?? ''));
$years = max(1, min(30, (int)($_GET['years'] ?? 3)));
$view  = ($_GET['view'] ?? '') === 'preview' ? 'preview' : 'select';
$mode  = ($_GET['mode'] ?? '') === 'delete' ? 'delete' : 'anonymize';

$found = [];
$searched = false;
if ($view === 'select') {
    if ($contactId) { $found = crm_privacy_find('manual', ['ids' => [$contactId]]); $searched = true; }
    elseif (isset($_GET['crit'])) { $found = crm_privacy_find($crit, ['q' => $q, 'years' => $years]); $searched = true; }
    foreach ($found as &$f) { $f['blockers'] = crm_privacy_blockers(db_one("SELECT * FROM crm_contacts WHERE id=?", [(int)$f['id']]) ?: $f); }
    unset($f);
}

$plans = [];
$agg   = [];   // tabela|do => [label, do, n, reason]
$tot   = ['anonymize' => 0, 'delete' => 0, 'blocked' => 0, 'records' => 0];
if ($view === 'preview') {
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($_GET['ids'] ?? []))))), 0, 500);
    foreach ($ids as $cid) {
        $p = crm_privacy_plan($cid, $mode);
        $plans[] = $p;
        $tot[$p['mode']]++;
        if ($p['mode'] === 'blocked') continue;
        $tot['records'] += $p['records'];
        foreach ($p['rows'] as $r) {
            $k = $r['t'] . '|' . $r['do'] . '|' . $r['label'];
            $agg[$k] ??= ['label' => $r['label'], 't' => $r['t'], 'do' => $r['do'], 'n' => 0, 'reason' => $r['reason']];
            $agg[$k]['n'] += $r['n'];
        }
    }
    uasort($agg, fn($a, $b) => [$a['do'] === 'keep', $a['do']] <=> [$b['do'] === 'keep', $b['do']]);
}

$ops    = crm_privacy_ops(30);
$reqs   = crm_privacy_requests(100);
$reqSt  = crm_privacy_request_statuses();
$tLabel = crm_privacy_table_labels();
$doLbl  = ['anon' => 'Anonimizacja', 'delete' => 'Usunięcie', 'keep' => 'Zostaje'];

$PAGE_TITLE = 'CRM — Usuwanie i anonimizacja danych';
include __DIR__ . '/includes/header_crm.php';
?>
<style>
.pv-panel { background:#fff; border:1px solid #d0d5dd; border-radius:.5rem; padding:1rem 1.1rem; margin-bottom:1rem; }
.pv-muted { color:#475467; }
.pv-bad   { color:#B42318; }
.pv-ok    { color:#067647; }
.pv-do-anon   { color:#1D4ED8; font-weight:600; }
.pv-do-delete { color:#B42318; font-weight:600; }
.pv-do-keep   { color:#344054; font-weight:600; }
.pv-steps { display:flex; gap:1rem; flex-wrap:wrap; margin:0 0 1rem; padding:0; list-style:none; font-size:.85rem; }
.pv-steps li { color:#475467; }
.pv-steps li[aria-current] { color:#101828; font-weight:700; }
</style>
<div class="container-fluid py-3" style="max-width:1200px">
  <div class="crm-page-header">
    <div>
      <h1 class="crm-page-title h4 mb-1"><i class="bi bi-eraser" aria-hidden="true" style="color:var(--crm-primary)"></i> Usuwanie i anonimizacja danych</h1>
      <p class="crm-page-subtitle pv-muted mb-0">Dane osób w CRM. Umowy i dane rdzenia SZO (użytkownicy, kadry, księgowość, Instytucja Szkoleniowa, Ewidencja TI, EZD) nie są ruszane.</p>
    </div>
  </div>

  <ol class="pv-steps" aria-label="Kroki">
    <li<?= $view === 'select' ? ' aria-current="step"' : '' ?>>1. Wybór kartotek</li>
    <li<?= $view === 'preview' ? ' aria-current="step"' : '' ?>>2. Podgląd i potwierdzenie</li>
    <li>3. Potwierdzenie przez osobę (e-mail)</li>
    <li>4. Wnioski i dziennik</li>
  </ol>

<?php if ($view === 'select'): ?>
  <section class="pv-panel" aria-labelledby="pvSelH">
    <h2 id="pvSelH" class="h6">Wybierz kartoteki</h2>
    <form method="get" class="row g-2 align-items-end">
      <div class="col-md-5">
        <label class="form-label small fw-semibold mb-1" for="pvCrit">Kryterium</label>
        <select class="form-select form-select-sm" id="pvCrit" name="crit">
          <?php foreach ($crits as $k => $l): ?><option value="<?= h($k) ?>"<?= $crit === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label small fw-semibold mb-1" for="pvQ">Szukaj (dla wyboru ręcznego)</label>
        <input class="form-control form-control-sm" id="pvQ" name="q" value="<?= h($q) ?>" placeholder="nazwa, e-mail, telefon albo numer">
      </div>
      <div class="col-md-2">
        <label class="form-label small fw-semibold mb-1" for="pvYears">Lat bez aktywności</label>
        <input type="number" class="form-control form-control-sm" id="pvYears" name="years" min="1" max="30" value="<?= $years ?>">
      </div>
      <div class="col-md-1"><button class="btn btn-crm-primary btn-sm w-100">Pokaż</button></div>
    </form>
    <p class="small pv-muted mt-2 mb-0">„Brak aktywności” liczy się od najpóźniejszej z dat: ostatniej korespondencji, zmiany i założenia kartoteki. Kartotekę otworzysz tu też z karty kontaktu (zakładka Dane).</p>
  </section>

  <?php if ($searched): ?>
  <section class="pv-panel" aria-labelledby="pvResH">
    <h2 id="pvResH" class="h6">Znalezione kartoteki: <?= count($found) ?><?= count($found) >= 200 ? ' (pokazano pierwsze 200)' : '' ?></h2>
    <?php if (!$found): ?>
      <p class="pv-muted mb-0">Nic nie spełnia kryterium.</p>
    <?php else: ?>
    <form method="get">
      <input type="hidden" name="view" value="preview">
      <input type="hidden" name="crit" value="<?= h($crit) ?>">
      <input type="hidden" name="years" value="<?= $years ?>">
      <div class="table-responsive" style="max-height:480px;overflow-y:auto">
        <table class="table table-sm align-middle mb-0">
          <caption class="visually-hidden">Kartoteki do wyboru</caption>
          <thead><tr>
            <th scope="col" style="width:2rem"><input type="checkbox" class="form-check-input" id="pvAll" aria-label="Zaznacz wszystkie, które można przetworzyć"></th>
            <th scope="col">Kartoteka</th><th scope="col">Typ / status</th><th scope="col">Ostatni ruch</th><th scope="col">Możliwość</th>
          </tr></thead>
          <tbody>
          <?php foreach ($found as $f): $blk = $f['blockers']; ?>
            <tr>
              <td><input type="checkbox" class="form-check-input pv-chk" name="ids[]" value="<?= (int)$f['id'] ?>"
                         <?= $blk ? 'disabled' : (($contactId === (int)$f['id']) ? 'checked' : '') ?>
                         aria-label="Wybierz <?= h($f['imie_nazwisko']) ?>"></td>
              <th scope="row" class="fw-normal">
                <a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$f['id'] ?>"><?= h($f['imie_nazwisko']) ?></a>
                <?php if (!empty($f['email'])): ?><span class="d-block small pv-muted"><?= h($f['email']) ?></span><?php endif; ?>
                <?php if (!(int)$f['crm_active']): ?><span class="d-block small pv-muted">nieaktywna</span><?php endif; ?>
              </th>
              <td class="small"><?= h($f['type']) ?> · <?= h($f['status']) ?></td>
              <td class="small text-nowrap"><?= h(substr((string)$f['last_touch'], 0, 10)) ?></td>
              <td class="small"><?= $blk ? '<span class="pv-bad">Zablokowana: ' . h(implode('; ', $blk)) . '</span>' : '<span class="pv-ok">Można przetworzyć</span>' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <fieldset class="mt-3">
        <legend class="small fw-semibold mb-1">Tryb</legend>
        <div class="form-check"><input class="form-check-input" type="radio" name="mode" id="pvMa" value="anonymize" checked>
          <label class="form-check-label" for="pvMa">Anonimizacja (zalecana) — rekordy zostają do statystyk, dane osobowe i treści znikają</label></div>
        <div class="form-check"><input class="form-check-input" type="radio" name="mode" id="pvMd" value="delete">
          <label class="form-check-label" for="pvMd">Usunięcie tam, gdzie od kartoteki nic nie zależy (pozostałe zostaną zanonimizowane)</label></div>
      </fieldset>
      <button class="btn btn-crm-primary btn-sm mt-2"><i class="bi bi-eye me-1" aria-hidden="true"></i>Pokaż podgląd zmian</button>
      <span class="small pv-muted ms-2">Podgląd niczego nie zmienia.</span>
    </form>
    <script>
    document.getElementById('pvAll')?.addEventListener('change', function () {
      document.querySelectorAll('.pv-chk:not(:disabled)').forEach(c => c.checked = this.checked);
    });
    </script>
    <?php endif; ?>
  </section>
  <?php endif; ?>

<?php else: /* ── PODGLĄD ── */ ?>
  <p><a href="<?= h($self . '?crit=' . urlencode($crit)) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wróć do wyboru</a></p>
  <?php if (!$plans): ?>
    <div class="pv-panel"><p class="mb-0">Nie wybrano żadnej kartoteki.</p></div>
  <?php else: ?>
  <section class="pv-panel" aria-labelledby="pvSumH">
    <h2 id="pvSumH" class="h6">Podsumowanie (tryb: <?= $mode === 'delete' ? 'usunięcie, gdzie możliwe' : 'anonimizacja' ?>)</h2>
    <p class="mb-2">
      Do anonimizacji: <strong><?= $tot['anonymize'] ?></strong> ·
      do usunięcia: <strong><?= $tot['delete'] ?></strong> ·
      zablokowanych (bez zmian): <strong><?= $tot['blocked'] ?></strong> ·
      rekordów do zmiany: <strong><?= $tot['records'] ?></strong>
    </p>
    <?php if ($agg): ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <caption class="visually-hidden">Zmiany w tabelach</caption>
      <thead><tr><th scope="col">Dane</th><th scope="col">Tabela</th><th scope="col">Co się stanie</th><th scope="col" class="text-end">Rekordów</th><th scope="col">Uwagi</th></tr></thead>
      <tbody>
      <?php foreach ($agg as $a): ?>
        <tr>
          <th scope="row" class="fw-normal"><?= h($a['label']) ?></th>
          <td><code><?= h($a['t']) ?></code></td>
          <td class="pv-do-<?= h($a['do']) ?>"><?= h($doLbl[$a['do']] ?? $a['do']) ?></td>
          <td class="text-end"><?= (int)$a['n'] ?></td>
          <td class="small pv-muted"><?= h($a['reason']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <p class="small pv-muted mt-2 mb-0">Poza CRM nic nie jest zmieniane: umowy, kartoteka osób i kadry, konta użytkowników, księgowość, Instytucja Szkoleniowa, Ewidencja TI i EZD zostają bez zmian.</p>
  </section>

  <section class="pv-panel" aria-labelledby="pvPerH">
    <h2 id="pvPerH" class="h6">Kartoteki</h2>
    <div class="table-responsive" style="max-height:420px;overflow-y:auto"><table class="table table-sm align-middle mb-0">
      <caption class="visually-hidden">Wynik dla każdej kartoteki</caption>
      <thead><tr><th scope="col">Kartoteka</th><th scope="col">Wynik</th><th scope="col">Szczegóły</th></tr></thead>
      <tbody>
      <?php foreach ($plans as $p): $c = $p['contact']; ?>
        <tr>
          <th scope="row" class="fw-normal"><a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$c['id'] ?>"><?= h($c['imie_nazwisko'] ?? ('#' . (int)$c['id'])) ?></a></th>
          <td class="small"><?php if ($p['mode'] === 'blocked'): ?><span class="pv-bad">Zablokowana</span>
            <?php elseif ($p['mode'] === 'delete'): ?><span class="pv-do-delete">Usunięcie</span>
            <?php else: ?><span class="pv-do-anon">Anonimizacja</span><?php endif; ?></td>
          <td class="small"><?php if ($p['mode'] === 'blocked'): ?><?= h(implode('; ', $p['blockers'])) ?>
            <?php else: ?><?= (int)$p['records'] ?> rekordów<?= ($mode === 'delete' && $p['mode'] === 'anonymize') ? ' · nie da się usunąć: od kartoteki zależą inne dane (' . (int)$p['dependents'] . ')' : '' ?><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>

  <?php $runIds = array_map(fn($p) => (int)$p['contact']['id'], array_filter($plans, fn($p) => $p['mode'] !== 'blocked')); ?>
  <?php $askIds = array_map(fn($p) => (int)$p['contact']['id'], array_filter($plans, fn($p) => $p['mode'] !== 'blocked' && filter_var(trim((string)($p['contact']['email'] ?? '')), FILTER_VALIDATE_EMAIL))); ?>
  <section class="pv-panel" aria-labelledby="pvAskH">
    <h2 id="pvAskH" class="h6">Wyślij osobie prośbę o potwierdzenie</h2>
    <p class="small mb-2">Każdy wniosek zakłada sprawę w EZD (JRWA 042) z pismem przychodzącym według wzoru żądania z art. 17 RODO. Każda osoba dostanie e-mail z numerem sprawy i jednorazowym linkiem ważnym <?= CRM_PRIVACY_LINK_DAYS ?> dni. Dane znikną dopiero wtedy, gdy sama potwierdzi usunięcie. Stan wniosku zobaczysz niżej, w części „Wnioski o usunięcie danych”.</p>
    <?php if (count($askIds) < count($runIds)): ?>
      <p class="small pv-bad mb-2">Kartotek bez poprawnego adresu e-mail: <?= count($runIds) - count($askIds) ?>. Do nich prośby nie wyślemy.</p>
    <?php endif; ?>
    <?php if (!$canAsk): ?>
      <p class="pv-bad mb-2"><i class="bi bi-lock" aria-hidden="true"></i> Wysłać prośbę może administrator albo rola z uprawnieniem CRM „Usuwanie i anonimizacja danych” na poziomie „Zapis”.</p>
    <?php endif; ?>
    <form method="post" id="pvAsk">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="op" value="request">
      <input type="hidden" name="mode" value="<?= h($mode) ?>">
      <?php foreach ($askIds as $rid): ?><input type="hidden" name="ids[]" value="<?= $rid ?>"><?php endforeach; ?>
      <button class="btn btn-crm-primary btn-sm"<?= ($canAsk && $askIds) ? '' : ' disabled' ?>>
        <i class="bi bi-envelope-check me-1" aria-hidden="true"></i>Wyślij prośbę do <?= count($askIds) ?> <?= count($askIds) === 1 ? 'osoby' : 'osób' ?>
      </button>
    </form>
    <script>
    document.getElementById('pvAsk')?.addEventListener('submit', function (e) {
      if (!confirm('Wysłać e-mail z prośbą o potwierdzenie usunięcia danych?')) e.preventDefault();
    });
    </script>
  </section>

  <?php if ($canRun && is_admin()): ?>
  <details class="pv-panel">
    <summary class="fw-semibold">Bez potwierdzenia osoby (np. retencja, brak adresu e-mail). Tylko administrator</summary>
    <form method="post" id="pvRun" class="mt-2">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="op" value="run">
      <input type="hidden" name="mode" value="<?= h($mode) ?>">
      <input type="hidden" name="crit" value="<?= h($crit) ?>">
      <input type="hidden" name="years" value="<?= $years ?>">
      <?php foreach ($runIds as $rid): ?><input type="hidden" name="ids[]" value="<?= $rid ?>"><?php endforeach; ?>
      <label class="form-label small fw-semibold mb-1" for="pvConfirm">Operacja jest nieodwracalna. Wpisz słowo ANONIMIZUJ</label>
      <div class="d-flex gap-2 flex-wrap">
        <input class="form-control form-control-sm" style="max-width:14rem" id="pvConfirm" name="confirm" autocomplete="off" required
               aria-describedby="pvConfirmHelp"<?= $runIds ? '' : ' disabled' ?>>
        <button class="btn btn-danger btn-sm"<?= $runIds ? '' : ' disabled' ?>>
          <i class="bi bi-eraser me-1" aria-hidden="true"></i>Wykonaj od razu dla <?= count($runIds) ?> kartotek
        </button>
      </div>
      <p id="pvConfirmHelp" class="small pv-muted mt-1 mb-0">Kartoteki zablokowane zostaną pominięte. W dzienniku zapisze się, kto, kiedy i ile rekordów, bez danych osobowych.</p>
    </form>
    <script>
    document.getElementById('pvRun')?.addEventListener('submit', function (e) {
      if (!confirm('Na pewno wykonać bez potwierdzenia osoby? Tej operacji nie da się cofnąć.')) e.preventDefault();
    });
    </script>
  </details>
  <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>

  <section class="pv-panel" id="wnioski" aria-labelledby="pvReqH">
    <h2 id="pvReqH" class="h6">Wnioski o usunięcie danych</h2>
    <?php if (!$reqs): ?>
      <p class="pv-muted mb-0">Nie ma jeszcze wniosków. Wniosek składa pracownik (podgląd wyżej) albo sama osoba w Panelu beneficjenta (Moje dane).</p>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <caption class="visually-hidden">Wnioski o usunięcie danych i ich stan</caption>
      <thead><tr><th scope="col">Nr</th><th scope="col">Kartoteka</th><th scope="col">Złożony</th><th scope="col">Stan</th><th scope="col">Wynik / powód</th><th scope="col"></th></tr></thead>
      <tbody>
      <?php foreach ($reqs as $q): ?>
        <tr>
          <td><?= (int)$q['id'] ?></td>
          <th scope="row" class="fw-normal">
            <?php if ($q['imie_nazwisko'] === null): ?><span class="pv-muted">kartoteka usunięta</span>
            <?php else: ?><a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$q['contact_id'] ?>"><?= h($q['imie_nazwisko']) ?></a><?php endif; ?>
          </th>
          <td class="small"><?= h(date('d.m.Y H:i', strtotime((string)$q['created_at']))) ?><span class="d-block pv-muted"><?= $q['source'] === 'portal' ? 'z portalu' : h($q['requester']) ?></span></td>
          <td class="small<?= in_array($q['status'], ['blocked', 'failed'], true) ? ' pv-bad' : ($q['status'] === 'done' ? ' pv-ok' : '') ?>"><?= h($reqSt[$q['status']] ?? $q['status']) ?>
            <?php if ($q['status'] === 'pending'): ?><span class="d-block pv-muted">link ważny do <?= h(date('d.m.Y', strtotime((string)$q['expires_at']))) ?></span><?php endif; ?>
            <?php if ($q['done_at']): ?><span class="d-block pv-muted"><?= h(date('d.m.Y H:i', strtotime((string)$q['done_at']))) ?></span><?php endif; ?></td>
          <td class="small"><?= h((string)($q['result'] ?: $q['note'] ?: '')) ?>
            <?php if (!empty($q['ezd_sprawa_id'])): ?><span class="d-block">EZD: <a href="<?= APP_URL ?>/ezd/sprawy/view.php?id=<?= (int)$q['ezd_sprawa_id'] ?>"><?= h((string)$q['ezd_znak']) ?></a></span><?php endif; ?></td>
          <td class="text-end">
            <?php if ($q['status'] === 'pending' && $canAsk): ?>
            <form method="post" onsubmit="return confirm('Anulować wniosek? Link w mailu przestanie działać.')">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="op" value="cancel_request">
              <input type="hidden" name="request_id" value="<?= (int)$q['id'] ?>">
              <button class="btn btn-sm btn-crm-outline py-0">Anuluj<span class="visually-hidden"> wniosek nr <?= (int)$q['id'] ?></span></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>

  <section class="pv-panel" id="dziennik" aria-labelledby="pvLogH">
    <h2 id="pvLogH" class="h6">Dziennik operacji</h2>
    <?php if (!$ops): ?>
      <p class="pv-muted mb-0">Nie wykonano jeszcze żadnej operacji.</p>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <caption class="visually-hidden">Wykonane operacje</caption>
      <thead><tr><th scope="col">Kiedy</th><th scope="col">Kto</th><th scope="col">Tryb i wybór</th><th scope="col" class="text-end">Zanonim.</th><th scope="col" class="text-end">Usun.</th><th scope="col" class="text-end">Pominięte</th><th scope="col" class="text-end">Rekordów</th><th scope="col">Tabele</th></tr></thead>
      <tbody>
      <?php foreach ($ops as $o): $tj = json_decode((string)$o['tables_json'], true) ?: []; ?>
        <tr>
          <td class="small text-nowrap"><?= h(date('d.m.Y H:i', strtotime((string)$o['created_at']))) ?></td>
          <td class="small"><?= h($o['user_name'] ?: '—') ?></td>
          <td class="small"><?= $o['mode'] === 'delete' ? 'usunięcie, gdzie możliwe' : 'anonimizacja' ?> · <?= h($o['criteria']) ?></td>
          <td class="text-end"><?= (int)$o['contacts_anonymized'] ?></td>
          <td class="text-end"><?= (int)$o['contacts_deleted'] ?></td>
          <td class="text-end"><?= (int)$o['contacts_blocked'] ?></td>
          <td class="text-end"><?= (int)$o['records'] ?></td>
          <td class="small pv-muted"><?= h(implode(', ', array_map(fn($t, $n) => ($tLabel[$t] ?? $t) . ': ' . $n, array_keys($tj), $tj))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>
</div>
<?php include __DIR__ . '/includes/footer_crm.php';
