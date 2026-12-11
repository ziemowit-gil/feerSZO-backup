<?php
/**
 * uczestnik/_lekcje_view.php — „Lekcje i terminy” w Portalu beneficjenta (Alpine.js, 2026-12-03).
 * Te same funkcje co zakładka „Moje lekcje” panelu kursanta (odwołanie, cofnięcie prośby, przesunięcie, usprawiedliwienie,
 * ocena lekcji, dołączanie do zajęć zdalnych, zadania i materiały lekcji, subskrypcja kalendarza), w układzie kart zamiast tabeli.
 * Lista renderowana po stronie serwera (działa bez JS); Alpine filtruje (Nadchodzące / Minione / Wszystkie), szuka i otwiera okna.
 * Zmienne z kursant.php: $kid, $lessons (portal_ti_env), $homeworks_student, $materials_student, $cal_https, $cal_webcal, $cal_gcal,
 * $pct, $attended_count, $fr_lessons, $preview.
 */
$today = date('Y-m-d'); $nowHm = date('H:i');
$months = [1 => 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
$resch = [];
try { foreach (db_all("SELECT session_id, proposed_date, proposed_from FROM k30_ti_reschedule_requests WHERE client_id=? AND status='pending'", [$kid]) as $r) $resch[(int)$r['session_id']] = $r; } catch (\Throwable $e) {}
$hwBy = []; foreach ($homeworks_student as $h) if (!empty($h['session_id'])) $hwBy[(int)$h['session_id']][] = $h;
$matBy = []; foreach ($materials_student as $m) if (!empty($m['session_id']) && k30_ti_is_available($m['open_at'] ?? null, $m['close_at'] ?? null)) $matBy[(int)$m['session_id']][] = $m;

$dayLabel = function (string $d): string {
    $diff = (int)round((strtotime($d) - strtotime(date('Y-m-d'))) / 86400);
    $dn = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];
    $base = $dn[(int)date('w', strtotime($d))] . ', ' . date('j', strtotime($d)) . ' ' . ['', 'stycznia', 'lutego', 'marca', 'kwietnia', 'maja', 'czerwca', 'lipca', 'sierpnia', 'września', 'października', 'listopada', 'grudnia'][(int)date('n', strtotime($d))];
    return ($diff === 0 ? 'Dziś, ' : ($diff === 1 ? 'Jutro, ' : ($diff === -1 ? 'Wczoraj, ' : ''))) . $base;
};
// Prowadzący (lekcji albo kursu) i miejsce kursu — do okna „Szczegóły lekcji”
$crsInfo = []; $who = [];
$cids = array_values(array_unique(array_map(fn($l) => (int)$l['course_id'], $lessons)));
if ($cids) {
    try { foreach (db_all("SELECT id, location, instructor_id FROM k30_ti_courses WHERE id IN (" . implode(',', $cids) . ")") as $r) $crsInfo[(int)$r['id']] = $r; }
    catch (\Throwable $e) { try { foreach (db_all("SELECT id, '' AS location, instructor_id FROM k30_ti_courses WHERE id IN (" . implode(',', $cids) . ")") as $r) $crsInfo[(int)$r['id']] = $r; } catch (\Throwable $e2) {} }
    $uids = array_filter(array_unique(array_merge(array_map(fn($l) => (int)($l['instructor_id'] ?? 0), $lessons), array_map(fn($r) => (int)$r['instructor_id'], $crsInfo))));
    if ($uids) { try { foreach (db_all("SELECT * FROM users WHERE id IN (" . implode(',', $uids) . ")") as $u) $who[(int)$u['id']] = trim((string)($u['ti_placeholder_instructor'] ?? '')) !== '' ? 'do ustalenia' : (string)$u['name']; } catch (\Throwable $e) {} }
}
$rows = [];
foreach ($lessons as $l) {
    $id = (int)$l['id']; $st = (string)$l['status'];
    $from = substr((string)$l['time_from'], 0, 5); $to = substr((string)$l['time_to'], 0, 5);
    $up = $l['lesson_date'] > $today || ($l['lesson_date'] === $today && (($to ?: $from) ?: '23:59') >= $nowHm);
    $canc = (int)($l['att_cancelled'] ?? 0) === 1; $pend = (int)($l['att_cancel_pending'] ?? 0) === 1;
    if ($pend && $st === 'planned') $state = ['Prośba o odwołanie czeka na prowadzącego', 'wait'];
    elseif ($pend) $state = ['Usprawiedliwienie czeka na prowadzącego', 'wait'];
    elseif ($canc || in_array($st, ['cancelled', 'removed'], true)) $state = ['Odwołana', 'off'];
    elseif (isset($resch[$id])) $state = ['Propozycja terminu ' . date('d.m', strtotime((string)$resch[$id]['proposed_date'])) . (trim((string)$resch[$id]['proposed_from']) !== '' ? ', ' . substr((string)$resch[$id]['proposed_from'], 0, 5) : '') . ' czeka na prowadzącego', 'wait'];
    elseif ($st === 'held' && (int)($l['course_track_attendance'] ?? 1) === 0) $state = ['Odbyta', 'done'];
    elseif ($st === 'held') $state = $l['attended'] ? ['Byłeś(-aś) obecny(-a)', 'done'] : ['Nieobecność', 'off'];
    elseif (in_array($st, ['done', 'individual_change'], true)) $state = ['Zakończona', 'done'];
    else $state = ['Zaplanowana', 'plan'];
    $method = ['stacjonarna' => 'Stacjonarnie', 'zdalna_zoom' => 'Zdalnie (Zoom)', 'zdalna_bbb' => 'Zdalnie (BigBlueButton)', 'zdalna_inne' => 'Zdalnie'][(string)($l['lesson_method'] ?? '')] ?? '';
    $enroll = trim((string)($l['enrollment_meeting_url'] ?? ''));
    $link = ($l['lesson_method'] ?? '') === 'stacjonarna' ? '' : (trim((string)($l['meeting_url'] ?? '')) ?: ($enroll ?: (string)($l['course_meeting_url'] ?? '')));
    $rows[] = $l + ['_up' => $up, '_from' => $from, '_to' => $to, '_state' => $state, '_method' => $method, '_link' => preg_match('~^https?://~i', $link) ? $link : '',
        '_canCancel' => $st === 'planned' && !$canc && !$pend && $up, '_canUncancel' => $st === 'planned' && $pend,
        '_canMove' => $st === 'planned' && !$canc && !$pend && !isset($resch[$id]) && $up,
        '_canExcuse' => in_array($st, ['held', 'individual_change'], true) && !$l['attended'] && !$canc && !$pend && empty($l['self_prep_remote']),
        '_canRate' => $st === 'held' && $l['attended'] && !$canc && empty($l['my_rating']), '_rating' => (int)($l['my_rating'] ?? 0),
        '_hw' => $hwBy[$id] ?? [], '_mat' => $matBy[$id] ?? []];
    // Dane do okna „Szczegóły lekcji” (JSON w atrybucie przycisku; Alpine wstawia je jako tekst)
    $ci = $crsInfo[(int)$l['course_id']] ?? [];
    $iid = (int)($l['instructor_id'] ?? 0) ?: (int)($ci['instructor_id'] ?? 0);
    $res = [];
    foreach ($hwBy[$id] ?? [] as $h) $res[] = ['t' => 'Zadanie: ' . $h['title'] . (!empty($h['sub_id']) ? ' (oddane)' : (!empty($h['due_at']) ? ', oddaj do ' . date('d.m, H:i', strtotime((string)$h['due_at'])) : '')), 'u' => 'kursant.php?w=zadania#z' . (int)$h['id']];
    foreach ($matBy[$id] ?? [] as $m) { $u = trim((string)$m['url']); $res[] = ['t' => 'Materiał: ' . ($m['title'] ?: ($m['attach_name'] ?: $u)), 'u' => (string)$m['attach_path'] !== '' ? 'plik.php?t=material&id=' . (int)$m['id'] . '&k=' . $kid : (preg_match('~^https?://~i', $u) ? $u : ''), 'x' => (string)$m['attach_path'] === '' && $u !== ''];
    }
    $rows[count($rows) - 1]['_det'] = [
        'title' => trim((string)$l['topic']) !== '' ? (string)$l['topic'] : (string)$l['course_name'],
        'rows' => array_values(array_filter([
            ['Dzień', $dayLabel($l['lesson_date']) . ', ' . date('Y', strtotime((string)$l['lesson_date']))],
            ['Godziny', $from !== '' ? $from . ($to !== '' ? '–' . $to : '') : ''],
            ['Kurs', (string)$l['course_name']],
            ['Temat', trim((string)$l['topic'])],
            ['Forma', $method],
            ['Miejsce', ($l['lesson_method'] ?? '') === 'stacjonarna' ? (trim((string)($ci['location'] ?? '')) ?: 'do ustalenia z prowadzącym') : ''],
            ['Prowadzący', $who[$iid] ?? ''],
            ['Stan', $state[0]],
            ['Powód', ($canc || $pend) ? trim((string)($l['att_cancel_reason'] ?? '')) : ''],
            ['Uwagi prowadzącego', trim((string)($l['ind_notes'] ?? ''))],
            ['Twoja ocena', (int)($l['my_rating'] ?? 0) ? (int)$l['my_rating'] . ' na 5' . (trim((string)($l['my_comment'] ?? '')) !== '' ? ': ' . trim((string)$l['my_comment']) : '') : ''],
        ], fn($r) => $r[1] !== '')),
        'link' => $rows[count($rows) - 1]['_link'] && $up && $state[1] === 'plan' ? $rows[count($rows) - 1]['_link'] : '',
        'res' => $res,
    ];
}
// Nadchodzące rosnąco, minione malejąco
$upRows = array_values(array_filter($rows, fn($r) => $r['_up'])); usort($upRows, fn($a, $b) => strcmp($a['lesson_date'] . $a['_from'], $b['lesson_date'] . $b['_from']));
$pastRows = array_values(array_filter($rows, fn($r) => !$r['_up'])); usort($pastRows, fn($a, $b) => strcmp($b['lesson_date'] . $b['_from'], $a['lesson_date'] . $a['_from']));

$hasPast = (bool)$pastRows;
?>
<?php
/** Przyciski akcji lekcji — te same w kartach i w tabeli. */
$acts = function (array $l, int $id, string $lbl) use ($today, $kid, $preview) { ?>
          <?php if ($l['_link'] && $l['_up'] && $l['_state'][1] === 'plan' && $l['lesson_date'] !== $today): ?>
            <a class="btn btn-outline-primary" href="<?= h($l['_link']) ?>" target="_blank" rel="noopener"><i class="bi bi-camera-video me-1" aria-hidden="true"></i><span class="pu-bt">Link do zajęć</span><span class="visually-hidden"> <?= h($lbl) ?> (nowa karta)</span></a>
          <?php endif; ?>
          <?php if ($l['_link'] && $l['_up'] && $l['lesson_date'] === $today && $l['_state'][1] === 'plan'): ?>
            <a class="btn btn-primary" href="<?= h($l['_link']) ?>" target="_blank" rel="noopener"><i class="bi bi-camera-video me-1" aria-hidden="true"></i><span class="pu-bt">Dołącz do zajęć</span><span class="visually-hidden"> <?= h($lbl) ?> (nowa karta)</span></a>
          <?php endif; ?>
          <button type="button" class="btn btn-outline-dark" data-det="<?= h(json_encode($l['_det'], JSON_UNESCAPED_UNICODE)) ?>" @click="details($el)" aria-haspopup="dialog"><i class="bi bi-info-circle me-1" aria-hidden="true"></i><span class="pu-bt">Szczegóły</span><span class="visually-hidden"> lekcji <?= h($lbl) ?></span></button>
          <?php if ($l['_canCancel']): ?><button type="button" class="btn btn-outline-dark" @click="open('dCancel', <?= $id ?>, <?= h(json_encode($lbl, JSON_UNESCAPED_UNICODE)) ?>, $el)" aria-haspopup="dialog"><i class="bi bi-x-circle me-1" aria-hidden="true"></i><span class="pu-bt">Odwołaj</span><span class="visually-hidden"> <?= h($lbl) ?></span></button><?php endif; ?>
          <?php if ($l['_canMove']): ?><button type="button" class="btn btn-outline-dark" @click="open('dMove', <?= $id ?>, <?= h(json_encode($lbl, JSON_UNESCAPED_UNICODE)) ?>, $el, '<?= h($l['lesson_date']) ?>', '<?= h($l['_from']) ?>', '<?= h($l['_to']) ?>')" aria-haspopup="dialog"><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i><span class="pu-bt">Przesuń</span><span class="visually-hidden"> <?= h($lbl) ?></span></button><?php endif; ?>
          <?php if ($l['_canUncancel']): ?>
            <form method="post" action="kursant.php?w=lekcje" class="d-inline m-0"><?= portal_csrf_field() ?><input type="hidden" name="op" value="uncancel"><input type="hidden" name="k" value="<?= $kid ?>"><input type="hidden" name="session_id" value="<?= $id ?>">
              <button class="btn btn-outline-dark"<?= $preview ? ' disabled' : '' ?>><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i><span class="pu-bt">Cofnij prośbę o odwołanie</span><span class="visually-hidden"> <?= h($lbl) ?></span></button></form>
          <?php endif; ?>
          <?php if ($l['_canExcuse']): ?><button type="button" class="btn btn-outline-dark" @click="open('dExcuse', <?= $id ?>, <?= h(json_encode($lbl, JSON_UNESCAPED_UNICODE)) ?>, $el)" aria-haspopup="dialog"><i class="bi bi-file-earmark-medical me-1" aria-hidden="true"></i><span class="pu-bt">Usprawiedliw nieobecność</span><span class="visually-hidden"> <?= h($lbl) ?></span></button><?php endif; ?>
          <?php if ($l['_canRate']): ?><button type="button" class="btn btn-outline-dark" @click="open('dRate', <?= $id ?>, <?= h(json_encode($lbl, JSON_UNESCAPED_UNICODE)) ?>, $el)" aria-haspopup="dialog"><i class="bi bi-star me-1" aria-hidden="true"></i><span class="pu-bt">Oceń zajęcia</span><span class="visually-hidden"> <?= h($lbl) ?></span></button>
          <?php elseif ($l['_rating']): ?><span class="pu-muted small align-self-center">Twoja ocena: <?= (int)$l['_rating'] ?>/5</span><?php endif; ?>
<?php };
$view0 = 'cards';
?>
<div class="pu-lv" x-data="puLessons()">
  <div class="pu-toolbar">
    <div class="pu-seg-tabs" role="group" aria-label="Które lekcje pokazać">
      <button type="button" :aria-pressed="(tab==='up').toString()" @click="tab='up'" aria-pressed="true">Nadchodzące</button>
      <button type="button" :aria-pressed="(tab==='past').toString()" @click="tab='past'" aria-pressed="false">Minione</button>
      <button type="button" :aria-pressed="(tab==='all').toString()" @click="tab='all'" aria-pressed="false">Wszystkie</button>
    </div>
    <div class="pu-toolbar-search" role="search" aria-label="Szukaj lekcji">
      <label class="visually-hidden" for="puLq">Szukaj lekcji</label>
      <i class="bi bi-search" aria-hidden="true"></i>
      <input type="search" id="puLq" class="form-control" placeholder="Szukaj: kurs, temat, data" x-model.debounce.150ms="q" @keydown.escape="q=''" autocomplete="off" aria-describedby="puLn">
    </div>
    <div class="pu-seg-tabs" role="group" aria-label="Wygląd listy">
      <button type="button" :aria-pressed="(view==='cards').toString()" @click="setView('cards')" aria-pressed="true"><i class="bi bi-view-stacked me-1" aria-hidden="true"></i>Karty</button>
      <button type="button" :aria-pressed="(view==='table').toString()" @click="setView('table')" aria-pressed="false"><i class="bi bi-table me-1" aria-hidden="true"></i>Tabela</button>
    </div>
    <button type="button" class="btn btn-outline-dark" data-pu-dialog="dCal" aria-haspopup="dialog"><i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Dodaj do kalendarza</button>
  </div>
  <?php if ($fr_lessons): $_pc = (int)$pct; $_col = $_pc >= 80 ? '#1E7A3C' : ($_pc >= 60 ? '#9A5B00' : '#B42318'); ?>
  <div class="pu-att mb-2">
    <div class="pu-att-num" style="color:<?= $_col ?>"><?= $_pc ?>%</div>
    <div class="pu-att-body">
      <p class="mb-1"><strong>Twoja obecność</strong> · <?= (int)$attended_count ?> z <?= (int)$fr_lessons ?> zajęć<?= $_pc < 80 ? ' <span class="pu-muted">(warto mieć co najmniej 80%)</span>' : '' ?></p>
      <div class="pu-bar" role="img" aria-label="Obecność <?= $_pc ?> procent"><span style="width:<?= $_pc ?>%;background:<?= $_col ?>"></span></div>
    </div>
    <a class="btn btn-outline-dark" href="kursant.php?w=frekwencja"><i class="bi bi-graph-up me-1" aria-hidden="true"></i>Frekwencja</a>
  </div>
  <?php endif; ?>
  <p class="small pu-muted mb-3" id="puLn" aria-live="polite" x-text="info()"></p>

  <?php foreach (['up' => $upRows, 'past' => $pastRows] as $grp => $list): ?>
  <section class="pu-lgroup" data-grp="<?= $grp ?>" x-show="q || tab==='all' || tab==='<?= $grp ?>'" aria-labelledby="lg-<?= $grp ?>">
    <h2 class="h5 mt-2" id="lg-<?= $grp ?>"><?= $grp === 'up' ? 'Nadchodzące lekcje' : 'Minione lekcje' ?></h2>
    <?php if (!$list): ?><p class="pu-muted"><?= $grp === 'up' ? 'Nie masz zaplanowanych lekcji.' : 'Nie ma jeszcze minionych lekcji.' ?></p><?php endif; ?>
    <div x-show="view==='cards'">
    <?php $prevM = ''; foreach ($list as $l): $id = (int)$l['id']; $mKey = substr((string)$l['lesson_date'], 0, 7);
      if ($mKey !== $prevM): $prevM = $mKey; ?>
      <h3 class="pu-month"><?= h(ucfirst($months[(int)substr($mKey, 5, 2)]) . ' ' . substr($mKey, 0, 4)) ?></h3>
    <?php endif;
      $search = mb_strtolower($l['course_name'] . ' ' . $l['topic'] . ' ' . date('d.m.Y', strtotime((string)$l['lesson_date'])) . ' ' . $dayLabel($l['lesson_date']) . ' ' . $l['_state'][0]);
      $lbl = $l['course_name'] . ', ' . date('d.m.Y', strtotime((string)$l['lesson_date'])) . ($l['_from'] ? ', ' . $l['_from'] : ''); ?>
    <article class="pu-lcard pu-l-<?= $l['_state'][1] ?>" id="l<?= $id ?>" data-s="<?= h($search) ?>" aria-labelledby="lt<?= $id ?>">
      <div class="pu-lcard-when">
        <span class="pu-lcard-day"><?= (int)date('j', strtotime((string)$l['lesson_date'])) ?></span>
        <span class="pu-lcard-mon"><?= h(mb_substr($months[(int)date('n', strtotime((string)$l['lesson_date']))], 0, 3)) ?></span>
      </div>
      <div class="pu-lcard-main">
        <p class="pu-lcard-date mb-0"><?= h($dayLabel($l['lesson_date'])) ?><?= $l['_from'] ? ' · ' . h($l['_from'] . ($l['_to'] ? '–' . $l['_to'] : '')) : '' ?></p>
        <h4 class="pu-lcard-title" id="lt<?= $id ?>"><?= h(trim((string)$l['topic']) !== '' ? $l['topic'] : $l['course_name']) ?></h4>
        <p class="pu-lcard-meta mb-1"><?= trim((string)$l['topic']) !== '' ? h($l['course_name']) . ' · ' : '' ?><?= h($l['_method'] ?: 'Lekcja') ?></p>
        <p class="mb-2"><span class="pu-st pu-st-<?= $l['_state'][1] ?>"><?= h($l['_state'][0]) ?></span></p>
        <?php if (($l['_canCancel'] || $l['_canUncancel']) === false && trim((string)($l['att_cancel_reason'] ?? '')) !== '' && ((int)$l['att_cancelled'] || (int)$l['att_cancel_pending'])): ?>
          <p class="small mb-2">Powód: <?= h($l['att_cancel_reason']) ?></p>
        <?php endif; ?>
        <?php if ($l['_hw'] || $l['_mat']): ?>
        <ul class="pu-lcard-res">
          <?php foreach ($l['_hw'] as $h): ?><li><i class="bi bi-journal-check" aria-hidden="true"></i><a href="kursant.php?w=zadania&amp;hw=<?= (int)$h['id'] ?>">Zadanie: <?= h($h['title']) ?></a><?= !empty($h['sub_id']) ? ' <span class="pu-muted">(oddane)</span>' : (!empty($h['due_at']) ? ' <span class="pu-muted">· oddaj do ' . h(date('d.m, H:i', strtotime((string)$h['due_at']))) . '</span>' : '') ?></li><?php endforeach; ?>
          <?php foreach ($l['_mat'] as $m): $u = trim((string)$m['url']); ?><li><i class="bi bi-folder2-open" aria-hidden="true"></i><?php if ((string)$m['attach_path'] !== ''): ?><a href="plik.php?t=material&amp;id=<?= (int)$m['id'] ?>&amp;k=<?= $kid ?>">Materiał: <?= h($m['title'] ?: $m['attach_name']) ?></a><?php elseif (preg_match('~^https?://~i', $u)): ?><a href="<?= h($u) ?>" target="_blank" rel="noopener">Materiał: <?= h($m['title'] ?: $u) ?><span class="visually-hidden"> (nowa karta)</span></a><?php else: ?>Materiał: <?= h($m['title']) ?><?php endif; ?></li><?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <div class="pu-lcard-actions">
          <?php $acts($l, $id, $lbl); ?>
        </div>
      </div>
    </article>
    <?php endforeach; ?>
    </div>
    <?php if ($list): ?>
    <div class="table-responsive pu-card p-0 pu-ltable" x-show="view==='table'" style="display:none">
    <table class="table mb-0">
      <caption class="visually-hidden"><?= $grp === 'up' ? 'Nadchodzące lekcje' : 'Minione lekcje' ?></caption>
      <thead><tr><th scope="col">Termin</th><th scope="col">Lekcja</th><th scope="col">Forma</th><th scope="col">Stan</th><th scope="col">Zadania i materiały</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
      <tbody>
      <?php foreach ($list as $l): $id = (int)$l['id'];
        $search = mb_strtolower($l['course_name'] . ' ' . $l['topic'] . ' ' . date('d.m.Y', strtotime((string)$l['lesson_date'])) . ' ' . $dayLabel($l['lesson_date']) . ' ' . $l['_state'][0]);
        $lbl = $l['course_name'] . ', ' . date('d.m.Y', strtotime((string)$l['lesson_date'])) . ($l['_from'] ? ', ' . $l['_from'] : ''); ?>
        <tr id="t<?= $id ?>" data-s="<?= h($search) ?>">
          <td data-l="Termin" class="text-nowrap"><strong><?= h(date('d.m.Y', strtotime((string)$l['lesson_date']))) ?></strong><span class="d-block small"><?= h($l['_from'] . ($l['_to'] ? '–' . $l['_to'] : '')) ?></span></td>
          <th scope="row" data-l="Lekcja" class="fw-normal"><span class="fw-semibold"><?= h(trim((string)$l['topic']) !== '' ? $l['topic'] : 'Lekcja') ?></span><span class="d-block small pu-muted"><?= h($l['course_name']) ?></span></th>
          <td data-l="Forma"><?= h($l['_method'] ?: '—') ?></td>
          <td data-l="Stan"><span class="pu-st pu-st-<?= $l['_state'][1] ?>"><?= h($l['_state'][0]) ?></span></td>
          <td data-l="Zadania i materiały" class="small"><?php if (!$l['_hw'] && !$l['_mat']): ?><span class="pu-muted">—</span><?php endif; ?>
            <?php foreach ($l['_hw'] as $h): ?><a class="d-block" href="kursant.php?w=zadania#z<?= (int)$h['id'] ?>">Zadanie: <?= h($h['title']) ?></a><?php endforeach; ?>
            <?php foreach ($l['_mat'] as $m): $u = trim((string)$m['url']); ?><?php if ((string)$m['attach_path'] !== ''): ?><a class="d-block" href="plik.php?t=material&amp;id=<?= (int)$m['id'] ?>&amp;k=<?= $kid ?>">Materiał: <?= h($m['title'] ?: $m['attach_name']) ?></a><?php elseif (preg_match('~^https?://~i', $u)): ?><a class="d-block" href="<?= h($u) ?>" target="_blank" rel="noopener">Materiał: <?= h($m['title'] ?: $u) ?><span class="visually-hidden"> (nowa karta)</span></a><?php else: ?><span class="d-block">Materiał: <?= h($m['title']) ?></span><?php endif; ?><?php endforeach; ?></td>
          <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><?php $acts($l, $id, $lbl); ?></div></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>
  <div x-ref="more" class="text-center my-3" x-show="more" style="display:none"><button type="button" class="btn btn-outline-dark" @click="limit += 15">Pokaż więcej lekcji</button></div>

  <?php /* Okna dialogowe: jedno na akcję, Alpine podstawia lekcję. Natywny <dialog>: fokus w oknie, Esc zamyka, fokus wraca. */ ?>
  <?php $dlg = function (string $id, string $title, string $op, string $desc, string $body, string $submit) use ($kid, $preview) { ?>
  <dialog class="pu-dialog" id="<?= $id ?>" aria-labelledby="<?= $id ?>H" aria-describedby="<?= $id ?>D" @close="back()">
    <form method="post" action="kursant.php?w=lekcje"><?= portal_csrf_field() ?><input type="hidden" name="op" value="<?= $op ?>"><input type="hidden" name="k" value="<?= $kid ?>"><input type="hidden" name="session_id" :value="sid">
      <h2 class="h4" id="<?= $id ?>H"><?= h($title) ?></h2>
      <p class="fw-semibold mb-1" x-text="label"></p>
      <p id="<?= $id ?>D"><?= h($desc) ?></p>
      <?= $body ?>
      <div class="d-flex flex-wrap gap-2 mt-3"><button class="btn btn-primary"<?= $preview ? ' disabled' : '' ?>><?= h($submit) ?></button><button type="button" class="btn btn-outline-dark" @click="$el.closest('dialog').close()">Anuluj</button></div>
    </form>
  </dialog>
  <?php };
  $dlg('dCancel', 'Odwołaj zajęcia', 'cancel', 'Prośba trafi do prowadzącego. Gdy ją potwierdzi, te zajęcia nie wliczą się do opłat.',
      '<label class="form-label fw-semibold" for="dCancelR">Dlaczego nie możesz przyjść? <span class="pu-muted fw-normal">(wymagane)</span></label><textarea class="form-control" id="dCancelR" name="reason" rows="3" required></textarea>', 'Wyślij prośbę o odwołanie');
  $dlg('dMove', 'Przesuń zajęcia', 'move', 'Zaproponuj nowy termin. Zajęcia przesuną się dopiero, gdy prowadzący się zgodzi.',
      '<fieldset><legend class="fs-6 fw-semibold">Nowy termin</legend><div class="row g-2">'
      . '<div class="col-sm-6"><label class="form-label" for="dMoveD">Dzień <span class="pu-muted">(wymagane)</span></label><input class="form-control" type="date" id="dMoveD" name="lesson_date" min="' . $today . '" x-model="date" required></div>'
      . '<div class="col-6 col-sm-3"><label class="form-label" for="dMoveF">Od</label><input class="form-control" type="time" id="dMoveF" name="time_from" x-model="from"></div>'
      . '<div class="col-6 col-sm-3"><label class="form-label" for="dMoveT">Do</label><input class="form-control" type="time" id="dMoveT" name="time_to" x-model="to"></div></div></fieldset>'
      . '<label class="form-label mt-2" for="dMoveR">Wiadomość do prowadzącego (nieobowiązkowa)</label><textarea class="form-control" id="dMoveR" name="reason" rows="2"></textarea>', 'Wyślij propozycję');
  $dlg('dExcuse', 'Usprawiedliw nieobecność', 'excuse', 'Usprawiedliwienie trafi do prowadzącego. Po zatwierdzeniu te zajęcia nie liczą się do frekwencji.',
      '<label class="form-label fw-semibold" for="dExcuseR">Powód nieobecności <span class="pu-muted fw-normal">(wymagane)</span></label><textarea class="form-control" id="dExcuseR" name="reason" rows="3" required></textarea>', 'Wyślij usprawiedliwienie');
  $stars = '';
  for ($i = 1; $i <= 5; $i++) $stars .= '<input class="btn-check" type="radio" name="rating" id="dRate' . $i . '" value="' . $i . '" required><label class="btn btn-outline-dark" for="dRate' . $i . '">' . $i . '<span class="visually-hidden"> na 5</span></label>';
  $dlg('dRate', 'Oceń zajęcia', 'rate', 'Twoja ocena pomaga prowadzącym. 1 to bardzo słabo, 5 to bardzo dobrze.',
      '<fieldset><legend class="fs-6 fw-semibold">Ocena <span class="pu-muted fw-normal">(wymagane)</span></legend><div class="d-flex flex-wrap gap-2">' . $stars . '</div></fieldset>'
      . '<label class="form-label mt-2" for="dRateC">Komentarz (nieobowiązkowy)</label><textarea class="form-control" id="dRateC" name="comment" rows="2"></textarea>', 'Zapisz ocenę');
  ?>
  <dialog class="pu-dialog" id="dDet" aria-labelledby="dDetH" @close="back()">
    <p class="small text-uppercase fw-bold pu-muted mb-1">Szczegóły lekcji</p>
    <h2 class="h4" id="dDetH" x-text="det.title"></h2>
    <dl class="pu-dl">
      <template x-for="r in det.rows" :key="r[0]"><div class="pu-dl-row"><dt x-text="r[0]"></dt><dd x-text="r[1]"></dd></div></template>
    </dl>
    <template x-if="det.res && det.res.length"><div>
      <h3 class="h6 fw-bold">Do tej lekcji</h3>
      <ul class="pu-lcard-res"><template x-for="r in det.res" :key="r.t"><li><i class="bi bi-dot" aria-hidden="true"></i><template x-if="r.u"><a :href="r.u" :target="r.x ? '_blank' : null" :rel="r.x ? 'noopener' : null" x-text="r.t"></a></template><template x-if="!r.u"><span x-text="r.t"></span></template></li></template></ul>
    </div></template>
    <div class="d-flex flex-wrap gap-2 mt-3">
      <template x-if="det.link"><a class="btn btn-primary" :href="det.link" target="_blank" rel="noopener"><i class="bi bi-camera-video me-1" aria-hidden="true"></i>Dołącz do zajęć<span class="visually-hidden"> (nowa karta)</span></a></template>
      <button type="button" class="btn btn-outline-dark" @click="$el.closest('dialog').close()">Zamknij</button>
    </div>
  </dialog>
  <dialog class="pu-dialog" id="dCal" aria-labelledby="dCalH" aria-describedby="dCalD">
    <h2 class="h4" id="dCalH">Dodaj lekcje do kalendarza</h2>
    <p id="dCalD">Twój kalendarz sam pobierze lekcje i zmiany terminów. Adres jest prywatny, nie przekazuj go innym.</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
      <a class="btn btn-primary" href="<?= h($cal_gcal) ?>" target="_blank" rel="noopener">Kalendarz Google<span class="visually-hidden"> (nowa karta)</span></a>
      <a class="btn btn-outline-dark" href="<?= h($cal_webcal) ?>">Apple lub Outlook</a>
      <a class="btn btn-outline-dark" href="<?= h($cal_https) ?>" download>Pobierz plik .ics</a>
    </div>
    <label class="form-label" for="dCalU">Adres kalendarza do skopiowania</label>
    <div class="input-group mb-2"><input class="form-control" id="dCalU" value="<?= h($cal_https) ?>" readonly>
      <button type="button" class="btn btn-outline-dark" @click="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('dCalU').value); copied=true">Kopiuj</button></div>
    <p class="small" aria-live="polite" x-text="copied ? 'Skopiowano adres.' : ''"></p>
    <form method="post" action="kursant.php?w=lekcje" class="m-0"><?= portal_csrf_field() ?><input type="hidden" name="op" value="cal_reset"><input type="hidden" name="k" value="<?= $kid ?>">
      <div class="d-flex flex-wrap gap-2"><button class="btn btn-outline-danger"<?= $preview ? ' disabled' : '' ?>>Utwórz nowy adres (stary przestanie działać)</button>
      <button type="button" class="btn btn-outline-dark" data-pu-close>Zamknij</button></div></form>
  </dialog>
</div>
<script>
function puLessons() {
  var norm = function (t) { return (t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ł/g, 'l'); };
  return {
    tab: 'up', q: '', det: { title: '', rows: [], res: [], link: '' }, view: (function(){ try { return localStorage.getItem('pu_lview') || 'cards'; } catch (e) { return 'cards'; } })(), sid: 0, label: '', date: '', from: '', to: '', opener: null, copied: false,
    limit: 15, more: false, found: 0,
    init: function () {
      var self = this, reset = function () { self.limit = 15; self.apply(); };
      this.$watch('tab', reset); this.$watch('q', reset); this.$watch('view', reset); this.$watch('limit', function () { self.apply(); });
      this.apply();
      if ('IntersectionObserver' in window) new IntersectionObserver(function (es) { if (es[0].isIntersecting && self.more) self.limit += 15; }, { rootMargin: '300px' }).observe(this.$refs.more);
    },
    match: function (el) { return !this.q || norm(el.dataset.s).indexOf(norm(this.q)) > -1; },
    /* Filtr, wyszukiwarka i stopniowe doładowanie (po 15 na grupę) bez przewijaka w liście */
    apply: function () {
      var self = this, sel = this.view === 'table' ? 'tr[data-s]' : '.pu-lcard', found = 0, more = false;
      this.$root.querySelectorAll('section[data-grp]').forEach(function (sec) {
        var on = self.q || self.tab === 'all' || self.tab === sec.dataset.grp, n = 0;
        sec.querySelectorAll(sel).forEach(function (el) {
          var m = on && self.match(el), show = m && n < self.limit;
          if (m) { n++; found++; } if (m && !show) more = true;
          el.style.display = show ? '' : 'none';
        });
        sec.querySelectorAll('.pu-month').forEach(function (h) {
          var x = h.nextElementSibling, any = false;
          while (x && !x.classList.contains('pu-month')) { if (x.matches('.pu-lcard') && x.style.display !== 'none') any = true; x = x.nextElementSibling; }
          h.style.display = any ? '' : 'none';
        });
      });
      this.found = found; this.more = more;
    },
    info: function () {
      if (!this.q) return '';
      return this.found ? 'Znaleziono lekcji: ' + this.found : 'Nic nie pasuje. Spróbuj innego słowa albo pokaż wszystkie lekcje.';
    },
    open: function (id, sid, label, el, date, from, to) {
      this.sid = sid; this.label = label; this.opener = el; this.date = date || ''; this.from = from || ''; this.to = to || '';
      var d = document.getElementById(id); d.showModal();
      this.$nextTick(function () { var f = d.querySelector('textarea, input:not([type=hidden]):not([readonly])'); f && f.focus(); });
    },
    setView: function (v) { this.view = v; try { localStorage.setItem('pu_lview', v); } catch (e) {} },
    details: function (el) {
      try { this.det = JSON.parse(el.dataset.det); } catch (e) { return; }
      this.opener = el; var d = document.getElementById('dDet'); d.showModal();
      this.$nextTick(function () { d.querySelector('button').focus(); });
    },
    back: function () { if (this.opener) this.opener.focus(); }
  };
}
</script>
