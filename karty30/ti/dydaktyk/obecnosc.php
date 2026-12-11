<?php
/**
 * karty30/ti/dydaktyk/obecnosc.php — „Lista obecności” w widoku „portal” (2026-12-05).
 * Wybór lekcji (domyślnie dzisiejsza, inaczej ostatnia odbyta albo zaplanowana do dziś) i lista zapisanych z polami „obecny”.
 * Zapis idzie do index.php (_op=save_attendance) — te same sprawdzenia co w karcie lekcji (okres zamknięty, grupa zamknięta,
 * lekcja z przyszłości, praca własna) i ta sama zmiana statusu lekcji; po zapisie powrót tutaj (_ret).
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_portal_frame.php';
[$me, $uid, $courses, $cur] = dyd_pf_boot('lekcje');

$today = date('Y-m-d');
$lessons = $cur ? db_all(
    "SELECT id, lesson_date, time_from, time_to, topic, status FROM k30_ti_sessions
     WHERE course_id=? AND lesson_date<=? AND status NOT LIKE 'cancel%' AND (COALESCE(instructor_id,0)=0 OR instructor_id=?)
     ORDER BY lesson_date DESC, time_from DESC LIMIT 60", [$cur, $today, $uid]) : [];
$lid = (int)($_GET['lesson'] ?? 0);
$byId = array_column($lessons, null, 'id');
if (!isset($byId[$lid])) $lid = (int)($lessons[0]['id'] ?? 0);
$lesson = $byId[$lid] ?? null;
$people = $lesson ? k30_ti_session_attendance($lid) : [];
require_once dirname(__DIR__, 3) . '/modules/rodo_register/lib/ConsentLog.php';
try { $imgMap = ConsentLog::imageMap(array_column($people, 'client_id')); } catch (\Throwable $e) { $imgMap = []; }
$bbb = null;
if ($lesson) {
    require_once dirname(__DIR__, 3) . '/modules/ti_bbb/lib/TiBbbPresence.php';
    try { $bbb = TiBbbPresence::forSession($lid); } catch (\Throwable $e) { $bbb = null; }
    if ($bbb && !$bbb['any']) $bbb = null;
}
$bbbSuggest = $bbb ? array_keys(array_filter($bbb['clients'], fn($m) => $m >= $bbb['threshold'])) : [];
$saved = $lesson ? (bool)db_one("SELECT 1 FROM k30_ti_attendance WHERE session_id=? LIMIT 1", [$lid]) : false;
$hm = fn($t) => substr((string)$t, 0, 5);
$lessonLabel = fn($l) => date('d.m.Y', strtotime((string)$l['lesson_date'])) . ($hm($l['time_from']) !== '' ? ', ' . $hm($l['time_from']) : '')
    . (trim((string)$l['topic']) !== '' ? ' — ' . $l['topic'] : '');

dyd_pf_begin($me, 'Lista obecności');
if (!$courses) { echo dyd_pf_no_courses(); dyd_pf_end(); exit; }
echo dyd_pf_course_form($courses, $cur, 'obecnosc.php');
if (!$lessons): ?>
<div class="pu-card"><p class="mb-0">W tej grupie nie ma jeszcze lekcji do dziś. Obecność zapiszesz w dniu zajęć.</p></div>
<?php dyd_pf_end(); exit; endif; ?>
<form method="get" action="obecnosc.php" class="pu-toolbar mb-3">
  <input type="hidden" name="course" value="<?= (int)$cur ?>">
  <label class="fw-semibold" for="pf-lesson">Lekcja</label>
  <select class="form-select" id="pf-lesson" name="lesson" style="max-width:30rem">
    <?php foreach ($lessons as $l): ?><option value="<?= (int)$l['id'] ?>"<?= (int)$l['id'] === $lid ? ' selected' : '' ?>><?= h($lessonLabel($l)) ?></option><?php endforeach; ?>
  </select>
  <button class="btn btn-outline-dark">Pokaż</button>
</form>

<section class="pu-card" aria-labelledby="pf-att-h">
  <h2 class="h5 fw-bold" id="pf-att-h"><?= h($lessonLabel($lesson)) ?></h2>
  <p class="pu-muted"><?= $saved ? 'Obecność jest zapisana. Możesz ją poprawić i zapisać jeszcze raz.' : 'Obecność nie jest jeszcze zapisana. Zaznacz osoby obecne i zapisz.' ?>
    <?= ($lesson['status'] ?? '') === 'remote_material' ? ' To praca własna prowadzącego: po zapisie wszyscy zostaną oznaczeni jako obecni.' : '' ?></p>
  <?php if (!$people): ?>
  <p class="mb-0">W grupie nie ma zapisanych kursantów.</p>
  <?php else: ?>
  <form method="post" action="index.php" id="pf-att">
    <?= dyd_pf_hidden($cur, 'obecnosc.php?course=' . $cur . '&lesson=' . $lid, 'save_attendance') ?>
    <input type="hidden" name="session_id" value="<?= (int)$lid ?>">
    <input type="hidden" name="_tab" value="lekcje">
    <fieldset>
      <legend class="visually-hidden">Obecni na lekcji</legend>
      <?php if ($bbb): $others = array_filter($bbb['others'], fn($o) => $o['role'] !== 'MODERATOR'); ?>
      <div class="pu-card mb-3" style="border-left:6px solid #1E6DFF">
        <h3 class="h6 fw-bold mb-1"><i class="bi bi-camera-video me-1" aria-hidden="true"></i>Obecność z BigBlueButton</h3>
        <p class="mb-2">W pokoju zajęć było <?= count($bbb['clients']) ?> <?= count($bbb['clients']) === 1 ? 'osoba' : 'osób' ?> z listy grupy.
          Za obecnych system uznaje osoby, które były co najmniej <?= (int)$bbb['threshold'] ?> min. To tylko podpowiedź: sprawdź i zapisz obecność.</p>
        <?php if ($others): ?><p class="mb-2">Spoza listy albo z nierozpoznanym nazwiskiem:
          <?= h(implode(', ', array_map(fn($o) => $o['name'] . ' (' . $o['minutes'] . ' min)', $others))) ?>.</p><?php endif; ?>
        <button type="button" class="btn btn-primary btn-sm" data-pf-bbb="<?= h(json_encode(array_map('intval', $bbbSuggest))) ?>"<?= $bbbSuggest ? '' : ' disabled' ?>>
          Zaznacz obecnych według BBB (<?= count($bbbSuggest) ?>)</button>
      </div>
      <?php endif; ?>
      <div class="d-flex flex-wrap gap-2 mb-2">
        <button type="button" class="btn btn-outline-dark btn-sm" data-pf-all="1">Zaznacz wszystkich</button>
        <button type="button" class="btn btn-outline-dark btn-sm" data-pf-all="0">Odznacz wszystkich</button>
      </div>
      <ul class="list-unstyled mb-0">
        <?php foreach ($people as $p): $cid = (int)$p['client_id']; $off = !empty($p['cancelled']); ?>
        <li class="d-flex flex-wrap align-items-center gap-2 py-2 border-bottom">
          <div class="form-check mb-0 flex-grow-1">
            <input class="form-check-input pf-att-cb" type="checkbox" name="attended[]" value="<?= $cid ?>" id="pf-a<?= $cid ?>"<?= !empty($p['attended']) ? ' checked' : '' ?><?= $off ? ' disabled' : '' ?>>
            <label class="form-check-label" for="pf-a<?= $cid ?>"><?= h($p['client_name']) ?></label>
          </div>
          <?php if ($bbb): $bm = (int)($bbb['clients'][$cid] ?? 0); ?>
          <span class="pu-st <?= $bm >= $bbb['threshold'] ? 'pu-st-done' : 'pu-st-wait' ?>">BBB: <?= $bm ?> min</span>
          <?php endif; ?>
          <?= ConsentLog::imageBadge($imgMap[$cid] ?? null) ?>
          <?php if ($off): ?><span class="pu-st pu-st-off">Udział odwołany</span>
          <?php elseif (!empty($p['no_show'])): ?><span class="pu-st pu-st-wait">Nie pojawił się</span><?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
    </fieldset>
    <div class="d-flex flex-wrap gap-2 mt-3">
      <button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Zapisz obecność</button>
      <a class="btn btn-outline-dark" href="index.php?course=<?= (int)$cur ?>&amp;tab=lekcje&amp;lesson=<?= (int)$lid ?>">Karta lekcji (odwołania, usprawiedliwienia)</a>
    </div>
  </form>
  <script>document.querySelectorAll('[data-pf-all]').forEach(function (b) { b.addEventListener('click', function () {
    document.querySelectorAll('#pf-att .pf-att-cb:not(:disabled)').forEach(function (c) { c.checked = b.getAttribute('data-pf-all') === '1'; }); }); });
  document.querySelectorAll('[data-pf-bbb]').forEach(function (b) { b.addEventListener('click', function () {
    var ids = JSON.parse(b.getAttribute('data-pf-bbb') || '[]').map(String);
    document.querySelectorAll('#pf-att .pf-att-cb:not(:disabled)').forEach(function (c) { c.checked = ids.indexOf(c.value) !== -1; }); }); });</script>
  <?php endif; ?>
</section>
<?php dyd_pf_end();
