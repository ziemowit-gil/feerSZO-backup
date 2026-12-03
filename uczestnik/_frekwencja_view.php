<?php
/**
 * uczestnik/_frekwencja_view.php — „Frekwencja” w Portalu beneficjenta (2026-12-03).
 * Odbyte lekcje kursanta (k30_ti_client_lessons) z obecnością: podsumowanie, pasek frekwencji dla każdego kursu i lista lekcji
 * z filtrem. Jak w panelu kursanta: nie liczą się praca własna prowadzącego (remote_material) i kursy bez liczenia frekwencji.
 * Zmienne z kursant.php: $kid, $self.
 */
try { $all = k30_ti_client_lessons($kid, 2000); } catch (\Throwable $e) { $all = []; }
$today = date('Y-m-d');
$rows = []; $sum = ['n' => 0, 'ok' => 0, 'exc' => 0, 'abs' => 0]; $per = [];
foreach ($all as $l) {
    if ((string)$l['lesson_date'] > $today) continue;
    if (($l['status'] ?? '') === 'remote_material' || (int)($l['course_track_attendance'] ?? 1) !== 1) continue;
    if (!in_array((string)$l['status'], ['held', 'individual_change', 'done', 'cancelled'], true) && !(int)($l['att_cancelled'] ?? 0)) continue;
    if ((string)$l['status'] === 'cancelled') { $st = ['Zajęcia odwołane', 'plan', 'x']; }
    elseif ((int)($l['att_cancelled'] ?? 0)) { $st = ['Usprawiedliwiona / odwołana', 'wait', 'exc']; }
    elseif ((int)($l['att_cancel_pending'] ?? 0)) { $st = ['Usprawiedliwienie czeka', 'wait', 'exc']; }
    elseif ($l['attended']) { $st = ['Obecność', 'done', 'ok']; }
    else { $st = ['Nieobecność', 'off', 'abs']; }
    $cn = (string)$l['course_name'];
    $per[$cn] ??= ['n' => 0, 'ok' => 0, 'exc' => 0, 'abs' => 0];
    if ($st[2] !== 'x') { $sum['n']++; $sum[$st[2]]++; $per[$cn]['n']++; $per[$cn][$st[2]]++; }
    $rows[] = $l + ['_st' => $st];
}
$pct = fn(array $a) => $a['n'] ? (int)round($a['ok'] / $a['n'] * 100) : null;
$bar = fn(?int $p) => $p === null ? '#6B7280' : ($p >= 80 ? '#1E7A3C' : ($p >= 60 ? '#9A5B00' : '#B42318'));
?>
<div class="pu-lv" x-data="{ f: 'all' }">
  <?php if (!$rows): ?><p class="pu-muted">Nie ma jeszcze odbytych lekcji. Frekwencja pojawi się po pierwszych zajęciach.</p>
  <?php else: $p = $pct($sum); ?>
  <ul class="pu-stats" aria-label="Podsumowanie frekwencji">
    <li><strong style="color:<?= $bar($p) ?>"><?= $p === null ? '—' : $p . '%' ?></strong><span>frekwencja</span></li>
    <li><strong><?= $sum['ok'] ?></strong><span>obecności</span></li>
    <li><strong><?= $sum['abs'] ?></strong><span>nieobecności</span></li>
    <li><strong><?= $sum['exc'] ?></strong><span>usprawiedliwione i odwołane</span></li>
  </ul>

  <section class="mb-4" aria-labelledby="frK"><h2 class="h5" id="frK">Frekwencja w kursach</h2>
  <ul class="list-unstyled mb-0">
    <?php foreach ($per as $cn => $a): $cp = $pct($a); ?>
    <li class="pu-card mb-2 py-3">
      <div class="d-flex flex-wrap justify-content-between gap-2"><strong><?= h($cn) ?></strong><span><?= $cp === null ? '—' : $cp . '%' ?> <span class="pu-muted small">(<?= $a['ok'] ?> z <?= $a['n'] ?> lekcji)</span></span></div>
      <div class="pu-bar mt-2" role="img" aria-label="Frekwencja <?= $cp === null ? 'brak danych' : $cp . ' procent' ?>"><span style="width:<?= (int)$cp ?>%;background:<?= $bar($cp) ?>"></span></div>
    </li>
    <?php endforeach; ?>
  </ul></section>

  <section aria-labelledby="frL"><h2 class="h5" id="frL">Lekcje</h2>
  <div class="pu-seg-tabs mb-3" role="group" aria-label="Które lekcje pokazać">
    <button type="button" :aria-pressed="(f==='all').toString()" @click="f='all'" aria-pressed="true">Wszystkie</button>
    <button type="button" :aria-pressed="(f==='ok').toString()" @click="f='ok'" aria-pressed="false">Obecności</button>
    <button type="button" :aria-pressed="(f==='abs').toString()" @click="f='abs'" aria-pressed="false">Nieobecności</button>
    <button type="button" :aria-pressed="(f==='exc').toString()" @click="f='exc'" aria-pressed="false">Usprawiedliwione</button>
  </div>
  <div class="table-responsive pu-card p-0 pu-ltable"><table class="table mb-0">
    <caption class="visually-hidden">Odbyte lekcje z obecnością</caption>
    <thead><tr><th scope="col">Data</th><th scope="col">Lekcja</th><th scope="col">Obecność</th><th scope="col">Uwagi prowadzącego</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $l): ?>
      <tr x-show="f==='all' || f==='<?= $l['_st'][2] ?>'">
        <td data-l="Data" class="text-nowrap"><strong><?= h(date('d.m.Y', strtotime((string)$l['lesson_date']))) ?></strong><span class="d-block small"><?= h(substr((string)$l['time_from'], 0, 5) . (trim((string)$l['time_to']) !== '' ? '–' . substr((string)$l['time_to'], 0, 5) : '')) ?></span></td>
        <th scope="row" data-l="Lekcja" class="fw-normal"><span class="fw-semibold"><?= h(trim((string)$l['topic']) ?: 'Lekcja') ?></span><span class="d-block small pu-muted"><?= h($l['course_name']) ?></span></th>
        <td data-l="Obecność"><span class="pu-st pu-st-<?= $l['_st'][1] ?>"><?= h($l['_st'][0]) ?></span></td>
        <td data-l="Uwagi prowadzącego"><?= trim((string)($l['ind_notes'] ?? '')) !== '' ? h($l['ind_notes']) : '<span class="pu-muted">—</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  </section>
  <?php endif; ?>
</div>
