<?php
/**
 * uczestnik/_oceny_view.php — „Oceny” w Portalu beneficjenta (2026-12-03).
 * Te same dane co zakładka Oceny panelu kursanta: oceny końcowe z zatwierdzonych protokołów (ti_protocol_final_grades_for_client)
 * i oceny bieżące (k30_ti_client_grades) ze średnią ważoną per kurs; wyłączenie ocen dla osoby i kursu respektowane.
 * Zmienne z kursant.php: $kid, $self.
 */
require_once dirname(__DIR__) . '/includes/ti_protocols.php';
try { $grades = k30_ti_client_grades($kid); } catch (\Throwable $e) { $grades = []; }
$enabled = true;
try { $enabled = k30_ti_client_grades_enabled($kid); } catch (\Throwable $e) {}
if (!$enabled) $grades = [];
else $grades = array_values(array_filter($grades, function ($g) { try { return k30_ti_course_grades_enabled((int)$g['course_id']); } catch (\Throwable $e) { return true; } }));
$final = [];
try { $final = ti_protocol_final_grades_for_client($kid); } catch (\Throwable $e) {}
$byCourse = [];
foreach ($grades as $g) $byCourse[(string)$g['course_name']][] = $g;
$cls = function ($v): string { if ($v === null || $v === '') return 'plan'; $v = (float)$v; return $v >= 4 ? 'done' : ($v >= 3 ? 'plan' : ($v >= 2 ? 'wait' : 'off')); };
$fmtAvg = fn(?float $a) => $a === null ? '—' : number_format($a, 2, ',', '');
?>
<div class="pu-lv" x-data="{ course: 'all' }">
  <?php if (!$grades && !$final): ?>
    <p class="pu-muted">Nie masz jeszcze ocen. Pojawią się tutaj, gdy prowadzący je wystawi.</p>
  <?php else: ?>
  <div class="pu-toolbar">
    <?php if (count($byCourse) > 1): ?>
    <div><label class="form-label small fw-semibold mb-1" for="puOc">Kurs</label>
      <select id="puOc" class="form-select" x-model="course"><option value="all">Wszystkie kursy</option>
        <?php foreach (array_keys($byCourse) as $i => $cn): ?><option value="c<?= $i ?>"><?= h($cn) ?></option><?php endforeach; ?></select></div>
    <?php endif; ?>
    <?php if ($grades): ?><a class="btn btn-outline-dark align-self-end" href="<?= h($self('oceny')) ?>&amp;pdf=1"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>Pobierz oceny (PDF)</a><?php endif; ?>
  </div>

  <?php if ($final): ?>
  <section class="mb-4" aria-labelledby="ocF">
    <h2 class="h5" id="ocF">Oceny końcowe</h2>
    <div class="table-responsive pu-card p-0 pu-ltable"><table class="table mb-0">
      <caption class="visually-hidden">Oceny końcowe z zatwierdzonych protokołów</caption>
      <thead><tr><th scope="col">Kurs</th><th scope="col">Okres</th><th scope="col">Ocena</th><th scope="col">Uwagi</th></tr></thead>
      <tbody><?php foreach ($final as $f): ?>
        <tr><th scope="row" class="fw-semibold"><?= h($f['course_name']) ?></th><td data-l="Okres"><?= h($f['period'] !== '' ? $f['period'] : '—') ?></td>
          <td data-l="Ocena"><span class="pu-st pu-st-<?= $cls(k30_ti_grade_parse_num((string)$f['value'])) ?> fs-6"><?= h($f['value']) ?></span></td><td data-l="Uwagi"><?= h($f['note'] ?: '—') ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
  </section>
  <?php endif; ?>

  <?php $i = 0; foreach ($byCourse as $cn => $list): $avg = k30_ti_grades_average($list); $key = 'c' . $i++; ?>
  <section class="mb-4" aria-labelledby="oc<?= $key ?>" x-show="course==='all' || course==='<?= $key ?>'">
    <div class="d-flex flex-wrap align-items-baseline gap-2 mb-2">
      <h2 class="h5 mb-0 me-auto" id="oc<?= $key ?>"><?= h($cn) ?></h2>
      <span>Średnia ważona: <span class="pu-st pu-st-<?= $cls($avg) ?> fs-6"><?= h($fmtAvg($avg)) ?></span></span>
    </div>
    <div class="table-responsive pu-card p-0 pu-ltable"><table class="table mb-0">
      <caption class="visually-hidden">Oceny: <?= h($cn) ?></caption>
      <thead><tr><th scope="col">Ocena</th><th scope="col">Za co</th><th scope="col">Kategoria</th><th scope="col">Waga</th><th scope="col">Data</th><th scope="col">Wystawił(a)</th></tr></thead>
      <tbody><?php foreach ($list as $g): ?>
        <tr>
          <th scope="row"><span class="pu-st pu-st-<?= $cls($g['value_num']) ?> fs-6"><?= h($g['value_text']) ?></span></th>
          <td data-l="Za co"><?= trim((string)$g['description']) !== '' ? h($g['description']) : '<span class="pu-muted">—</span>' ?><?= !empty($g['session_date']) ? '<span class="d-block small pu-muted">lekcja ' . h(date('d.m.Y', strtotime((string)$g['session_date']))) . (trim((string)$g['session_topic']) !== '' ? ': ' . h($g['session_topic']) : '') . '</span>' : '' ?></td>
          <td data-l="Kategoria"><?= h(k30_ti_grade_category_label((string)$g['category'])) ?></td>
          <td data-l="Waga"><?= h(rtrim(rtrim(number_format((float)$g['weight'], 2, ',', ''), '0'), ',') ?: '1') ?></td>
          <td data-l="Data" class="text-nowrap"><?= h(date('d.m.Y', strtotime((string)$g['graded_at']))) ?></td>
          <td data-l="Wystawił(a)"><?= h($g['graded_by_name'] ?: '—') ?></td>
        </tr>
      <?php endforeach; ?></tbody></table></div>
  </section>
  <?php endforeach; ?>
  <?php endif; ?>
</div>
