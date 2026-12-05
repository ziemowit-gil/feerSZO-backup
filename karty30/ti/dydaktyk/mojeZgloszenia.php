<?php
/**
 * karty30/ti/dydaktyk/mojeZgloszenia.php — Zgłoszenia trenera do kierownika:
 * niedostępność (zakres dat) i wniosek o zmianę terminu lekcji. Decyzje: zgloszenia.php.
 */
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__, 3) . '/modules/ti_scheduler/logic/schedulerWorkflow.php';

$me  = dyd_require();
$uid = (int)$me['user_id'];
ti_sched_migrate();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dyd_token_check();
    $op = (string)($_POST['_op'] ?? '');
    if ($op === 'unavail') {
        $r = sc_request_unavailability($uid, trim((string)($_POST['date_from'] ?? '')), trim((string)($_POST['date_to'] ?? '')), (string)($_POST['leave_type'] ?? 'urlop'), (string)($_POST['reason'] ?? ''), trim((string)($_POST['time_from'] ?? '')), trim((string)($_POST['time_to'] ?? '')), (array)($_POST['course_ids'] ?? []));
        flash_set($r['ok'] ? 'success' : 'danger', $r['msg']);
    } elseif ($op === 'resched') {
        $r = sc_request_reschedule($uid, (int)($_POST['session_id'] ?? 0), trim((string)($_POST['date'] ?? '')), trim((string)($_POST['time_from'] ?? '')), trim((string)($_POST['time_to'] ?? '')), (string)($_POST['reason'] ?? ''));
        flash_set($r['ok'] ? 'success' : 'danger', $r['msg']);
    } elseif ($op === 'withdraw') {
        flash_set(sc_request_withdraw((int)($_POST['id'] ?? 0), $uid) ? 'success' : 'danger', 'Zgłoszenie wycofane.');
    }
    header('Location: mojeZgloszenia.php'); exit;
}

$mine = db_all("SELECT r.*, s.lesson_date AS s_date, s.time_from AS s_from, c.name AS course_name,
                       (SELECT COUNT(*) FROM k30_sc_request_items i WHERE i.request_id=r.id) AS n_items,
                       (SELECT COUNT(*) FROM k30_sc_request_items i WHERE i.request_id=r.id AND i.resolution='pending') AS n_open
                  FROM k30_sc_requests r
                  LEFT JOIN k30_ti_sessions s ON s.id=r.session_id LEFT JOIN k30_ti_courses c ON c.id=s.course_id
                 WHERE r.instructor_id=? ORDER BY r.id DESC LIMIT 50", [$uid]);
$upcoming = db_all("SELECT s.id, s.lesson_date, s.time_from, s.time_to, c.name AS course_name
                      FROM k30_ti_sessions s JOIN k30_ti_courses c ON c.id=s.course_id
                     WHERE COALESCE(s.instructor_id,c.instructor_id)=CAST(? AS INTEGER) AND s.lesson_date>=? AND s.status IN ('planned','reserved') AND s.draft_id IS NULL
                     ORDER BY s.lesson_date, s.time_from LIMIT 200", [$uid, date('Y-m-d')]);
$badge = ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger', 'cancelled' => 'secondary'];

$KP_TITLE  = 'Moje zgłoszenia — Panel dydaktyka';
$KP_TOPBAR = ['brand' => 'Panel dydaktyka', 'icon' => 'easel2', 'user' => (string)($me['name'] ?? ''), 'logout' => 'logout.php'];
$KP_BODY_CLASS = 'dyd-usos ti-skin';
include dirname(__DIR__) . '/kursant/_layout_head.php';
?>
<main id="main" class="dyd-wrap">
<?= flash_html() ?>
<h1 class="h3 fw-bold mb-1">Moje zgłoszenia</h1>
<p class="pu-muted mb-4">Zgłoś niedostępność albo poproś o zmianę terminu lekcji. Kierownik dostaje powiadomienie, decyduje o zastępstwie lub przełożeniu, a Ty dostajesz odpowiedź e-mailem.</p>
<div class="row g-4 mb-4 align-items-start">
  <section class="col-xl-6" aria-labelledby="mz-u-h"><div class="pu-card">
    <h2 class="h5 fw-bold mb-3" id="mz-u-h"><i class="bi bi-calendar-x me-2" aria-hidden="true"></i>Zgłoś niedostępność</h2>
    <form method="post" class="row g-3"><input type="hidden" name="_token" value="<?= h(dyd_token()) ?>"><input type="hidden" name="_op" value="unavail">
      <div class="col-sm-6"><label class="form-label fw-semibold" for="uf">Od dnia</label><input type="date" class="form-control" id="uf" name="date_from" required min="<?= date('Y-m-d') ?>"></div>
      <div class="col-sm-6"><label class="form-label fw-semibold" for="ut">Do dnia</label><input type="date" class="form-control" id="ut" name="date_to" required min="<?= date('Y-m-d') ?>"></div>
      <div class="col-sm-6"><label class="form-label fw-semibold" for="utf">Od godziny <span class="fw-normal">(nieobowiązkowo)</span></label><input type="time" class="form-control" id="utf" name="time_from" aria-describedby="uth"></div>
      <div class="col-sm-6"><label class="form-label fw-semibold" for="utt">Do godziny</label><input type="time" class="form-control" id="utt" name="time_to" aria-describedby="uth"></div>
      <div class="col-12 form-text mt-1" id="uth">Bez godzin: nieobecność przez cały dzień. Przy kilku dniach godziny dotyczą każdego z nich.</div>
      <?php $my_groups = db_all("SELECT id, name FROM k30_ti_courses WHERE instructor_id=? AND status NOT IN ('cancelled','archived') ORDER BY name", [$uid]); ?>
      <?php if (count($my_groups) > 1): ?>
      <fieldset class="col-12"><legend class="form-label fw-semibold fs-6 mb-1">Dotyczy grup</legend>
        <div class="row row-cols-1 row-cols-sm-2 g-1">
        <?php foreach ($my_groups as $g): ?><div class="col"><div class="form-check"><input class="form-check-input" type="checkbox" name="course_ids[]" value="<?= (int)$g['id'] ?>" id="ug<?= (int)$g['id'] ?>" aria-describedby="ugh"><label class="form-check-label" for="ug<?= (int)$g['id'] ?>"><?= h($g['name']) ?></label></div></div><?php endforeach; ?>
        </div>
        <div class="form-text" id="ugh">Nic nie zaznaczysz: zgłoszenie dotyczy wszystkich Twoich grup.</div>
      </fieldset>
      <?php endif; ?>
      <div class="col-sm-6"><label class="form-label fw-semibold" for="ul">Rodzaj</label><select class="form-select" id="ul" name="leave_type"><?php foreach (TI_LEAVE_TYPES as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
      <div class="col-12"><label class="form-label fw-semibold" for="ur">Powód, uwagi <span class="fw-normal">(nieobowiązkowo)</span></label><textarea class="form-control" id="ur" name="reason" rows="2" maxlength="500"></textarea></div>
      <div class="col-12"><button class="btn btn-primary"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij do kierownika</button></div>
    </form></div></section>
  <section class="col-xl-6" aria-labelledby="mz-r-h"><div class="pu-card">
    <h2 class="h5 fw-bold mb-3" id="mz-r-h"><i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>Wniosek o zmianę terminu lekcji</h2>
    <?php if (!$upcoming): ?>
    <p class="mb-0">Nie masz zaplanowanych lekcji, których termin można zmienić.</p>
    <?php else: ?>
    <form method="post" class="row g-3"><input type="hidden" name="_token" value="<?= h(dyd_token()) ?>"><input type="hidden" name="_op" value="resched">
      <div class="col-12"><label class="form-label fw-semibold" for="rs">Lekcja</label><select class="form-select" id="rs" name="session_id" required><option value="">Wybierz lekcję</option>
        <?php foreach ($upcoming as $s): ?><option value="<?= (int)$s['id'] ?>"><?= h(date('d.m.Y', strtotime((string)$s['lesson_date'])) . ', ' . substr($s['time_from'], 0, 5) . '–' . substr($s['time_to'], 0, 5) . ' · ' . $s['course_name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-6"><label class="form-label fw-semibold" for="rd">Nowa data</label><input type="date" class="form-control" id="rd" name="date" required min="<?= date('Y-m-d') ?>"></div>
      <div class="col-6 col-sm-3"><label class="form-label fw-semibold" for="rf">Od</label><input type="time" class="form-control" id="rf" name="time_from" required></div>
      <div class="col-6 col-sm-3"><label class="form-label fw-semibold" for="rt">Do</label><input type="time" class="form-control" id="rt" name="time_to" required></div>
      <div class="col-12"><label class="form-label fw-semibold" for="rr">Powód <span class="fw-normal">(nieobowiązkowo)</span></label><textarea class="form-control" id="rr" name="reason" rows="2" maxlength="500"></textarea></div>
      <div class="col-12"><button class="btn btn-primary"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij wniosek</button></div>
    </form>
    <?php endif; ?>
  </div></section>
</div>
<h2 class="h5 fw-bold">Historia zgłoszeń</h2>
<?php if (!$mine): ?>
<div class="pu-card"><p class="mb-0">Nie masz jeszcze zgłoszeń.</p></div>
<?php else: foreach ($mine as $r): $st = (string)$r['status']; ?>
<article class="pu-lcard <?= $st === 'pending' ? 'pu-l-wait' : ($st === 'approved' ? 'pu-l-done' : 'pu-l-off') ?>">
  <div class="pu-lcard-main">
    <div class="pu-lcard-date">Zgłoszono <?= h(date('d.m.Y H:i', strtotime((string)$r['created_at']))) ?>
      <span class="badge text-bg-<?= $badge[$st] ?? 'secondary' ?> ms-1"><?= h(SC_REQ_STATUSES[$st] ?? $st) ?></span></div>
    <h3 class="pu-lcard-title"><?= $r['type'] === 'reschedule' ? 'Zmiana terminu lekcji' : 'Niedostępność' ?></h3>
    <div class="pu-lcard-meta"><?php if ($r['type'] === 'reschedule'): ?><?= h($r['course_name'] . ': ' . $r['s_date']) ?> → <?= h($r['proposed_date'] . ' ' . $r['proposed_from'] . '–' . $r['proposed_to']) ?>
      <?php else: ?><?= h($r['date_from'] . ' – ' . $r['date_to']) ?> · lekcji: <?= (int)$r['n_items'] ?><?= $st === 'approved' && (int)$r['n_open'] ? ' (do rozstrzygnięcia: ' . (int)$r['n_open'] . ')' : '' ?><?php endif; ?></div>
    <?php if (trim((string)$r['decision_note']) !== ''): ?><p class="mb-1"><strong>Uwagi kierownika:</strong> <?= h($r['decision_note']) ?></p><?php endif; ?>
    <?php if ($st === 'pending'): ?><div class="pu-lcard-actions"><form method="post"><input type="hidden" name="_token" value="<?= h(dyd_token()) ?>"><input type="hidden" name="_op" value="withdraw"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-outline-dark">Wycofaj zgłoszenie</button></form></div><?php endif; ?>
  </div>
</article>
<?php endforeach; endif; ?>
</main>
<?php include dirname(__DIR__) . '/kursant/_layout_foot.php'; ?>
