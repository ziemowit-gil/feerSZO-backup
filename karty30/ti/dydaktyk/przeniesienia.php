<?php
/**
 * karty30/ti/dydaktyk/przeniesienia.php — przenoszenie uczestników między grupami (kierownik).
 * Pojedynczo (link z listy uczestników grupy: ?from=&clients[]=) albo zbiorczo (wybór grupy i zaznaczenie osób).
 * Logika i log: modules/tiTransfer/logic/transfer.php.
 */
require_once __DIR__ . '/auth.php';
require_once dirname(dirname(dirname(__DIR__))) . '/modules/tiTransfer/logic/transfer.php';

karty30_migrate();
TiTransfer::migrate();

$me = dyd_require();
if (!dyd_is_staff()) { header('Location: index.php'); exit; }
$dyd_uid  = (int)$me['user_id'];
$dyd_name = (string)($me['name'] ?? '');

$in = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$from    = (int)($in['from'] ?? 0);
$to      = (int)($in['to'] ?? 0);
$sel     = array_values(array_unique(array_filter(array_map('intval', (array)($in['clients'] ?? [])))));
$mode    = isset(TiTransfer::MODES[$in['mode'] ?? '']) ? (string)$in['mode'] : 'close';
$endD    = (string)($in['end_date'] ?? '');
$startD  = (string)($in['start_date'] ?? '');
if ($endD === '' && $startD === '') {   // domyślnie: koniec roku / początek nowego, w ciągu roku dziś
    $endD = date('m') === '12' ? date('Y-12-31') : date('Y-m-d');
    $startD = date('m') === '12' ? (date('Y') + 1) . '-01-01' : date('Y-m-d');
}
$reason  = trim((string)($in['reason'] ?? ''));
$copy    = $_SERVER['REQUEST_METHOD'] === 'POST' ? !empty($_POST['copy_lessons']) : true;
$op      = (string)($_POST['op'] ?? '');
$preview = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dyd_token_check();
    if ($op === 'cancel_scheduled') {
        $ok = TiTransfer::cancelScheduled((int)($_POST['id'] ?? 0), $dyd_uid, $dyd_name);
        flash_set($ok ? 'success' : 'danger', $ok ? 'Zaplanowane przeniesienie anulowano.' : 'Tego przeniesienia nie da się już anulować.');
        header('Location: przeniesienia.php'); exit;
    }
    if ($op === 'notify') {
        $b = (string)($_POST['batch'] ?? '');
        $n = TiTransfer::notify($b, !empty($_POST['n_mail']), !empty($_POST['n_sms']));
        flash_set('success', 'Powiadomienia: e-maile ' . $n['mail'] . ', SMS ' . $n['sms'] . ($n['skipped'] ? ', pominięto ' . $n['skipped'] : '') . '.');
        header('Location: przeniesienia.php?batch=' . urlencode($b)); exit;
    }
    if ($op === 'preview' || $op === 'run') {
        $preview = TiTransfer::check($from, $to, $sel, $mode, $mode === 'full' ? date('Y-m-d') : $endD, $mode === 'full' ? date('Y-m-d') : $startD);
        if ($op === 'run' && $preview['ok_ids'] && (!$preview['warnings'] || !empty($_POST['confirm_over']))) {
            $res = TiTransfer::run($from, $to, $sel, $mode, $endD, $startD, $reason, $copy, $dyd_uid, $dyd_name);
            $_SESSION['ti_transfer_res'][$res['batch'] ?: 'x'] = $res;
            if ($res['batch'] === '' || (!$res['done'] && !$res['scheduled'])) {
                flash_set('danger', 'Nikogo nie przeniesiono. ' . implode(' ', $res['skipped']));
            } else {
                header('Location: przeniesienia.php?batch=' . urlencode($res['batch'])); exit;
            }
        } elseif ($op === 'run' && $preview['warnings'] && empty($_POST['confirm_over'])) {
            $preview['errors'][] = 'Potwierdź przekroczenie limitu miejsc albo zmień wybór.';
        }
    }
}

$batch = (string)($_GET['batch'] ?? '');
$batchRows = $batch !== '' ? TiTransfer::batchRows($batch) : [];
$batchRes  = $_SESSION['ti_transfer_res'][$batch] ?? null;

$courses = db_all("SELECT c.id, c.name, c.is_active, c.closed_at, c.max_students,
                          (SELECT COUNT(*) FROM k30_ti_enrollments e WHERE e.course_id = c.id AND e.status = 'active') AS n
                     FROM k30_ti_courses c WHERE COALESCE(c.status,'') <> 'deleted' ORDER BY c.is_active DESC, c.name");
$activeTargets = array_filter($courses, fn($c) => !empty($c['is_active']) && empty($c['closed_at']));
$people = $from ? TiTransfer::participants($from) : [];
$recent = TiTransfer::recent(25);

$KP_TITLE  = 'Przenoszenie uczestników — Panel dydaktyka';
$KP_TOPBAR = ['brand' => 'Panel dydaktyka', 'icon' => 'easel2', 'user' => $dyd_name, 'logout' => 'logout.php'];
$KP_BODY_CLASS = 'dyd-usos ti-skin';
include dirname(__DIR__) . '/kursant/_layout_head.php';
$_skin_css = __DIR__ . '/../assets/ti_skin.css';
$STATUS = ['done' => 'wykonane', 'scheduled' => 'zaplanowane', 'cancelled' => 'anulowane', 'failed' => 'błąd'];
?>
<link rel="stylesheet" href="../assets/ti_skin.css?v=<?= is_file($_skin_css) ? (int)filemtime($_skin_css) : 1 ?>">
<?php $KIER_CUR = 'przeniesienia.php'; $KIER_LABEL = 'Przenoszenie uczestników'; include __DIR__ . '/_kierownik_bar.php'; ?>

<main id="main" class="dyd-wrap">
<?= flash_html() ?>
<h1 class="h4 mb-3">Przenoszenie uczestników między grupami</h1>

<?php if ($batch !== '' && $batchRows): $f = $batchRows[0]; ?>
<section class="card mb-4" aria-labelledby="sumH">
  <div class="card-body">
    <h2 class="h5" id="sumH">Podsumowanie przeniesienia</h2>
    <div role="status" aria-live="polite">
      <p class="mb-2">Z grupy <strong><?= h($f['from_name']) ?></strong> do <strong><?= h($f['to_name']) ?></strong>,
        <?= $f['mode'] === 'full' ? 'przeniesienie całkowite' : 'koniec udziału ' . h(TiTransfer::d((string)$f['end_date'])) . ', start ' . h(TiTransfer::d((string)$f['start_date'])) ?>.
        <?php if ((int)$f['copied_lessons'] > 0): ?>Skopiowano zajęć do nowej grupy: <?= (int)$f['copied_lessons'] ?>.<?php endif; ?></p>
    </div>
    <ul class="mb-2">
      <?php foreach ($batchRows as $t): ?>
      <li><?= h($t['name']) ?>: <?= h($STATUS[$t['status']] ?? $t['status']) ?><?= $t['status'] === 'scheduled' ? ' na ' . h(TiTransfer::d((string)$t['start_date'])) : '' ?><?= $t['notified_at'] ? ', powiadomiono' : '' ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($batchRes && $batchRes['skipped']): ?>
    <div class="alert alert-warning py-2"><p class="mb-1 fw-semibold">Pominięto:</p><ul class="mb-0"><?php foreach ($batchRes['skipped'] as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if (array_filter($batchRows, fn($t) => !$t['notified_at'] && in_array($t['status'], ['done', 'scheduled'], true))): ?>
    <form method="post" class="border-top pt-3 mt-2">
      <input type="hidden" name="_token" value="<?= h(dyd_token()) ?>">
      <input type="hidden" name="op" value="notify">
      <input type="hidden" name="batch" value="<?= h($batch) ?>">
      <h3 class="h6">Powiadomienie uczestników</h3>
      <p class="small mb-2">Uczestnik, a przy osobie niepełnoletniej także opiekun, dostanie wiadomość:</p>
      <blockquote class="border-start border-3 ps-3 small text-body-secondary">Od <?= h(TiTransfer::d((string)$f['start_date'])) ?> uczestniczy Pani/Pan w zajęciach w grupie <?= h($f['to_name']) ?> zamiast w grupie <?= h($f['from_name']) ?>. Dotychczasowe ustalenia, w tym stawki i sposób rozliczania, zostają bez zmian. Frekwencja, oceny i rozliczenia z poprzedniej grupy zostają w jej historii. Aktualny plan zajęć jest w panelu uczestnika.</blockquote>
      <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="n_mail" id="nMail" value="1" checked><label class="form-check-label" for="nMail">E-mail</label></div>
      <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="n_sms" id="nSms" value="1"><label class="form-check-label" for="nSms">SMS</label></div>
      <button type="submit" class="btn btn-primary btn-sm ms-2"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij powiadomienie</button>
    </form>
    <?php endif; ?>
    <a class="btn btn-outline-secondary btn-sm mt-2" href="przeniesienia.php">Nowe przeniesienie</a>
  </div>
</section>
<?php endif; ?>

<form method="get" class="card mb-3" aria-labelledby="srcH">
  <div class="card-body">
    <h2 class="h5" id="srcH">1. Grupa źródłowa</h2>
    <div class="d-flex flex-wrap gap-2 align-items-end">
      <div>
        <label class="form-label" for="srcSel">Z grupy</label>
        <select class="form-select" id="srcSel" name="from" required>
          <option value="">wybierz grupę</option>
          <?php foreach ($courses as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= $from === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?> (<?= (int)$c['n'] ?>)<?= empty($c['is_active']) || !empty($c['closed_at']) ? ', zamknięta' : '' ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <button type="submit" class="btn btn-outline-primary">Pokaż uczestników</button>
    </div>
  </div>
</form>

<?php if ($from): ?>
<form method="post" class="card mb-4" aria-labelledby="selH" id="trForm">
  <div class="card-body">
    <input type="hidden" name="_token" value="<?= h(dyd_token()) ?>">
    <input type="hidden" name="from" value="<?= $from ?>">
    <h2 class="h5" id="selH">2. Uczestnicy</h2>
    <?php if (!$people): ?>
    <p class="text-body-secondary">Ta grupa nie ma aktywnych uczestników.</p>
    <?php else: ?>
    <fieldset class="mb-3">
      <legend class="visually-hidden">Uczestnicy do przeniesienia</legend>
      <div class="form-check mb-2">
        <input class="form-check-input" type="checkbox" id="selAll" <?= count($sel) === count($people) ? 'checked' : '' ?>
               onchange="document.querySelectorAll('.tr-cl').forEach(function(c){c.checked=this.checked;}, this); trCount();">
        <label class="form-check-label fw-semibold" for="selAll">Zaznacz wszystkich aktywnych (<?= count($people) ?>)</label>
      </div>
      <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-1">
        <?php foreach ($people as $p): ?>
        <div class="col"><div class="form-check">
          <input class="form-check-input tr-cl" type="checkbox" name="clients[]" value="<?= (int)$p['client_id'] ?>" id="cl<?= (int)$p['client_id'] ?>" <?= in_array((int)$p['client_id'], $sel, true) ? 'checked' : '' ?> onchange="trCount()">
          <label class="form-check-label" for="cl<?= (int)$p['client_id'] ?>"><?= h($p['name']) ?></label>
        </div></div>
        <?php endforeach; ?>
      </div>
      <p class="small text-body-secondary mt-2 mb-0" id="trCnt" aria-live="polite"></p>
    </fieldset>

    <h2 class="h5">3. Dokąd i jak</h2>
    <div class="row g-3 mb-2">
      <div class="col-md-6">
        <label class="form-label" for="toSel">Do grupy</label>
        <select class="form-select" id="toSel" name="to" required>
          <option value="">wybierz grupę</option>
          <?php foreach ($activeTargets as $c): if ((int)$c['id'] === $from) continue; ?>
          <option value="<?= (int)$c['id'] ?>" <?= $to === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?> (<?= (int)$c['n'] ?><?= (int)$c['max_students'] > 0 ? ' z ' . (int)$c['max_students'] : '' ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-6">
        <label class="form-label" for="reason">Powód (opcjonalnie)</label>
        <input type="text" class="form-control" id="reason" name="reason" maxlength="500" value="<?= h($reason) ?>">
      </div>
    </div>
    <fieldset class="mb-2">
      <legend class="form-label fs-6">Rodzaj przeniesienia</legend>
      <div class="form-check">
        <input class="form-check-input" type="radio" name="mode" id="mClose" value="close" <?= $mode === 'close' ? 'checked' : '' ?> onchange="trMode()">
        <label class="form-check-label" for="mClose">Przepisz z zamknięciem w starej grupie <span class="text-body-secondary small">(historia zostaje w starej grupie)</span></label>
      </div>
      <div class="form-check">
        <input class="form-check-input" type="radio" name="mode" id="mFull" value="full" <?= $mode === 'full' ? 'checked' : '' ?> onchange="trMode()" aria-describedby="mFullH">
        <label class="form-check-label" for="mFull">Przenieś całkowicie</label>
        <div class="form-text mt-0" id="mFullH">Korekta przed startem zajęć: zapis zmienia grupę bez nowej historii. Tylko dla osób bez obecności, ocen i rozliczeń w starej grupie.</div>
      </div>
    </fieldset>
    <div class="row g-3 mb-2" id="trDates"<?= $mode === 'full' ? ' hidden' : '' ?>>
      <div class="col-6 col-md-3">
        <label class="form-label" for="endD">Koniec w starej grupie</label>
        <input type="date" class="form-control" id="endD" name="end_date" value="<?= h($endD) ?>">
      </div>
      <div class="col-6 col-md-3">
        <label class="form-label" for="startD">Start w nowej grupie</label>
        <input type="date" class="form-control" id="startD" name="start_date" value="<?= h($startD) ?>" aria-describedby="startH">
      </div>
      <div class="col-12 form-text mt-0" id="startH">Start w przyszłości oznacza przeniesienie zaplanowane: wykona się samo w dniu startu.</div>
    </div>
    <div class="form-check mb-3">
      <input class="form-check-input" type="checkbox" name="copy_lessons" id="copyL" value="1" <?= $copy ? 'checked' : '' ?> aria-describedby="copyH">
      <label class="form-check-label" for="copyL">Skopiuj zajęcia starej grupy od daty startu do nowej grupy jako zaplanowane</label>
      <div class="form-text mt-0" id="copyH">Bez odwołanych i roboczych. Terminy, które nowa grupa już ma, są pomijane.</div>
    </div>

    <?php if ($preview): ?>
    <div role="alert" class="mb-3">
      <?php if ($preview['errors']): ?>
      <div class="alert alert-danger py-2"><ul class="mb-0"><?php foreach ($preview['errors'] as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div>
      <?php endif; ?>
      <?php if ($preview['warnings']): ?>
      <div class="alert alert-warning py-2">
        <ul class="mb-2"><?php foreach ($preview['warnings'] as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="confirm_over" id="confOver" value="1"><label class="form-check-label" for="confOver">Przenieś mimo przekroczenia limitu</label></div>
      </div>
      <?php endif; ?>
      <?php if ($preview['ok_ids'] && !$preview['errors'] && !$preview['warnings']): ?>
      <div class="alert alert-success py-2 mb-0">Można przenieść: <?= count($preview['ok_ids']) ?> os.</div>
      <?php elseif ($preview['ok_ids']): ?>
      <p class="small mb-0">Gotowe do przeniesienia: <?= count($preview['ok_ids']) ?> os. Osoby z błędami zostaną pominięte.</p>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="d-flex gap-2">
      <button type="submit" name="op" value="preview" class="btn btn-outline-primary">Sprawdź</button>
      <button type="submit" name="op" value="run" class="btn btn-primary"><i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>Przenieś</button>
    </div>
    <?php endif; ?>
  </div>
</form>
<?php endif; ?>

<?php if ($recent): ?>
<section aria-labelledby="recH">
  <h2 class="h5" id="recH">Ostatnie przeniesienia</h2>
  <div class="table-responsive">
  <table class="table table-sm align-middle">
    <thead><tr><th scope="col">Kiedy</th><th scope="col">Uczestnik</th><th scope="col">Z grupy</th><th scope="col">Do grupy</th><th scope="col">Start</th><th scope="col">Status</th><th scope="col">Kto</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
    <tbody>
    <?php foreach ($recent as $t): ?>
      <tr>
        <td class="text-nowrap"><a href="przeniesienia.php?batch=<?= h(urlencode($t['batch'])) ?>"><?= h(date('d.m.Y H:i', strtotime((string)$t['created_at']))) ?></a></td>
        <td><?= h($t['name']) ?></td>
        <td><?= h($t['from_name']) ?></td>
        <td><?= h($t['to_name']) ?></td>
        <td class="text-nowrap"><?= h(TiTransfer::d((string)$t['start_date'])) ?></td>
        <td><?= h($STATUS[$t['status']] ?? $t['status']) ?><?= $t['error'] !== '' ? ': ' . h($t['error']) : '' ?></td>
        <td><?= h($t['by_name']) ?></td>
        <td>
          <?php if ($t['status'] === 'scheduled'): ?>
          <form method="post" onsubmit="return confirm('Anulować zaplanowane przeniesienie?')">
            <input type="hidden" name="_token" value="<?= h(dyd_token()) ?>"><input type="hidden" name="op" value="cancel_scheduled"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger">Anuluj<span class="visually-hidden"> przeniesienie: <?= h($t['name']) ?></span></button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>
<?php endif; ?>
</main>
<script>
function trCount() {
  var n = document.querySelectorAll('.tr-cl:checked').length, el = document.getElementById('trCnt');
  if (el) el.textContent = 'Zaznaczono: ' + n;
}
function trMode() {
  var full = document.getElementById('mFull'), d = document.getElementById('trDates');
  if (full && d) d.hidden = full.checked;
}
trCount();
</script>
<?php include dirname(__DIR__) . '/kursant/_layout_foot.php'; ?>
