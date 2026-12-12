<?php
/**
 * karty30/ti/dydaktyk/start.php — strona startowa panelu prowadzącego w widoku „portal” (2026-12-05).
 *
 * Widok „portal” (modules/ti_dyd_menu, dydMenuLayout() === 'portal') pokazuje wszystkie ekrany panelu 1:1, w wyglądzie
 * Portalu beneficjenta (karty30/ti/assets/dyd_portal.css). Ta strona to jego start, jak uczestnik/index.php:
 * dzisiejsze zajęcia (z linkiem do zajęć zdalnych i do karty lekcji), kafelki „Na skróty” do najczęstszych rzeczy
 * prowadzącego (zajęcia, obecność, oceny, zadania, materiały, wiadomości i komunikaty, protokoły) i najbliższe zajęcia.
 * Kafelki prowadzą do tych samych zakładek co w klasycznym panelu (index.php?tab=…).
 * W innych układach (górne menu, menu boczne) start.php przekierowuje na Pulpit.
 */
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__, 3) . '/includes/ti_notices.php';
require_once dirname(__DIR__, 3) . '/includes/ti_protocols.php';
require_once dirname(__DIR__, 3) . '/modules/ti_dyd_menu/logic/dydMenu.php';

$me  = dyd_require();
$uid = (int)$me['user_id'];
if (dyd_mode() === 'konsultacje') { header('Location: konsultacjeStart.php'); exit; }
if (dydMenuLayout($uid) !== 'portal') { header('Location: index.php?tab=pulpit'); exit; }

/** Lekcje prowadzącego w przedziale dat: własne grupy (bez zastępstwa w lekcji) albo zastępstwo przypisane do niego. */
function dyd_pt_lessons(int $uid, array $courseIds, string $from, string $to, int $limit): array {
    $in = $courseIds ? implode(',', array_map('intval', $courseIds)) : '0';
    try {
        return db_all(
            "SELECT s.id, s.course_id, s.lesson_date, s.time_from, s.time_to, s.topic, s.status, s.lesson_method, s.meeting_url,
                    c.name AS course_name, c.default_meeting_url AS course_url
             FROM k30_ti_sessions s JOIN k30_ti_courses c ON c.id=s.course_id
             WHERE s.lesson_date BETWEEN ? AND ? AND s.status='planned'
               AND (s.instructor_id=? OR (COALESCE(s.instructor_id,0)=0 AND s.course_id IN ($in)))
             ORDER BY s.lesson_date, s.time_from LIMIT " . (int)$limit,
            [$from, $to, $uid]);
    } catch (\Throwable $e) { error_log('[dyd start] ' . $e->getMessage()); return []; }
}

$own   = k30_ti_instructor_courses($uid, true);
$ids   = array_map(fn($c) => (int)$c['id'], $own);
$today = date('Y-m-d');
$now   = date('H:i');
$todayRows = array_values(array_filter(dyd_pt_lessons($uid, $ids, $today, $today, 20),
    fn($r) => (substr((string)$r['time_to'], 0, 5) ?: '23:59') >= $now));
$next = dyd_pt_lessons($uid, $ids, date('Y-m-d', strtotime('+1 day')), date('Y-m-d', strtotime('+60 days')), 6);

// Liczniki na kafelkach (te same źródła co Pulpit i menu boczne)
$nMsg = 0;
if ($ids) {
    try {
        $nMsg = (int)(db_one(
            "SELECT COUNT(*) AS c FROM k30_ti_messages m
             WHERE m.sender='student' AND m.is_read=0 AND m.student_id IN (
                 SELECT DISTINCT sa.id FROM k30_ti_student_accounts sa JOIN k30_ti_enrollments e ON e.client_id=sa.client_id
                 WHERE e.course_id IN (" . implode(',', $ids) . ") AND e.status='active')")['c'] ?? 0);
    } catch (\Throwable $e) {}
}
$nNot = 0;  try { $nNot = ti_notices_unread_count_instructor($uid); } catch (\Throwable $e) {}
$nProt = 0; try { $nProt = count(ti_protocol_pending_months_for_instructor($uid)); } catch (\Throwable $e) {}
$nLc = 0;
try { require_once dirname(__DIR__, 3) . '/modules/ti_lesson_control/logic/lessonControl.php'; $nLc = tiLcInstructorPendingCount($uid); } catch (\Throwable $e) {}

$days = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];
$hm   = fn($t) => substr((string)$t, 0, 5);
$span = fn($r) => $hm($r['time_from']) !== '' ? $hm($r['time_from']) . ($hm($r['time_to']) !== '' ? '–' . $hm($r['time_to']) : '') : '';
$lessonUrl = fn($r) => 'index.php?course=' . (int)$r['course_id'] . '&tab=lekcje&lesson=' . (int)$r['id'];

$tiles = [
    ['index.php?tab=lekcje',       'calendar-week',    'Zajęcia i lekcje',   'Terminy, tematy, karta lekcji', 0, ''],
    ['index.php?tab=plan',         'calendar3',        'Plan zajęć',         'Plan grupy w tygodniach', 0, ''],
    ['index.php?tab=lekcje', 'person-check',  'Lista obecności',    'Obecność zapisujesz w karcie lekcji', 0, ''],
    ['index.php?tab=nieobecnosci', 'person-x',         'Nieobecności',       'Kto opuścił zajęcia, usprawiedliwienia', 0, ''],
    ['index.php?tab=oceny',        'journal-bookmark', 'Oceny',              'Dziennik ocen grupy', 0, ''],
    ['index.php?tab=zadania',      'journal-check',    'Zadania domowe',     'Zadania i oddane prace', 0, ''],
    ['index.php?tab=materialy',    'collection-play',  'Materiały',          'Pliki i linki dla grupy', 0, ''],
    ['index.php?tab=uczestnicy',   'people',           'Uczestnicy',         'Lista kursantów w grupie', 0, ''],
    ['index.php?tab=wiadomosci',   'chat-dots',        'Wiadomości',         'Rozmowy z kursantami', $nMsg, 'nieprzeczytanych'],
    ['index.php?tab=komunikaty',   'megaphone',        'Komunikaty',         'Ogłoszenia placówki', $nNot, 'nieprzeczytanych'],
    ['protokoly_moje.php',         'clipboard-check',  'Moje protokoły',     'Zatwierdzanie i podpis miesięcznych protokołów', $nProt, 'do zamknięcia'],
    ['kontrolaWpisow.php',         'journal-text',     'Moje wpisy',         'Zaległe wpisy w dzienniku', $nLc, 'zaległych'],
    ['index.php?tab=dostepnosc',   'calendar-check',   'Moja dostępność',    'Kiedy możesz prowadzić zajęcia', 0, ''],
    ['mojeZgloszenia.php',         'inbox',            'Moje zgłoszenia',    'Niedostępność, zmiana terminu', 0, ''],
    ['index.php?tab=pulpit',       'house',            'Pulpit',             'Pełne podsumowanie jak w klasycznym panelu', 0, ''],
];

$KP_TITLE      = 'Start — Panel dydaktyka';
$KP_TOPBAR     = ['brand' => 'Panel dydaktyka', 'icon' => 'easel2', 'user' => (string)($me['name'] ?? ''), 'logout' => 'logout.php'];
$KP_BODY_CLASS = 'dyd-usos ti-skin';
$KP_SKIP_TAB_MEMORY = true;
include dirname(__DIR__) . '/kursant/_layout_head.php';
?>
<main id="main" class="container-fluid dyd-content dyd-wrap py-4" tabindex="-1">
  <h1>Start</h1>
  <p class="dyd-pt-intro">Dzień dobry<?= !empty($me['name']) ? ', ' . h(explode(' ', trim((string)$me['name']))[0]) : '' ?>. Dziś jest <?= h($days[(int)date('w')]) ?>, <?= h(date('d.m.Y')) ?>.</p>
  <?= flash_html() ?>

  <?php if ($todayRows): ?>
  <section class="dyd-pt-today" aria-labelledby="dyd-pt-today-h">
    <h2 class="dyd-pt-today-h" id="dyd-pt-today-h"><i class="bi bi-broadcast" aria-hidden="true"></i>Dziś prowadzisz zajęcia</h2>
    <ul class="list-unstyled mb-0">
    <?php foreach ($todayRows as $r):
      $link = (string)$r['lesson_method'] === 'stacjonarna' ? '' : ti_bbb_staff_link(trim((string)$r['meeting_url']) ?: trim((string)$r['course_url']));
      if (!preg_match('~^https?://~i', $link)) $link = '';
      $lbl = $r['course_name'] . ($span($r) !== '' ? ', ' . $span($r) : ''); ?>
      <li class="dyd-pt-today-row">
        <span><strong><?= $span($r) !== '' ? h($span($r)) : 'Dziś' ?></strong> · <?= h($r['course_name']) ?><?= trim((string)$r['topic']) !== '' ? ' · ' . h($r['topic']) : '' ?><?= (string)$r['lesson_method'] === 'stacjonarna' ? ' · stacjonarnie' : '' ?></span>
        <span class="d-flex flex-wrap gap-2">
          <?php if ($link !== ''): ?><a class="btn btn-primary" href="<?= h($link) ?>" target="_blank" rel="noopener"><i class="bi bi-camera-video me-1" aria-hidden="true"></i>Dołącz do zajęć<span class="visually-hidden"> <?= h($lbl) ?> (nowa karta)</span></a><?php endif; ?>
          <a class="btn btn-outline-dark" href="<?= h($lessonUrl($r)) ?>"><i class="bi bi-person-check me-1" aria-hidden="true"></i>Lekcja i obecność<span class="visually-hidden">: <?= h($lbl) ?></span></a>
        </span>
      </li>
    <?php endforeach; ?>
    </ul>
  </section>
  <?php elseif (!$own): ?>
  <div class="dyd-pt-card mb-3"><p class="mb-0">Nie prowadzisz teraz żadnej grupy. Jeśli to pomyłka, napisz do kierownika instytucji, żeby przypisał Cię jako prowadzącego.</p></div>
  <?php endif; ?>

  <h2 class="dyd-pt-h2" id="dyd-pt-skroty">Na skróty</h2>
  <ul class="dyd-pt-tiles" aria-labelledby="dyd-pt-skroty">
    <?php foreach ($tiles as [$href, $icon, $label, $desc, $n, $nl]): ?>
    <li><a class="dyd-pt-tile" href="<?= h($href) ?>"><i class="bi bi-<?= h($icon) ?>" aria-hidden="true"></i>
      <span><strong><?= h($label) ?><?php if ($n > 0): ?> <span class="badge text-bg-danger"><?= (int)$n ?><span class="visually-hidden"> <?= h($nl) ?></span></span><?php endif; ?></strong><small><?= h($desc) ?></small></span></a></li>
    <?php endforeach; ?>
  </ul>

  <?php if ($own): ?>
  <h2 class="dyd-pt-h2" id="dyd-pt-next">Najbliższe zajęcia</h2>
  <div class="dyd-pt-card">
    <?php if ($next): ?>
    <ul class="dyd-pt-next" aria-labelledby="dyd-pt-next">
      <?php foreach ($next as $r): ?>
      <li><span class="dyd-pt-when"><?= h($days[(int)date('w', strtotime((string)$r['lesson_date']))]) ?>, <?= h(date('d.m', strtotime((string)$r['lesson_date']))) ?><?= $span($r) !== '' ? ', ' . h($span($r)) : '' ?></span>
        <a href="<?= h($lessonUrl($r)) ?>"><?= h($r['course_name']) ?><?= trim((string)$r['topic']) !== '' ? ' — ' . h($r['topic']) : '' ?></a></li>
      <?php endforeach; ?>
    </ul>
    <p class="mb-0 mt-2"><a href="index.php?tab=lekcje">Wszystkie zajęcia</a></p>
    <?php else: ?>
    <p class="mb-0">W najbliższych 60 dniach nie masz zaplanowanych zajęć.</p>
    <?php endif; ?>
  </div>
  <h2 class="dyd-pt-h2" id="dyd-pt-grupy">Moje grupy</h2>
  <ul class="dyd-pt-tiles" aria-labelledby="dyd-pt-grupy">
    <?php foreach ($own as $c): ?>
    <li><a class="dyd-pt-tile" href="index.php?course=<?= (int)$c['id'] ?>&amp;tab=lekcje"><i class="bi bi-people" aria-hidden="true"></i>
      <span><strong><?= h($c['name']) ?></strong><small><?= (int)($c['enrolled_count'] ?? 0) ?> <?= (int)($c['enrolled_count'] ?? 0) === 1 ? 'kursant' : 'kursantów' ?><?= !empty($c['is_co_instructor']) ? ' · współprowadzisz' : '' ?></small></span></a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</main>
<?php include dirname(__DIR__) . '/kursant/_layout_foot.php'; ?>
