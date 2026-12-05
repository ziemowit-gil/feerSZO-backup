<?php
/**
 * karty30/ti/dydaktyk/oceny.php — „Oceny i zadania” w widoku „portal” (2026-12-05).
 * Oceny grupy (kursant → oceny i średnia ważona) z formularzem wystawienia oceny oraz zadania domowe z liczbą oddanych
 * i ocenionych prac. Zapis ocen idzie do index.php (_op=grade_save, te same sprawdzenia: zapis w grupie, oceny włączone,
 * powiadomienie); sprawdzanie prac i edycja zadań — w zakładce Zadania klasycznego panelu.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_portal_frame.php';
[$me, $uid, $courses, $cur] = dyd_pf_boot('oceny');

$karta = ($_GET['karta'] ?? '') === 'zadania' ? 'zadania' : 'oceny';
$CATS = k30_ti_grade_categories();
$people = $cur ? db_all(
    "SELECT e.client_id, cl.name FROM k30_ti_enrollments e JOIN k30_clients cl ON cl.id=e.client_id
     WHERE e.course_id=? AND e.status='active' ORDER BY cl.name", [$cur]) : [];
$grades = [];
if ($cur) foreach (db_all("SELECT * FROM k30_ti_grades WHERE course_id=? ORDER BY created_at, id", [$cur]) as $g) $grades[(int)$g['client_id']][] = $g;
$course = $cur ? k30_ti_course_get($cur) : null;
$gradesOn = $course && (!array_key_exists('grades_enabled', $course) || !empty($course['grades_enabled']));
$hw = $cur ? k30_ti_homework_list($cur) : [];
$avg = function (array $gs): ?float {
    $s = 0; $w = 0;
    foreach ($gs as $g) if ($g['value_num'] !== null && $g['value_num'] !== '') { $s += (float)$g['value_num'] * (float)$g['weight']; $w += (float)$g['weight']; }
    return $w > 0 ? round($s / $w, 2) : null;
};

dyd_pf_begin($me, 'Oceny i zadania');
if (!$courses) { echo dyd_pf_no_courses(); dyd_pf_end(); exit; }
echo dyd_pf_course_form($courses, $cur, 'oceny.php', ['karta' => $karta]);
?>
<ul class="pu-tabs">
  <li><a href="oceny.php?course=<?= (int)$cur ?>"<?= $karta === 'oceny' ? ' aria-current="page"' : '' ?>><i class="bi bi-award" aria-hidden="true"></i>Oceny</a></li>
  <li><a href="oceny.php?course=<?= (int)$cur ?>&amp;karta=zadania"<?= $karta === 'zadania' ? ' aria-current="page"' : '' ?>><i class="bi bi-journal-check" aria-hidden="true"></i>Zadania domowe</a></li>
</ul>
<?php if ($karta === 'oceny'): ?>
  <?php if (!$gradesOn): ?>
  <div class="pu-card mb-3"><p class="mb-0">Oceny w tej grupie są wyłączone. Włączysz je w zakładce <a href="index.php?course=<?= (int)$cur ?>&amp;tab=oceny">Oceny klasycznego panelu</a>.</p></div>
  <?php elseif (!$people): ?>
  <div class="pu-card mb-3"><p class="mb-0">W grupie nie ma zapisanych kursantów.</p></div>
  <?php else: ?>
  <section class="pu-card mb-4" aria-labelledby="pf-g-new">
    <h2 class="h5 fw-bold" id="pf-g-new">Wystaw ocenę</h2>
    <form method="post" action="index.php" class="row g-3">
      <?= dyd_pf_hidden($cur, 'oceny.php?course=' . $cur, 'grade_save') ?>
      <div class="col-md-6"><label class="form-label fw-semibold" for="pf-g-c">Kursant</label>
        <select class="form-select" id="pf-g-c" name="client_id" required><option value="">Wybierz</option>
          <?php foreach ($people as $p): ?><option value="<?= (int)$p['client_id'] ?>"><?= h($p['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="pf-g-cat">Za co</label>
        <select class="form-select" id="pf-g-cat" name="category">
          <?php foreach ($CATS as $k => $c): ?><option value="<?= h($k) ?>" data-w="<?= (int)$c['weight'] ?>"><?= h($c['label']) ?> (waga <?= (int)$c['weight'] ?>)</option><?php endforeach; ?></select></div>
      <div class="col-sm-4"><label class="form-label fw-semibold" for="pf-g-v">Ocena</label>
        <input class="form-control" id="pf-g-v" name="value_text" required maxlength="10" aria-describedby="pf-g-vh"><div class="form-text" id="pf-g-vh">Np. 5, 4+, 3-, np (nieprzygotowany).</div></div>
      <div class="col-sm-3"><label class="form-label fw-semibold" for="pf-g-w">Waga</label>
        <input class="form-control" id="pf-g-w" name="weight" inputmode="decimal" value="3"></div>
      <div class="col-sm-5"><label class="form-label fw-semibold" for="pf-g-d">Opis <span class="fw-normal">(nieobowiązkowo)</span></label>
        <input class="form-control" id="pf-g-d" name="description" maxlength="200"></div>
      <div class="col-12 d-flex flex-wrap align-items-center gap-3">
        <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="notify" value="1" id="pf-g-n" checked><label class="form-check-label" for="pf-g-n">Powiadom kursanta</label></div>
        <button class="btn btn-primary ms-auto"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Wystaw ocenę</button>
      </div>
    </form>
    <script>(function () { var c = document.getElementById('pf-g-cat'), w = document.getElementById('pf-g-w');
      function s() { w.value = c.options[c.selectedIndex].getAttribute('data-w'); } c.addEventListener('change', s); s(); })();</script>
  </section>
  <h2 class="h5 fw-bold">Oceny grupy</h2>
  <div class="pu-ltable table-responsive pu-card p-0">
    <table class="table mb-0">
      <caption class="visually-hidden">Oceny kursantów grupy i średnia ważona</caption>
      <thead><tr><th scope="col">Kursant</th><th scope="col">Oceny</th><th scope="col">Średnia</th></tr></thead>
      <tbody>
      <?php foreach ($people as $p): $gs = $grades[(int)$p['client_id']] ?? []; $a = $avg($gs); ?>
        <tr><th scope="row"><?= h($p['name']) ?></th>
          <td data-l="Oceny"><?php if (!$gs): ?><span class="pu-muted">Brak ocen</span><?php else: foreach ($gs as $g): ?>
            <span class="pu-st pu-st-plan me-1 mb-1" title="<?= h(k30_ti_grade_category_label((string)$g['category']) . ', waga ' . (float)$g['weight'] . ((string)$g['description'] !== '' ? ': ' . $g['description'] : '')) ?>"><?= h($g['value_text']) ?><span class="visually-hidden"> (<?= h(k30_ti_grade_category_label((string)$g['category'])) ?>, waga <?= (float)$g['weight'] ?>)</span></span>
          <?php endforeach; endif; ?></td>
          <td data-l="Średnia"><?= $a !== null ? h(number_format($a, 2, ',', '')) : '—' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="mt-3"><a href="index.php?course=<?= (int)$cur ?>&amp;tab=oceny">Poprawianie i usuwanie ocen, oceny końcowe — w zakładce Oceny klasycznego panelu</a></p>
  <?php endif; ?>
<?php else: ?>
  <div class="pu-toolbar"><a class="btn btn-primary" href="index.php?course=<?= (int)$cur ?>&amp;tab=zadania"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Dodaj zadanie</a></div>
  <?php if (!$hw): ?>
  <div class="pu-card"><p class="mb-0">W tej grupie nie ma jeszcze zadań domowych.</p></div>
  <?php else: foreach ($hw as $h): $toCheck = (int)$h['sub_count'] - (int)$h['graded_count']; ?>
  <article class="pu-lcard <?= $toCheck > 0 ? 'pu-l-wait' : ((int)$h['sub_count'] > 0 ? 'pu-l-done' : '') ?>">
    <div class="pu-lcard-main">
      <h3 class="pu-lcard-title"><?= h($h['title'] ?? 'Zadanie') ?></h3>
      <div class="pu-lcard-meta"><?= !empty($h['lesson_date']) ? 'Do lekcji z ' . date('d.m.Y', strtotime((string)$h['lesson_date'])) . ' · ' : '' ?><?= !empty($h['due_at']) ? 'termin ' . h(date('d.m.Y H:i', strtotime((string)$h['due_at']))) . ' · ' : '' ?>oddane: <?= (int)$h['sub_count'] ?>, ocenione: <?= (int)$h['graded_count'] ?>
        <?php if ($toCheck > 0): ?> <span class="pu-st pu-st-wait">Do sprawdzenia: <?= $toCheck ?></span><?php endif; ?></div>
      <div class="pu-lcard-actions"><a class="btn btn-outline-dark" href="index.php?course=<?= (int)$cur ?>&amp;tab=zadania#hw<?= (int)$h['id'] ?>">Sprawdź prace i edytuj<span class="visually-hidden">: <?= h($h['title'] ?? '') ?></span></a></div>
    </div>
  </article>
  <?php endforeach; endif; ?>
<?php endif; ?>
<?php dyd_pf_end();
