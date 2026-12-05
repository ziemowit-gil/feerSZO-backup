<?php
/**
 * karty30/ti/dydaktyk/zajecia.php — „Moje zajęcia i plan” w widoku „portal” (2026-12-05).
 * Lekcje grup prowadzącego jak „Lekcje i terminy” w portalu kursanta: karty wg miesięcy, filtr Nadchodzące / Odbyte / Odwołane,
 * wyszukiwarka. Zmiany (temat, obecność, przełożenie, odwołanie) — w karcie lekcji klasycznego panelu (ta sama logika).
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_portal_frame.php';
[$me, $uid, $courses, $cur] = dyd_pf_boot('lekcje');

$view = in_array($_GET['w'] ?? '', ['nadchodzace', 'odbyte', 'odwolane', 'wszystkie'], true) ? $_GET['w'] : 'nadchodzace';
$all  = (int)($_GET['course'] ?? -1) === 0;   // „Wszystkie moje grupy”
$ids  = $all ? array_map(fn($c) => (int)$c['id'], $courses) : ($cur ? [$cur] : []);
$rows = [];
if ($ids) {
    $in = implode(',', array_map('intval', $ids));
    $rows = db_all(
        "SELECT s.id, s.course_id, s.lesson_date, s.time_from, s.time_to, s.topic, s.status, s.lesson_method, s.meeting_url,
                c.name AS course_name, c.default_meeting_url AS course_url,
                (SELECT COUNT(*) FROM k30_ti_attendance a WHERE a.session_id=s.id AND a.attended=1) AS present
         FROM k30_ti_sessions s JOIN k30_ti_courses c ON c.id=s.course_id
         WHERE s.course_id IN ($in) AND (COALESCE(s.instructor_id,0)=0 OR s.instructor_id=?)
         ORDER BY s.lesson_date, s.time_from", [$uid]);
}
$today = date('Y-m-d');
$isOff = fn($r) => str_starts_with((string)$r['status'], 'cancel');
$isDone = fn($r) => !$isOff($r) && ($r['lesson_date'] < $today || in_array($r['status'], ['held', 'individual_change', 'remote_material'], true));
$rows = array_values(array_filter($rows, fn($r) => match ($view) {
    'odbyte' => $isDone($r), 'odwolane' => $isOff($r),
    'nadchodzace' => !$isOff($r) && !$isDone($r), default => true,
}));
if ($view === 'odbyte' || $view === 'odwolane') $rows = array_reverse($rows);
$hm = fn($t) => substr((string)$t, 0, 5);
$q = fn(array $p) => 'zajecia.php?' . http_build_query($p + ['course' => $all ? 0 : $cur, 'w' => $view]);

dyd_pf_begin($me, 'Moje zajęcia i plan');
if (!$courses) { echo dyd_pf_no_courses(); dyd_pf_end(); exit; }
?>
<form method="get" action="zajecia.php" class="pu-toolbar mb-2">
  <label class="fw-semibold" for="pf-course">Grupa</label>
  <select class="form-select" id="pf-course" name="course" style="max-width:26rem">
    <option value="0"<?= $all ? ' selected' : '' ?>>Wszystkie moje grupy</option>
    <?php foreach ($courses as $c): ?><option value="<?= (int)$c['id'] ?>"<?= !$all && (int)$c['id'] === $cur ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?>
  </select>
  <input type="hidden" name="w" value="<?= h($view) ?>">
  <button class="btn btn-outline-dark">Pokaż</button>
</form>
<div class="pu-toolbar">
  <div class="pu-seg-tabs" role="group" aria-label="Które zajęcia pokazać">
    <?php foreach (['nadchodzace' => 'Nadchodzące', 'odbyte' => 'Odbyte', 'odwolane' => 'Odwołane', 'wszystkie' => 'Wszystkie'] as $k => $l): ?>
    <a href="<?= h($q(['w' => $k])) ?>"<?= $view === $k ? ' aria-current="page"' : '' ?>><?= $l ?></a>
    <?php endforeach; ?>
  </div>
  <div class="pu-toolbar-search"><i class="bi bi-search" aria-hidden="true"></i>
    <label class="visually-hidden" for="pf-q">Szukaj w zajęciach</label>
    <input type="search" class="form-control" id="pf-q" placeholder="Szukaj: temat, grupa, data" data-pu-filter=".pu-lcard" aria-describedby="pf-q-out"></div>
  <a class="btn btn-outline-dark" href="index.php?tab=plan"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Plan w tygodniach</a>
</div>
<p id="pf-q-out" class="pu-muted small" aria-live="polite"></p>
<?php if (!$rows): ?>
<div class="pu-card"><p class="mb-0"><?= ['nadchodzace' => 'Nie masz zaplanowanych zajęć.', 'odbyte' => 'Nie ma jeszcze odbytych zajęć.', 'odwolane' => 'Żadne zajęcia nie zostały odwołane.', 'wszystkie' => 'Brak zajęć.'][$view] ?></p></div>
<?php endif;
$month = '';
foreach ($rows as $r):
    $ts = strtotime((string)$r['lesson_date']);
    $m = DYD_PF_MONTHS[(int)date('n', $ts)] . ' ' . date('Y', $ts);
    if ($m !== $month): if ($month !== '') echo '</div>'; $month = $m; ?>
<div data-pu-group><h2 class="pu-month"><?= h($m) ?></h2>
<?php endif;
    $off = $isOff($r); $done = $isDone($r); $isToday = $r['lesson_date'] === $today;
    [$cls, $st, $stc] = $off ? ['pu-l-off', 'Odwołane', 'pu-st-off'] : ($done ? ['pu-l-done', 'Odbyte', 'pu-st-done'] : ($isToday ? ['', 'Dziś', 'pu-st-wait'] : ['', 'Zaplanowane', 'pu-st-plan']));
    $link = (string)$r['lesson_method'] === 'stacjonarna' ? '' : (trim((string)$r['meeting_url']) ?: trim((string)$r['course_url']));
    if (!preg_match('~^https?://~i', $link)) $link = '';
    $span = $hm($r['time_from']) !== '' ? $hm($r['time_from']) . ($hm($r['time_to']) !== '' ? '–' . $hm($r['time_to']) : '') : '';
    $lbl = $r['course_name'] . ', ' . date('d.m', $ts); ?>
<article class="pu-lcard <?= $cls ?>" id="l<?= (int)$r['id'] ?>">
  <div class="pu-lcard-when" aria-hidden="true"><span class="pu-lcard-day"><?= date('j', $ts) ?></span><span class="pu-lcard-mon"><?= DYD_PF_MON3[(int)date('n', $ts)] ?></span></div>
  <div class="pu-lcard-main">
    <div class="pu-lcard-date"><?= h(DYD_PF_DAYS[(int)date('w', $ts)]) ?>, <?= date('d.m.Y', $ts) ?><?= $span !== '' ? ', ' . h($span) : '' ?> <span class="pu-st <?= $stc ?>"><?= $st ?></span></div>
    <h3 class="pu-lcard-title"><?= trim((string)$r['topic']) !== '' ? h($r['topic']) : 'Temat do uzupełnienia' ?></h3>
    <div class="pu-lcard-meta"><?= h($r['course_name']) ?> · <?= (string)$r['lesson_method'] === 'stacjonarna' ? 'stacjonarnie' : 'zdalnie' ?><?= $done ? ' · obecnych: ' . (int)$r['present'] : '' ?></div>
    <div class="pu-lcard-actions">
      <?php if ($link !== '' && !$off && !$done): ?><a class="btn btn-primary" href="<?= h($link) ?>" target="_blank" rel="noopener"><i class="bi bi-camera-video me-1" aria-hidden="true"></i>Dołącz<span class="visually-hidden"> do zajęć <?= h($lbl) ?> (nowa karta)</span></a><?php endif; ?>
      <?php if (!$off && $r['lesson_date'] <= $today): ?><a class="btn btn-outline-dark" href="obecnosc.php?course=<?= (int)$r['course_id'] ?>&amp;lesson=<?= (int)$r['id'] ?>"><i class="bi bi-person-check me-1" aria-hidden="true"></i>Obecność<span class="visually-hidden">: <?= h($lbl) ?></span></a><?php endif; ?>
      <a class="btn btn-outline-dark" href="index.php?course=<?= (int)$r['course_id'] ?>&amp;tab=lekcje&amp;lesson=<?= (int)$r['id'] ?>"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Karta lekcji<span class="visually-hidden">: <?= h($lbl) ?></span></a>
    </div>
  </div>
</article>
<?php endforeach; if ($month !== '') echo '</div>'; ?>
<?php dyd_pf_end();
